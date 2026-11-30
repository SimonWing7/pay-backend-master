<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Models\AppUserPayment;
use App\Models\Invoice;
use App\Models\InvoiceDetail;
use App\Models\Merchant;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The merchant's Payments page can be narrowed to one payment link.
 */
class PaymentLinkFilterTest extends TestCase
{
    use RefreshDatabase;

    private Merchant $merchant;
    private Invoice $ski;
    private Invoice $swim;

    protected function setUp(): void
    {
        parent::setUp();

        $this->merchant = Merchant::create([
            'name' => 'Arcadia School', 'email' => 'arc@example.test', 'password' => 'password123',
            'is_active' => true, 'must_change_password' => false,
        ]);

        $this->ski = $this->link('Year 9 Ski Trip', 'SKI-2027');
        $this->swim = $this->link('Swimming Club Term 2', 'SWIM-T2');
        $this->pay($this->ski, 'Alice Parent');
        $this->pay($this->ski, 'Bob Parent');
        $this->pay($this->swim, 'Carol Parent');
    }

    private function link(string $title, string $reference, ?Product $product = null): Invoice
    {
        $invoice = Invoice::create([
            'merchant_id' => $this->merchant->id, 'total_fee' => 100, 'status' => InvoiceStatus::Draft,
            'link_type' => 'open', 'reference' => $reference,
        ]);
        InvoiceDetail::create(['invoice_id' => $invoice->id, 'title' => $title, 'fee' => 100, 'product_id' => $product?->id]);

        return $invoice;
    }

    private function pay(Invoice $invoice, string $name): void
    {
        AppUserPayment::create([
            'invoice_id' => $invoice->id, 'payment_channel' => 'web', 'status' => PaymentStatus::Complete,
            'token' => uniqid(), 'customer_name' => $name, 'customer_email' => 'p@example.test',
        ]);
    }

    private function names(array $query): array
    {
        $html = $this->actingAs($this->merchant, 'merchants')->get(route('merchant.payments.index', $query))->assertOk()->getContent();

        return array_values(array_filter(['Alice Parent', 'Bob Parent', 'Carol Parent'], fn ($n) => str_contains($html, $n)));
    }

    public function test_no_filter_shows_everything(): void
    {
        $this->assertSame(['Alice Parent', 'Bob Parent', 'Carol Parent'], $this->names([]));
    }

    public function test_filter_by_payment_link_number(): void
    {
        $this->assertSame(['Carol Parent'], $this->names(['link' => (string) $this->swim->id]));
        $this->assertSame(['Carol Parent'], $this->names(['link' => '#' . $this->swim->id]));
    }

    public function test_filter_by_payment_link_name(): void
    {
        $this->assertSame(['Alice Parent', 'Bob Parent'], $this->names(['link' => 'ski trip']));
    }

    public function test_filter_by_reference(): void
    {
        $this->assertSame(['Carol Parent'], $this->names(['link' => 'SWIM-T2']));
    }

    public function test_filter_by_product_name(): void
    {
        $product = Product::create(['merchant_id' => $this->merchant->id, 'name' => 'Lunch Club', 'description' => 'x', 'fee' => 100, 'state' => 'active']);
        InvoiceDetail::where('invoice_id', $this->swim->id)->update(['product_id' => $product->id, 'title' => 'Term 2']);

        $this->assertSame(['Carol Parent'], $this->names(['link' => 'Lunch']));
    }

    public function test_nothing_matches_gives_an_empty_list(): void
    {
        $this->assertSame([], $this->names(['link' => 'no such link']));
    }

    public function test_it_combines_with_the_other_filters_and_the_export(): void
    {
        AppUserPayment::where('customer_name', 'Bob Parent')->update(['status' => PaymentStatus::Failed]);

        $this->assertSame(['Alice Parent'], $this->names(['link' => 'ski', 'status' => '10']));

        $csv = $this->actingAs($this->merchant, 'merchants')
            ->get(route('merchant.payments.export.csv', ['link' => 'ski']))->getContent();
        $this->assertStringContainsString('Alice Parent', $csv);
        $this->assertStringNotContainsString('Carol Parent', $csv);
    }

    public function test_the_page_shows_each_links_number(): void
    {
        $this->actingAs($this->merchant, 'merchants')->get(route('merchant.payments.index'))
            ->assertSee('Link #' . $this->ski->id)->assertSee('Payment link # or name', false);
    }

    public function test_one_merchant_cannot_see_anothers_links_through_the_filter(): void
    {
        $other = Merchant::create([
            'name' => 'Other', 'email' => 'o@example.test', 'password' => 'password123',
            'is_active' => true, 'must_change_password' => false,
        ]);

        $html = $this->actingAs($other, 'merchants')->get(route('merchant.payments.index', ['link' => 'ski']))->assertOk()->getContent();
        $this->assertStringNotContainsString('Alice Parent', $html);
    }
}
