<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\InvoiceDetail;
use App\Models\Merchant;
use App\Services\LeanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Payment links can carry a due date that merchants can extend; optionally the
 * link stops taking payments once it has passed.
 */
class DueDateTest extends TestCase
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

        $this->mock(LeanService::class, function ($m) {
            $m->shouldReceive('createPaymentIntent')->andReturn(['success' => true, 'payment_intent_id' => 'i-1', 'lean_customer_id' => null, 'data' => []]);
            $m->shouldReceive('getAppToken')->andReturn('t');
            $m->shouldReceive('isSandbox')->andReturn(true);
        });
    }

    private function link(?string $due, bool $close, string $type = 'personal'): Invoice
    {
        $invoice = Invoice::create([
            'merchant_id' => $this->merchant->id, 'total_fee' => 450, 'status' => InvoiceStatus::Draft,
            'link_type' => $type, 'due_date' => $due, 'close_after_due' => $close,
        ]);
        InvoiceDetail::create(['invoice_id' => $invoice->id, 'title' => 'Term 2', 'fee' => 450]);

        return $invoice;
    }

    private function day(int $offset): string
    {
        return now('Asia/Dubai')->addDays($offset)->toDateString();
    }

    private function pay(Invoice $invoice)
    {
        return $this->post(route('public.invoice.pay', $invoice->uuid), [
            'customer_name' => 'Parent', 'customer_email' => 'p@example.test', 'customer_mobile' => '+971501234567',
        ]);
    }

    public function test_the_due_date_is_shown_to_payers(): void
    {
        $invoice = $this->link($this->day(5), false);

        $this->get(route('public.invoice.show', $invoice->uuid))
            ->assertOk()->assertSee('Due by ' . now('Asia/Dubai')->addDays(5)->format('d M Y'));
    }

    public function test_a_late_link_that_stays_open_still_takes_payment(): void
    {
        $invoice = $this->link($this->day(-2), false);

        $this->get(route('public.invoice.show', $invoice->uuid))->assertOk()->assertSee('Was due')->assertSee('id="paymentForm"', false);
        $this->pay($invoice)->assertOk();
    }

    public function test_a_link_set_to_close_stops_taking_payment_after_the_due_date(): void
    {
        $invoice = $this->link($this->day(-1), true);

        $this->get(route('public.invoice.show', $invoice->uuid))
            ->assertOk()->assertSee('This payment is now closed')->assertDontSee('id="paymentForm"', false);

        $this->pay($invoice)->assertRedirect(route('public.invoice.show', $invoice->uuid));
        $this->assertSame(0, $invoice->appUserPayments()->count());
    }

    public function test_the_due_date_itself_is_still_payable_and_it_closes_the_day_after(): void
    {
        $invoice = $this->link($this->day(0), true);
        $this->assertFalse($invoice->isClosedForPayment());
        $this->pay($invoice)->assertOk();

        $this->travel(26)->hours();
        $this->assertTrue($invoice->fresh()->isClosedForPayment());
    }

    public function test_extending_the_due_date_reopens_a_closed_link(): void
    {
        $invoice = $this->link($this->day(-3), true);
        $this->assertTrue($invoice->isClosedForPayment());

        $this->actingAs($this->merchant, 'merchants')
            ->put(route('merchant.invoices.update', $invoice->id), ['due_date' => $this->day(10), 'close_after_due' => '1'])
            ->assertSessionHasNoErrors();

        $invoice->refresh();
        $this->assertFalse($invoice->isClosedForPayment());
        $this->assertSame($this->day(10), $invoice->due_date->toDateString());
        $this->pay($invoice)->assertOk();
    }

    public function test_clearing_the_due_date_also_clears_the_cutoff(): void
    {
        $invoice = $this->link($this->day(-3), true);

        $this->actingAs($this->merchant, 'merchants')
            ->put(route('merchant.invoices.update', $invoice->id), ['due_date' => '', 'close_after_due' => '1']);

        $invoice->refresh();
        $this->assertNull($invoice->due_date);
        $this->assertFalse($invoice->close_after_due);
        $this->assertFalse($invoice->isClosedForPayment());
    }

    public function test_creating_a_link_saves_the_due_date_and_cutoff(): void
    {
        $this->actingAs($this->merchant, 'merchants')->post(route('merchant.invoices.store'), [
            'total_fee' => 450, 'link_type' => 'open', 'due_date' => $this->day(7), 'close_after_due' => '1',
            'invoice_details' => [['title' => 'Ski trip', 'fee' => 450]],
        ])->assertSessionHasNoErrors();

        $invoice = Invoice::latest('id')->first();
        $this->assertSame($this->day(7), $invoice->due_date->toDateString());
        $this->assertTrue($invoice->close_after_due);
    }

    public function test_a_due_date_in_the_past_is_refused_on_create(): void
    {
        $this->actingAs($this->merchant, 'merchants')->post(route('merchant.invoices.store'), [
            'total_fee' => 450, 'link_type' => 'open', 'due_date' => $this->day(-3),
            'invoice_details' => [['title' => 'Ski trip', 'fee' => 450]],
        ])->assertSessionHasErrors('due_date');
    }

    public function test_the_cutoff_means_nothing_without_a_date(): void
    {
        $this->actingAs($this->merchant, 'merchants')->post(route('merchant.invoices.store'), [
            'total_fee' => 450, 'link_type' => 'open', 'close_after_due' => '1',
            'invoice_details' => [['title' => 'Ski trip', 'fee' => 450]],
        ]);

        $this->assertFalse(Invoice::latest('id')->first()->close_after_due);
    }

    public function test_links_with_a_due_date_are_not_auto_expired_after_a_day(): void
    {
        $dated = $this->link($this->day(20), false);
        $undated = $this->link(null, false);
        Invoice::query()->update(['created_at' => now()->subDays(3)]);

        $this->artisan('invoices:expire-stale')->assertSuccessful();

        $this->assertSame(InvoiceStatus::Draft, $dated->fresh()->status);
        $this->assertSame(InvoiceStatus::Failed, $undated->fresh()->status);
    }

    public function test_the_merchant_sees_the_state_of_the_due_date(): void
    {
        $invoice = $this->link($this->day(-1), true);

        $this->actingAs($this->merchant, 'merchants')->get(route('merchant.invoices.show', $invoice->id))
            ->assertOk()->assertSee('Due date')->assertSee('Closed');

        $this->actingAs($this->merchant, 'merchants')->get(route('merchant.invoices.edit', $invoice->id))
            ->assertOk()->assertSee('closed because the due date has passed');
    }

    public function test_another_merchant_cannot_change_the_due_date(): void
    {
        $invoice = $this->link($this->day(3), false);
        $other = Merchant::create([
            'name' => 'Other', 'email' => 'o@example.test', 'password' => 'password123',
            'is_active' => true, 'must_change_password' => false,
        ]);

        $this->actingAs($other, 'merchants')
            ->put(route('merchant.invoices.update', $invoice->id), ['due_date' => $this->day(30)])->assertNotFound();
        $this->assertSame($this->day(3), $invoice->fresh()->due_date->toDateString());
    }

    public function test_a_personal_link_made_in_the_dashboard_stays_open_until_paid_or_archived(): void
    {
        $this->actingAs($this->merchant, 'merchants')->post(route('merchant.invoices.store'), [
            'total_fee' => 450, 'link_type' => 'personal', 'new_consumer_name' => 'Sarah Thompson',
            'new_consumer_email' => 's@example.test', 'invoice_details' => [['title' => 'Term 2', 'fee' => 450]],
        ])->assertSessionHasNoErrors();

        $invoice = Invoice::latest('id')->first();
        Invoice::query()->update(['created_at' => now()->subDays(10)]);

        $this->artisan('invoices:expire-stale')->assertSuccessful();

        $this->assertSame(InvoiceStatus::Draft, $invoice->fresh()->status);
        $this->pay($invoice)->assertOk();

        $this->actingAs($this->merchant, 'merchants')->post(route('merchant.invoices.archive', $invoice->id));
        $this->assertSame(InvoiceStatus::Archived, $invoice->fresh()->status);
        $this->pay($invoice)->assertRedirect(route('public.invoice.show', $invoice->uuid));
    }
}
