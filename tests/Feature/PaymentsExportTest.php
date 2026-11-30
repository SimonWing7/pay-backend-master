<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Models\Admin;
use App\Models\AppUserPayment;
use App\Models\Consumer;
use App\Models\Invoice;
use App\Models\InvoiceDetail;
use App\Models\Merchant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The payments CSV includes everything the payer typed (custom fields) and the student.
 */
class PaymentsExportTest extends TestCase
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

    private function payment(array $custom, ?array $linkFields = null, string $title = 'Term 2'): AppUserPayment
    {
        $invoice = Invoice::create([
            'merchant_id' => $this->merchant->id, 'total_fee' => 14500, 'status' => InvoiceStatus::Paid,
            'reference' => 'ARC-' . uniqid(), 'link_type' => 'open', 'custom_fields' => $linkFields,
        ]);
        InvoiceDetail::create(['invoice_id' => $invoice->id, 'title' => $title, 'fee' => 14500]);

        return AppUserPayment::create([
            'invoice_id' => $invoice->id, 'payment_channel' => 'web', 'status' => PaymentStatus::Complete,
            'token' => uniqid(), 'customer_name' => 'Sarah Thompson', 'customer_email' => 's@example.test',
            'customer_mobile' => '+971501234567', 'custom_field_values' => $custom,
        ]);
    }

    private function csv(): string
    {
        $r = $this->actingAs($this->merchant, 'merchants')->get(route('merchant.payments.export.csv'));
        $r->assertOk();

        return $r->getContent();
    }

    public function test_custom_fields_become_columns(): void
    {
        $this->payment(["Child's name" => 'Olivia Thompson', 'Year group' => 'Year 4']);

        $csv = $this->csv();

        $this->assertStringContainsString('"Child\'s name","Year group"', $csv);
        $this->assertStringContainsString('"Olivia Thompson","Year 4"', $csv);
    }

    public function test_payments_with_different_fields_share_one_set_of_columns(): void
    {
        $this->payment(["Child's name" => 'Olivia']);
        $this->payment(["child's name" => 'Noah', 'House' => 'Red']);

        $csv = $this->csv();
        $header = strtok(ltrim($csv, "\xEF\xBB\xBF"), "\n");

        $this->assertSame(1, substr_count(mb_strtolower($header), "child's name"));
        $this->assertStringContainsString('"House"', $header);
        $this->assertStringContainsString('"Olivia",""', $csv); // first payer has no House
        $this->assertStringContainsString('"Noah","Red"', $csv);
    }

    public function test_a_field_the_payer_left_blank_still_gets_a_column(): void
    {
        $this->payment([], [['label' => 'Allergies', 'required' => false]]);

        $this->assertStringContainsString('"Allergies"', strtok($this->csv(), "\n"));
    }

    public function test_student_name_from_the_payers_list_is_included(): void
    {
        $consumer = Consumer::create(['merchant_id' => $this->merchant->id, 'name' => 'Sarah Thompson', 'student_name' => 'Noah Thompson', 'email' => 's@example.test']);
        $payment = $this->payment([]);
        $payment->invoice->update(['consumer_id' => $consumer->id]);

        $this->assertStringContainsString('"Noah Thompson"', $this->csv());
    }

    public function test_siblings_on_one_family_payment_are_all_listed(): void
    {
        $payment = $this->payment([]);
        foreach (['Olivia Thompson', 'Noah Thompson'] as $child) {
            $c = Consumer::create(['merchant_id' => $this->merchant->id, 'name' => 'Sarah Thompson', 'student_name' => $child, 'email' => 's@example.test']);
            InvoiceDetail::create(['invoice_id' => $payment->invoice_id, 'consumer_id' => $c->id, 'title' => 'Term 2', 'fee' => 100]);
        }

        $this->assertStringContainsString('"Olivia Thompson, Noah Thompson"', $this->csv());
    }

    public function test_text_that_looks_like_a_formula_is_defused_but_phone_numbers_are_not(): void
    {
        $this->payment(['Note' => '=HYPERLINK("http://evil.test","click")']);

        $csv = $this->csv();

        $this->assertStringContainsString('"\'=HYPERLINK(""http://evil.test"",""click"")"', $csv);
        $this->assertStringContainsString('"+971501234567"', $csv);
    }

    public function test_admin_export_has_the_merchant_and_custom_columns(): void
    {
        $this->payment(["Child's name" => 'Olivia']);
        $admin = Admin::create(['name' => 'A', 'email' => 'admin@example.test', 'password' => 'password123']);

        $csv = $this->actingAs($admin, 'admin')->get(route('admin.payments.export.csv'))->assertOk()->getContent();

        $this->assertStringContainsString('"Merchant"', $csv);
        $this->assertStringContainsString('"Arcadia School"', $csv);
        $this->assertStringContainsString('"Child\'s name"', $csv);
    }

    public function test_one_merchant_cannot_export_anothers_payments(): void
    {
        $this->payment(["Child's name" => 'Olivia']);
        $other = Merchant::create([
            'name' => 'Other', 'email' => 'o@example.test', 'password' => 'password123',
            'is_active' => true, 'must_change_password' => false,
        ]);

        $csv = $this->actingAs($other, 'merchants')->get(route('merchant.payments.export.csv'))->assertOk()->getContent();

        $this->assertStringNotContainsString('Olivia', $csv);
    }

    public function test_the_product_payments_export_includes_them_too(): void
    {
        $payment = $this->payment(["Child's name" => 'Olivia']);
        $product = \App\Models\Product::create(['merchant_id' => $this->merchant->id, 'name' => 'Term 2', 'description' => 'Term 2', 'fee' => 100, 'state' => 'active']);
        InvoiceDetail::where('invoice_id', $payment->invoice_id)->update(['product_id' => $product->id]);

        $csv = $this->actingAs($this->merchant, 'merchants')
            ->get(route('merchant.products.payments.export', $product->id))->assertOk()->getContent();

        $this->assertStringContainsString('"Child\'s name"', $csv);
        $this->assertStringContainsString('"Olivia"', $csv);
    }

    public function test_the_product_forms_show_the_mandatory_fields(): void
    {
        $product = \App\Models\Product::create(['merchant_id' => $this->merchant->id, 'name' => 'Term 2', 'description' => 'Term 2', 'fee' => 100, 'state' => 'active']);

        foreach ([route('merchant.products.create'), route('merchant.products.edit', $product->id)] as $url) {
            $this->actingAs($this->merchant, 'merchants')->get($url)
                ->assertOk()->assertSee('Mandatory Fields')->assertSee('Mobile Number')->assertSee('Custom Fields');
        }
    }
}
