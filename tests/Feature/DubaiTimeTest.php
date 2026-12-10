<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Models\Admin;
use App\Models\AppUser;
use App\Models\AppUserPayment;
use App\Models\Invoice;
use App\Models\Merchant;
use App\Services\PaymentService;
use App\Support\DubaiTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Times are stored in UTC but people work in Dubai time (UTC+4): dashboards,
 * exports, date filters and charts must all read in Dubai time.
 */
class DubaiTimeTest extends TestCase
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

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A completed payment at this UTC moment. */
    private function paymentAt(string $utc, float $amount = 100): AppUserPayment
    {
        $invoice = Invoice::create(['merchant_id' => $this->merchant->id, 'total_fee' => $amount, 'status' => InvoiceStatus::Paid]);
        $payment = AppUserPayment::create(['invoice_id' => $invoice->id, 'payment_channel' => 'web', 'status' => PaymentStatus::Complete, 'token' => uniqid(), 'customer_name' => 'A Parent', 'customer_email' => 'p@example.test']);
        $payment->forceFill(['created_at' => Carbon::parse($utc, 'UTC')])->saveQuietly();

        return $payment;
    }

    public function test_the_macro_shows_dubai_time(): void
    {
        $this->assertSame('09 Dec 2026, 02:30', Carbon::parse('2026-12-08 22:30', 'UTC')->dubai()->format('d M Y, H:i'));
        // Converting twice changes nothing.
        $this->assertSame('02:30', Carbon::parse('2026-12-08 22:30', 'UTC')->dubai()->dubai()->format('H:i'));
    }

    public function test_the_admin_payments_list_shows_dubai_time(): void
    {
        $this->paymentAt('2026-12-08 22:30:00');
        $admin = Admin::create(['name' => 'Ops', 'email' => 'ops@example.test', 'password' => 'password123']);

        $this->actingAs($admin, 'admin')->get(route('admin.payments.index'))
            ->assertOk()->assertSee('09 Dec 2026, 02:30')->assertDontSee('08 Dec 2026, 22:30');
    }

    public function test_a_date_filter_means_the_dubai_day(): void
    {
        $early = $this->paymentAt('2026-12-08 22:30:00');   // 9 Dec 02:30 in Dubai
        $late = $this->paymentAt('2026-12-09 21:00:00');    // 10 Dec 01:00 in Dubai
        $mid = $this->paymentAt('2026-12-09 10:00:00');     // 9 Dec 14:00 in Dubai

        $ids = DubaiTime::whereBetweenDays(AppUserPayment::query(), '2026-12-09', '2026-12-09')->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$early->id, $mid->id], $ids);
        $this->assertNotContains($late->id, $ids);
    }

    public function test_dashboard_charts_count_by_dubai_day(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 08:00:00', 'UTC'));   // 12:00 on 10 Dec in Dubai
        $this->paymentAt('2026-12-08 22:30:00', 250);   // 9 Dec in Dubai, 8 Dec in UTC

        $stats = app(PaymentService::class)->getPaymentStatsForMerchant($this->merchant->id, 2);
        $this->assertSame(['Dec 08', 'Dec 09', 'Dec 10'], $stats['labels']);
        $this->assertSame([0, 1, 0], $stats['data']);

        $income = app(PaymentService::class)->getIncomeStatsForMerchant($this->merchant->id, 2);
        $this->assertSame([0.0, 250.0, 0.0], $income['data']);
    }

    public function test_month_totals_use_the_dubai_month(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 08:00:00', 'UTC'));
        $this->paymentAt('2026-11-30 21:00:00', 300);   // 1 Dec 01:00 in Dubai: December
        $this->paymentAt('2026-11-30 19:00:00', 999);   // 30 Nov 23:00 in Dubai: November

        $this->assertSame(300.0, app(PaymentService::class)->getTotalIncomeCurrentMonthForMerchant($this->merchant->id));
    }
}
