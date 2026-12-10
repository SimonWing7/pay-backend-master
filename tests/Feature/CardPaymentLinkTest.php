<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\InvoiceDetail;
use App\Models\Merchant;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A merchant with their own payment gateway can paste a card payment link on a
 * product or payment link, offered to payers whose bank isn't supported.
 */
class CardPaymentLinkTest extends TestCase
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
    }

    private function product(?string $url = null): Product
    {
        return Product::create([
            'merchant_id' => $this->merchant->id, 'name' => 'Term 2', 'description' => 'Term 2', 'fee' => 100,
            'state' => 'active', 'fallback_payment_url' => $url,
        ]);
    }

    private function invoice(?string $url = null, ?Product $product = null): Invoice
    {
        $invoice = Invoice::create([
            'merchant_id' => $this->merchant->id, 'total_fee' => 100, 'status' => InvoiceStatus::Draft,
            'link_type' => 'open', 'fallback_payment_url' => $url,
        ]);
        InvoiceDetail::create(['invoice_id' => $invoice->id, 'title' => 'Trip', 'fee' => 100, 'product_id' => $product?->id]);

        return $invoice;
    }

    private function show(Invoice $invoice): string
    {
        return $this->get(route('public.invoice.show', $invoice->uuid))->assertOk()->getContent();
    }

    public function test_a_payment_link_offers_its_own_card_link(): void
    {
        $html = $this->show($this->invoice('https://pay.gateway.test/abc'));

        $this->assertStringContainsString('href="https://pay.gateway.test/abc"', $html);
        $this->assertStringContainsString('Pay by card instead', $html);
    }

    public function test_a_payer_of_a_product_gets_the_products_card_link(): void
    {
        $product = $this->product('https://pay.gateway.test/product');

        $this->assertStringContainsString('href="https://pay.gateway.test/product"', $this->show($this->invoice(null, $product)));
    }

    public function test_the_payment_links_own_card_link_beats_the_products(): void
    {
        $product = $this->product('https://pay.gateway.test/product');
        $html = $this->show($this->invoice('https://pay.gateway.test/special', $product));

        $this->assertStringContainsString('https://pay.gateway.test/special', $html);
        $this->assertStringNotContainsString('https://pay.gateway.test/product', $html);
    }

    public function test_changing_the_products_link_updates_existing_payers(): void
    {
        $product = $this->product('https://pay.gateway.test/old');
        $invoice = $this->invoice(null, $product);

        $product->update(['fallback_payment_url' => 'https://pay.gateway.test/new']);

        $html = $this->show($invoice);
        $this->assertStringContainsString('https://pay.gateway.test/new', $html);
        $this->assertStringNotContainsString('https://pay.gateway.test/old', $html);
    }

    public function test_it_beats_the_merchant_wide_gateway_and_that_still_works_without_it(): void
    {
        $this->merchant->update(['fallback_type' => 'payment_gateway', 'fallback_payment_url' => 'https://pay.gateway.test/default']);

        $with = $this->show($this->invoice('https://pay.gateway.test/specific'));
        $this->assertStringContainsString('https://pay.gateway.test/specific', $with);
        $this->assertStringNotContainsString('https://pay.gateway.test/default', $with);

        $this->assertStringContainsString('https://pay.gateway.test/default', $this->show($this->invoice()));
    }

    public function test_it_is_offered_even_if_the_merchant_set_up_bank_transfer(): void
    {
        $this->merchant->update(['fallback_type' => 'bank_transfer', 'iban' => 'AE070331234567890123456']);

        $html = $this->show($this->invoice('https://pay.gateway.test/abc'));

        $this->assertStringContainsString('https://pay.gateway.test/abc', $html);
        $this->assertStringNotContainsString('AE070331234567890123456', $html);
    }

    public function test_without_any_card_link_nothing_is_offered(): void
    {
        $this->assertStringNotContainsString('Pay by card instead', $this->show($this->invoice()));
    }

    public function test_the_public_product_page_offers_it_too(): void
    {
        $product = $this->product('https://pay.gateway.test/product');

        $html = $this->get(route('public.product', $product->uuid))->assertOk()->getContent();

        $this->assertStringContainsString('href="https://pay.gateway.test/product"', $html);
    }

    public function test_a_script_or_non_https_value_is_refused_by_the_forms(): void
    {
        foreach (['javascript:alert(1)', 'ftp://x.test/a', 'not a url'] as $bad) {
            $this->actingAs($this->merchant, 'merchants')->post(route('merchant.products.store'), [
                'name' => 'P', 'description' => 'D', 'fee' => 10, 'fallback_payment_url' => $bad,
            ])->assertSessionHasErrors('fallback_payment_url');
        }
        $this->assertSame(0, Product::count());
    }

    public function test_merchant_can_set_change_and_clear_it_on_a_product(): void
    {
        $this->actingAs($this->merchant, 'merchants')->post(route('merchant.products.store'), [
            'name' => 'Term 2', 'description' => 'Term 2', 'fee' => 10, 'fallback_payment_url' => 'https://pay.gateway.test/p1',
        ])->assertSessionHasNoErrors();
        $product = Product::latest('id')->first();
        $this->assertSame('https://pay.gateway.test/p1', $product->fallback_payment_url);

        $this->actingAs($this->merchant, 'merchants')->put(route('merchant.products.update', $product->id), [
            'fallback_payment_url' => 'https://pay.gateway.test/p2',
        ])->assertSessionHasNoErrors();
        $this->assertSame('https://pay.gateway.test/p2', $product->fresh()->fallback_payment_url);

        $this->actingAs($this->merchant, 'merchants')->put(route('merchant.products.update', $product->id), ['fallback_payment_url' => ''])
            ->assertSessionHasNoErrors();
        $this->assertNull($product->fresh()->fallback_payment_url);
    }

    public function test_merchant_can_set_it_when_creating_and_editing_a_payment_link(): void
    {
        $this->actingAs($this->merchant, 'merchants')->post(route('merchant.invoices.store'), [
            'total_fee' => 100, 'link_type' => 'open', 'fallback_payment_url' => 'https://pay.gateway.test/l1',
            'invoice_details' => [['title' => 'Trip', 'fee' => 100]],
        ])->assertSessionHasNoErrors();
        $invoice = Invoice::latest('id')->first();
        $this->assertSame('https://pay.gateway.test/l1', $invoice->fallback_payment_url);

        $this->actingAs($this->merchant, 'merchants')->put(route('merchant.invoices.update', $invoice->id), [
            'fallback_payment_url' => 'https://pay.gateway.test/l2',
        ])->assertSessionHasNoErrors();
        $this->assertSame('https://pay.gateway.test/l2', $invoice->fresh()->fallback_payment_url);
    }

    public function test_the_forms_show_the_field(): void
    {
        $product = $this->product();
        $invoice = $this->invoice();

        foreach ([
            route('merchant.products.create'), route('merchant.products.edit', $product->id),
            route('merchant.invoices.create'), route('merchant.invoices.edit', $invoice->id),
        ] as $url) {
            $this->actingAs($this->merchant, 'merchants')->get($url)->assertOk()
                ->assertSee('Card payment link')->assertSee('name="fallback_payment_url"', false);
        }
    }

    public function test_one_merchant_cannot_change_anothers_link(): void
    {
        $invoice = $this->invoice('https://pay.gateway.test/mine');
        $other = Merchant::create([
            'name' => 'Other', 'email' => 'o@example.test', 'password' => 'password123',
            'is_active' => true, 'must_change_password' => false,
        ]);

        $this->actingAs($other, 'merchants')->put(route('merchant.invoices.update', $invoice->id), [
            'fallback_payment_url' => 'https://evil.test/x',
        ])->assertNotFound();

        $this->assertSame('https://pay.gateway.test/mine', $invoice->fresh()->fallback_payment_url);
    }
    public function test_the_live_banks_list_is_hidden_unless_switched_on(): void
    {
        \App\Models\LeanBank::create(['identifier' => 'FAB_OF_UAE', 'name' => 'First Abu Dhabi Bank', 'is_available' => true]);
        $invoice = $this->invoice();
        $product = $this->product();

        $this->get(route('public.invoice.show', $invoice->uuid))->assertOk()->assertDontSee('Live banks')->assertDontSee('First Abu Dhabi Bank');
        $this->get(route('public.product', $product->uuid))->assertOk()->assertDontSee('Live banks');

        config(['lean.show_live_banks' => true]);
        $this->get(route('public.invoice.show', $invoice->uuid))->assertOk()->assertSee('Live banks')->assertSee('First Abu Dhabi Bank');
        $this->get(route('public.product', $product->uuid))->assertOk()->assertSee('First Abu Dhabi Bank');
    }
}
