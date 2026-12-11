<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Mail\BillingStatementMail;
use App\Models\Admin;
use App\Models\AppUserPayment;
use App\Models\BillingStatement;
use App\Models\Invoice;
use App\Models\Merchant;
use App\Services\BillingService;
use App\Services\OnboardingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Merchants who pay Edfundo's fee by invoice (bank transfer) instead of a card:
 * they get the monthly statement, Edfundo invoices them from Zoho, and an
 * admin marks it paid. Their card is never asked for or charged.
 */
class BillingByInvoiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['billing.enabled' => true, 'telr.remote_url' => 'https://telr.test/remote.xml']);
        Mail::fake();
        Http::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-01 02:00:00', 'UTC'));   // 06:00 Dubai, 1 Dec
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function merchant(string $method = 'invoice', array $o = []): Merchant
    {
        static $n = 0;
        $n++;

        return Merchant::create($o + [
            'name' => "School {$n}", 'email' => "school{$n}@example.test", 'password' => 'password123',
            'is_active' => true, 'must_change_password' => false, 'fee_percentage' => 1.5,
            'billing_enabled' => true, 'billing_method' => $method,
        ]);
    }

    private function payment(Merchant $merchant, float $amount, string $utc): void
    {
        $invoice = Invoice::create(['merchant_id' => $merchant->id, 'total_fee' => $amount, 'status' => InvoiceStatus::Paid]);
        $payment = AppUserPayment::create(['invoice_id' => $invoice->id, 'payment_channel' => 'web', 'status' => PaymentStatus::Complete, 'token' => uniqid('', true)]);
        $payment->forceFill(['created_at' => $utc, 'updated_at' => $utc])->saveQuietly();
    }

    private function admin()
    {
        return $this->actingAs(Admin::first() ?? Admin::create(['name' => 'Ops', 'email' => 'ops@example.test', 'password' => 'password123']), 'admin');
    }

    public function test_the_monthly_run_gives_an_invoice_merchant_a_statement_awaiting_payment_that_is_never_charged(): void
    {
        $merchant = $this->merchant();
        $this->payment($merchant, 10000, '2026-11-10 08:00:00');

        $this->artisan('billing:generate')->assertExitCode(0);

        $statement = BillingStatement::firstOrFail();
        $this->assertSame(BillingStatement::STATUS_INVOICED, $statement->status);
        $this->assertSame('Awaiting payment', $statement->statusLabel());
        $this->assertSame(150.0, (float) $statement->fee_amount);
        $this->assertNull($statement->charge_due_at);
        $this->assertNull($statement->next_attempt_at);

        // Days later the charge run leaves it alone, even when forced.
        Carbon::setTestNow(Carbon::parse('2026-12-05 06:00:00', 'UTC'));
        $this->artisan('billing:charge')->assertExitCode(0);
        $this->artisan('billing:charge', ['--statement' => $statement->number, '--now' => true])->assertExitCode(0);
        $this->assertSame(BillingStatement::STATUS_INVOICED, $statement->fresh()->status);
        $this->assertSame(0, $statement->fresh()->attempts);
        Http::assertNothingSent();
    }

    public function test_the_statement_email_says_an_invoice_follows_and_asks_for_no_card(): void
    {
        $merchant = $this->merchant();
        $this->payment($merchant, 10000, '2026-11-10 08:00:00');
        $this->artisan('billing:generate');

        Mail::assertSent(BillingStatementMail::class, function (BillingStatementMail $mail) {
            $html = $mail->render();

            return str_contains($html, 'send you an invoice for')
                && !str_contains($html, 'Add a card')
                && !str_contains($html, "we'll charge");
        });
    }

    public function test_card_merchants_are_still_charged_as_before(): void
    {
        $merchant = $this->merchant('card');
        $this->payment($merchant, 10000, '2026-11-10 08:00:00');

        $statement = app(BillingService::class)->generateStatement($merchant, Carbon::parse('2026-11-15', 'Asia/Dubai'));

        $this->assertSame(BillingStatement::STATUS_ISSUED, $statement->status);
        $this->assertNotNull($statement->charge_due_at);
    }

    public function test_an_admin_marks_an_invoiced_statement_paid(): void
    {
        $merchant = $this->merchant();
        $this->payment($merchant, 10000, '2026-11-10 08:00:00');
        $statement = app(BillingService::class)->generateStatement($merchant, Carbon::parse('2026-11-15', 'Asia/Dubai'));

        $this->admin()->get(route('admin.billing.index'))->assertOk()->assertSee('Awaiting payment')->assertDontSee('Charge now');

        $this->admin()->post(route('admin.billing.paid', $statement->id), ['note' => 'Zoho INV-000123'])->assertSessionHas('success');

        $this->assertSame(BillingStatement::STATUS_PAID, $statement->fresh()->status);
        $this->assertStringContainsString('Zoho INV-000123', $statement->fresh()->failure_message);
    }

    public function test_past_statements_catch_up_one_per_finished_month_with_payments(): void
    {
        $merchant = $this->merchant('invoice', ['billing_enabled' => false]);
        $this->payment($merchant, 2000, '2026-09-15 08:00:00');
        $this->payment($merchant, 4000, '2026-10-31 21:00:00');   // 1 Nov in Dubai

        $this->admin()->post(route('admin.billing.past', $merchant->id), ['from_month' => '2026-08', 'to_month' => '2026-11'])
            ->assertRedirect(route('admin.merchants.show', $merchant->id))
            ->assertSessionHas('success', fn ($m) => str_contains($m, '2 statements issued, AED 90.00 in total (not emailed)') && str_contains($m, '2 with nothing to bill'));

        $this->assertEqualsCanonicalizing(['2026-09-01', '2026-11-01'], BillingStatement::pluck('period_start')->map->toDateString()->all());
        $this->assertTrue(BillingStatement::get()->every(fn ($s) => $s->status === BillingStatement::STATUS_INVOICED));
        Mail::assertNothingSent();

        // Running it again changes nothing.
        $this->admin()->post(route('admin.billing.past', $merchant->id), ['from_month' => '2026-09', 'to_month' => '2026-11', 'email' => '1'])
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'No new statements') && str_contains($m, '2 already existed'));
        $this->assertSame(2, BillingStatement::count());
    }

    public function test_past_statements_can_be_emailed(): void
    {
        $merchant = $this->merchant();
        $this->payment($merchant, 2000, '2026-09-15 08:00:00');

        $this->admin()->post(route('admin.billing.past', $merchant->id), ['from_month' => '2026-09', 'to_month' => '2026-09', 'email' => '1']);

        Mail::assertSent(BillingStatementMail::class, 1);
    }

    public function test_past_statements_refuse_the_current_month_and_card_merchants(): void
    {
        $merchant = $this->merchant();
        $this->admin()->post(route('admin.billing.past', $merchant->id), ['from_month' => '2026-11', 'to_month' => '2026-12'])
            ->assertSessionHasErrors('to_month');

        $card = $this->merchant('card');
        $this->payment($card, 2000, '2026-09-15 08:00:00');
        $this->admin()->post(route('admin.billing.past', $card->id), ['from_month' => '2026-09', 'to_month' => '2026-09'])
            ->assertSessionHas('error');
        $this->assertSame(0, BillingStatement::count());
    }

    public function test_onboarding_never_asks_an_invoice_merchant_for_a_card(): void
    {
        $svc = app(OnboardingService::class);

        $this->assertFalse($svc->cardRequired($this->merchant()));
        $this->assertTrue($svc->cardRequired($this->merchant('card')));

        $merchant = $this->merchant('invoice', ['onboarding_status' => Merchant::ONBOARDING_NOT_STARTED]);
        $this->actingAs($merchant, 'merchants')->get(route('merchant.onboarding.show', 'fees'))
            ->assertOk()->assertSee('to pay by bank transfer')->assertDontSee('Agree &amp; add card', false);
    }

    public function test_admin_picks_the_billing_method_and_new_merchants_default_to_invoice(): void
    {
        $this->admin()->get(route('admin.merchants.create'))->assertOk()->assertSee('Invoice (bank transfer)');

        $this->admin()->post(route('admin.merchants.store'), [
            'name' => 'New School', 'email' => 'new@school.test', 'send_welcome' => '1', 'is_active' => '1',
        ]);
        $created = Merchant::where('email', 'new@school.test')->firstOrFail();
        $this->assertSame('invoice', $created->billing_method);

        $this->admin()->put(route('admin.merchants.update', $created->id), [
            'name' => 'New School', 'email' => 'new@school.test', 'billing_method' => 'card',
        ]);
        $this->assertSame('card', $created->fresh()->billing_method);
    }

    public function test_the_merchant_billing_page_shows_invoice_billing_without_a_card_form(): void
    {
        $merchant = $this->merchant();

        $this->actingAs($merchant, 'merchants')->get(route('merchant.billing.index'))
            ->assertOk()->assertSee('By invoice')->assertDontSee('No card registered yet');
    }
}
