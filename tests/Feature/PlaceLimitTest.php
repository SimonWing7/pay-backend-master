<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Models\AppUserPayment;
use App\Models\Invoice;
use App\Models\InvoiceDetail;
use App\Models\Merchant;
use App\Services\LeanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Open links can be limited to the first N payers ("first 20 parents to pay").
 */
class PlaceLimitTest extends TestCase
{
    use RefreshDatabase;

    private Merchant $merchant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->merchant = Merchant::create([
            'name' => 'Arcadia School', 'email' => 'arc@example.test', 'password' => 'password123',
            'is_active' => true, 'must_change_password' => false,
        ]);

        // Don't call Lean: a started payment is simply a payment row.
        $this->mock(LeanService::class, function ($m) {
            $m->shouldReceive('createPaymentIntent')->andReturnUsing(fn () => [
                'success' => true, 'payment_intent_id' => 'intent-' . uniqid(), 'lean_customer_id' => null, 'data' => [],
            ]);
            $m->shouldReceive('getAppToken')->andReturn('app-token');
            $m->shouldReceive('isSandbox')->andReturn(true);
        });
    }

    private function link(?int $max, string $type = 'open'): Invoice
    {
        $invoice = Invoice::create([
            'merchant_id' => $this->merchant->id, 'total_fee' => 450, 'status' => InvoiceStatus::Draft,
            'link_type' => $type, 'max_payments' => $max,
        ]);
        InvoiceDetail::create(['invoice_id' => $invoice->id, 'title' => 'Ski trip', 'fee' => 450]);

        return $invoice;
    }

    private function payment(Invoice $invoice, PaymentStatus $status, array $extra = []): AppUserPayment
    {
        return AppUserPayment::create(array_merge([
            'invoice_id' => $invoice->id, 'payment_channel' => 'web', 'status' => $status, 'token' => uniqid(),
        ], $extra));
    }

    private function pay(Invoice $invoice)
    {
        return $this->post(route('public.invoice.pay', $invoice->uuid), [
            'customer_name' => 'Parent', 'customer_email' => 'p@example.test', 'customer_mobile' => '+971501234567',
        ]);
    }

    public function test_a_link_without_a_limit_is_never_sold_out(): void
    {
        $invoice = $this->link(null);
        foreach (range(1, 5) as $_) {
            $this->payment($invoice, PaymentStatus::Complete);
        }

        $this->assertNull($invoice->placesLeft());
        $this->assertFalse($invoice->isSoldOut());
        $this->get(route('public.invoice.show', $invoice->uuid))->assertDontSee('places left');
    }

    public function test_places_left_counts_paid_and_in_progress_payments(): void
    {
        $invoice = $this->link(5);
        $this->payment($invoice, PaymentStatus::Complete);
        $this->payment($invoice, PaymentStatus::Complete);
        $this->payment($invoice, PaymentStatus::Initiated);          // paying right now
        $this->payment($invoice, PaymentStatus::Failed);             // does not count
        $this->payment($invoice, PaymentStatus::Abandoned);          // does not count

        $this->assertSame(2, $invoice->placesTaken());
        $this->assertSame(1, $invoice->placesHeld());
        $this->assertSame(2, $invoice->placesLeft());
    }

    public function test_an_abandoned_attempt_gives_its_place_back_after_the_hold(): void
    {
        $invoice = $this->link(1);
        $stale = $this->payment($invoice, PaymentStatus::Initiated);

        $this->assertTrue($invoice->isSoldOut());

        $this->travel(config('invoices.place_hold_minutes') + 1)->minutes();

        $this->assertFalse($invoice->fresh()->isSoldOut());
        $this->assertSame(1, $invoice->fresh()->placesLeft());
    }

    public function test_a_payment_the_bank_never_confirmed_keeps_its_place(): void
    {
        $invoice = $this->link(1);
        $this->payment($invoice, PaymentStatus::Initiated, ['lean_metadata' => ['latest_iso_status' => 'PENDING_WITH_BANK']]);

        $this->travel(2)->days();

        $this->assertTrue($invoice->fresh()->isSoldOut());
    }

    public function test_the_page_shows_how_many_places_are_left(): void
    {
        $invoice = $this->link(20);
        foreach (range(1, 19) as $_) {
            $this->payment($invoice, PaymentStatus::Complete);
        }

        $this->get(route('public.invoice.show', $invoice->uuid))
            ->assertOk()->assertSee('1 place left')->assertSee('paymentForm', false);
    }

    public function test_when_sold_out_the_form_is_gone_and_paying_is_refused(): void
    {
        $invoice = $this->link(2);
        $this->payment($invoice, PaymentStatus::Complete);
        $this->payment($invoice, PaymentStatus::Complete);

        $this->get(route('public.invoice.show', $invoice->uuid))
            ->assertOk()->assertSee('All places have been taken')->assertDontSee('id="paymentForm"', false);

        $before = AppUserPayment::count();
        $this->pay($invoice)->assertRedirect(route('public.invoice.show', $invoice->uuid));
        $this->assertSame($before, AppUserPayment::count());
    }

    public function test_starting_a_payment_takes_the_last_place_so_the_next_person_is_refused(): void
    {
        $invoice = $this->link(1);

        $this->pay($invoice)->assertOk(); // first parent reaches the bank step
        $this->assertSame(1, AppUserPayment::where('invoice_id', $invoice->id)->count());
        $this->assertTrue($invoice->fresh()->isSoldOut());

        $this->pay($invoice)->assertRedirect();
        $this->assertSame(1, AppUserPayment::where('invoice_id', $invoice->id)->count());
    }

    public function test_exactly_the_limit_can_start_paying(): void
    {
        $invoice = $this->link(3);

        foreach (range(1, 5) as $_) {
            $this->pay($invoice);
        }

        $this->assertSame(3, AppUserPayment::where('invoice_id', $invoice->id)->count());
    }

    public function test_merchant_can_set_and_change_the_limit(): void
    {
        $this->actingAs($this->merchant, 'merchants')->post(route('merchant.invoices.store'), [
            'total_fee' => 450, 'link_type' => 'open', 'max_payments' => 20,
            'invoice_details' => [['title' => 'Ski trip', 'fee' => 450]],
        ])->assertSessionHasNoErrors();

        $invoice = Invoice::latest('id')->first();
        $this->assertSame(20, $invoice->max_payments);

        $this->actingAs($this->merchant, 'merchants')
            ->put(route('merchant.invoices.update', $invoice->id), ['max_payments' => 25])
            ->assertSessionHasNoErrors();
        $this->assertSame(25, $invoice->fresh()->max_payments);

        $this->actingAs($this->merchant, 'merchants')
            ->put(route('merchant.invoices.update', $invoice->id), ['max_payments' => ''])
            ->assertSessionHasNoErrors();
        $this->assertNull($invoice->fresh()->max_payments);
    }

    public function test_the_limit_must_be_a_positive_number_and_is_ignored_on_personal_links(): void
    {
        $this->actingAs($this->merchant, 'merchants')->post(route('merchant.invoices.store'), [
            'total_fee' => 450, 'link_type' => 'open', 'max_payments' => 0,
            'invoice_details' => [['title' => 'Ski trip', 'fee' => 450]],
        ])->assertSessionHasErrors('max_payments');

        $this->actingAs($this->merchant, 'merchants')->post(route('merchant.invoices.store'), [
            'total_fee' => 450, 'link_type' => 'personal', 'max_payments' => 5,
            'invoice_details' => [['title' => 'Ski trip', 'fee' => 450]],
        ]);
        $this->assertNull(Invoice::latest('id')->first()->max_payments);
    }

    public function test_the_merchant_sees_the_count_on_the_link_page(): void
    {
        $invoice = $this->link(20);
        $this->payment($invoice, PaymentStatus::Complete);

        $this->actingAs($this->merchant, 'merchants')
            ->get(route('merchant.invoices.show', $invoice->id))
            ->assertOk()->assertSee('1 of 20 taken')->assertSee('19 left');
    }

    public function test_another_merchant_cannot_change_the_limit(): void
    {
        $invoice = $this->link(5);
        $other = Merchant::create([
            'name' => 'Other', 'email' => 'o@example.test', 'password' => 'password123',
            'is_active' => true, 'must_change_password' => false,
        ]);

        $this->actingAs($other, 'merchants')
            ->put(route('merchant.invoices.update', $invoice->id), ['max_payments' => 99])
            ->assertNotFound();
        $this->assertSame(5, $invoice->fresh()->max_payments);
    }
}
