<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Mail\XeroReconnectMail;
use App\Models\AppUserPayment;
use App\Models\Invoice;
use App\Models\InvoiceDetail;
use App\Models\Merchant;
use App\Models\MerchantUser;
use App\Models\Product;
use App\Models\ProductReminder;
use App\Mail\InvoiceReminderMail;
use App\Models\XeroConnection;
use App\Models\XeroContact;
use App\Models\XeroInvoice;
use App\Models\XeroPaymentPosting;
use App\Services\PayerService;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Sending confirmed payments to a merchant's Xero as received money.
 * Xero itself is faked: nothing here leaves the machine.
 */
class XeroTest extends TestCase
{
    use RefreshDatabase;

    private Merchant $merchant;

    /** What the fake Xero answers with; tests change entries before acting. */
    private array $xero = [];

    /** Bodies of the PUT /Contacts and PUT /BankTransactions calls received. */
    private array $contactPuts = [];
    private array $transactionPuts = [];
    private array $invoicePuts = [];
    private array $contactUpdates = [];
    private array $paymentPuts = [];

    /** Http::fake adds a handler every time, and all of them run: register ours once. */
    private bool $faked = false;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Cache::flush();
        config([
            'xero.enabled' => true,
            'xero.client_id' => 'test-client',
            'xero.client_secret' => 'test-secret',
            'xero.redirect_uri' => 'https://pay.test/merchant/integrations/xero/callback',
        ]);

        $this->merchant = Merchant::create([
            'name' => 'Twedex', 'email' => 'owner@twedex.test', 'password' => 'password123',
            'is_active' => true, 'must_change_password' => false,
        ]);

        $this->fakeXero();
    }

    // -- helpers ------------------------------------------------------------

    private function fakeXero(array $overrides = []): void
    {
        $this->xero = array_merge([
            'token' => fn () => Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => 1800, 'scope' => 'offline_access'], 200),
            'connections' => [['id' => 'conn-1', 'tenantId' => 'tenant-1', 'tenantName' => 'Twedex Ltd', 'tenantType' => 'ORGANISATION']],
            'currency' => 'AED',
            'accounts' => [
                ['AccountID' => 'bank-1', 'Code' => '090', 'Name' => 'Business Bank', 'Type' => 'BANK', 'Class' => 'ASSET', 'Status' => 'ACTIVE', 'CurrencyCode' => 'AED'],
                ['AccountID' => 'bank-usd', 'Code' => '091', 'Name' => 'Dollar Bank', 'Type' => 'BANK', 'Class' => 'ASSET', 'Status' => 'ACTIVE', 'CurrencyCode' => 'USD'],
                ['AccountID' => 'rev-1', 'Code' => '200', 'Name' => 'Trip income', 'Type' => 'REVENUE', 'Class' => 'REVENUE', 'Status' => 'ACTIVE'],
                ['AccountID' => 'rev-2', 'Code' => '210', 'Name' => 'Uniform income', 'Type' => 'SALES', 'Class' => 'REVENUE', 'Status' => 'ACTIVE'],
                ['AccountID' => 'exp-1', 'Code' => '400', 'Name' => 'Advertising', 'Type' => 'EXPENSE', 'Class' => 'EXPENSE', 'Status' => 'ACTIVE'],
            ],
            'contacts_get' => fn (string $where) => [],
            'contact_put' => fn (array $body) => Http::response(['Contacts' => [['ContactID' => 'contact-' . count($this->contactPuts)]]], 200),
            'invoice' => fn (array $body) => Http::response(['Invoices' => [['InvoiceID' => 'inv-' . count($this->invoicePuts), 'InvoiceNumber' => 'INV-00' . count($this->invoicePuts)]]], 200),
            'payment' => fn (array $body) => Http::response(['Payments' => [['PaymentID' => 'pay-' . count($this->paymentPuts)]]], 200),
            'transaction' => fn (array $body) => Http::response(['BankTransactions' => [['BankTransactionID' => 'tx-' . count($this->transactionPuts)]]], 200),
        ], $overrides);

        if ($this->faked) {
            return;
        }
        $this->faked = true;

        Http::fake(function (Request $request) {
            $url = $request->url();
            $path = parse_url($url, PHP_URL_PATH);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

            if (str_contains($url, '/connect/token')) {
                return ($this->xero['token'])($request);
            }
            if ($path === '/connections' && $request->method() === 'GET') {
                return Http::response($this->xero['connections'], 200);
            }
            if (str_starts_with($path, '/connections/') && $request->method() === 'DELETE') {
                return Http::response('', 204);
            }
            if ($path === '/api.xro/2.0/Organisation') {
                return Http::response(['Organisations' => [['Name' => 'Twedex Ltd', 'BaseCurrency' => $this->xero['currency']]]], 200);
            }
            if ($path === '/api.xro/2.0/Accounts') {
                return Http::response(['Accounts' => $this->xero['accounts']], 200);
            }
            if ($path === '/api.xro/2.0/Contacts' && $request->method() === 'GET') {
                return Http::response(['Contacts' => ($this->xero['contacts_get'])($query['where'] ?? '')], 200);
            }
            if ($path === '/api.xro/2.0/Contacts' && $request->method() === 'PUT') {
                $this->contactPuts[] = $request->data();

                return ($this->xero['contact_put'])($request->data());
            }
            if (preg_match('#^/api.xro/2.0/Contacts/([^/]+)$#', $path, $m) && $request->method() === 'POST') {
                $this->contactUpdates[] = ['id' => $m[1], 'body' => $request->data()];

                return Http::response(['Contacts' => [['ContactID' => $m[1]]]], 200);
            }
            if ($path === '/api.xro/2.0/BankTransactions' && $request->method() === 'PUT') {
                $this->transactionPuts[] = ['body' => $request->data(), 'key' => $request->header('Idempotency-Key')[0] ?? null];

                return ($this->xero['transaction'])($request->data());
            }

            if ($path === '/api.xro/2.0/Invoices' && $request->method() === 'PUT') {
                $this->invoicePuts[] = ['body' => $request->data(), 'key' => $request->header('Idempotency-Key')[0] ?? null];

                return ($this->xero['invoice'])($request->data());
            }
            if ($path === '/api.xro/2.0/Payments' && $request->method() === 'PUT') {
                $this->paymentPuts[] = ['body' => $request->data(), 'key' => $request->header('Idempotency-Key')[0] ?? null];

                return ($this->xero['payment'])($request->data());
            }

            return Http::response('unexpected ' . $request->method() . ' ' . $url, 500);
        });
    }

    private function connect(array $overrides = []): XeroConnection
    {
        return XeroConnection::create(array_merge([
            'merchant_id' => $this->merchant->id,
            'status' => XeroConnection::STATUS_ACTIVE,
            'xero_connection_id' => 'conn-1',
            'tenant_id' => 'tenant-1',
            'tenant_name' => 'Twedex Ltd',
            'base_currency' => 'AED',
            'access_token' => 'old-access',
            'refresh_token' => 'old-refresh',
            'access_token_expires_at' => now()->addMinutes(20),
            'bank_account_id' => 'bank-1',
            'bank_account_name' => 'Business Bank',
            'default_account_code' => '200',
            'default_account_name' => 'Trip income',
            'connected_at' => now(),
        ], $overrides));
    }

    /** A payment confirmed the way Lean's webhook confirms one. */
    private function confirmedPayment(float $amount = 250, array $opts = []): AppUserPayment
    {
        $invoice = Invoice::create([
            'merchant_id' => $this->merchant->id, 'total_fee' => $amount,
            'status' => InvoiceStatus::Draft, 'link_type' => 'open',
        ]);

        foreach (($opts['details'] ?? [['title' => 'Year 7 Trip', 'fee' => $amount, 'product_id' => null]]) as $detail) {
            InvoiceDetail::create(['invoice_id' => $invoice->id] + $detail);
        }

        $payment = AppUserPayment::create([
            'invoice_id' => $invoice->id, 'payment_channel' => 'web', 'status' => PaymentStatus::Initiated,
            'token' => uniqid('tok'), 'customer_name' => $opts['name'] ?? 'Sara Parent',
            'customer_email' => $opts['email'] ?? 'sara@example.test', 'lean_payment_intent_id' => uniqid('intent'),
        ]);

        app(PaymentService::class)->confirmLeanPayment($payment, ['latest_iso_status' => 'ACCEPTED_BY_BANK'], false);

        return $payment->fresh();
    }

    private function runPoster(): void
    {
        Artisan::call('xero:post-payments');
    }

    private function asOwner()
    {
        $this->flushSession();

        return $this->actingAs($this->merchant, 'merchants');
    }

    // -- queueing -----------------------------------------------------------

    public function test_a_confirmed_payment_is_queued_when_xero_is_connected(): void
    {
        $this->connect();

        $payment = $this->confirmedPayment(250);

        $posting = XeroPaymentPosting::where('app_user_payment_id', $payment->id)->first();
        $this->assertNotNull($posting);
        $this->assertSame('pending', $posting->status);
        $this->assertEquals(250.0, (float) $posting->amount);
        $this->assertSame(now()->dubai()->toDateString(), $posting->payment_date->toDateString());
    }

    public function test_nothing_is_queued_without_a_finished_setup_or_connection(): void
    {
        $this->confirmedPayment();                                    // not connected at all
        $this->assertSame(0, XeroPaymentPosting::count());

        $connection = $this->connect(['bank_account_id' => null]);    // no bank account chosen yet
        $this->confirmedPayment();
        $this->assertSame(0, XeroPaymentPosting::count());

        $connection->update(['bank_account_id' => 'bank-1', 'base_currency' => 'GBP']);   // wrong currency
        $this->confirmedPayment();
        $this->assertSame(0, XeroPaymentPosting::count());

        $connection->update(['base_currency' => 'AED', 'status' => XeroConnection::STATUS_DISCONNECTED]);
        $this->confirmedPayment();
        $this->assertSame(0, XeroPaymentPosting::count());
    }

    public function test_nothing_is_queued_when_the_feature_is_off(): void
    {
        $this->connect();
        config(['xero.enabled' => false]);

        $this->confirmedPayment();

        $this->assertSame(0, XeroPaymentPosting::count());
    }

    public function test_a_payment_that_is_not_confirmed_is_not_queued(): void
    {
        $this->connect();
        $invoice = Invoice::create(['merchant_id' => $this->merchant->id, 'total_fee' => 100, 'status' => InvoiceStatus::Draft, 'link_type' => 'open']);
        AppUserPayment::create(['invoice_id' => $invoice->id, 'payment_channel' => 'web', 'status' => PaymentStatus::Initiated, 'token' => 't1']);

        $this->runPoster();

        $this->assertSame(0, XeroPaymentPosting::count());
    }

    public function test_a_payment_is_queued_only_once(): void
    {
        $this->connect();
        $payment = $this->confirmedPayment();

        app(PaymentService::class)->confirmLeanPayment($payment, ['latest_iso_status' => 'ACCEPTED_BY_BANK'], false);

        $this->assertSame(1, XeroPaymentPosting::count());
    }

    // -- sending ------------------------------------------------------------

    public function test_the_payment_is_recorded_in_xero_as_received_money(): void
    {
        $this->connect();
        $payment = $this->confirmedPayment(250, ['name' => 'Sara Parent', 'email' => 'Sara@Example.test']);

        $this->runPoster();

        $this->assertCount(1, $this->transactionPuts);
        $tx = $this->transactionPuts[0]['body']['BankTransactions'][0];
        $this->assertSame('RECEIVE', $tx['Type']);
        $this->assertSame('bank-1', $tx['BankAccount']['AccountID']);
        // The wording the payer's bank is sent: invoice id (no reference set) and merchant name.
        $this->assertSame('Pay ' . $payment->invoice_id . ' Twedex', $tx['Reference']);
        $this->assertSame('NoTax', $tx['LineAmountTypes']);
        $this->assertSame('AUTHORISED', $tx['Status']);
        $this->assertSame(now()->dubai()->toDateString(), $tx['Date']);
        $this->assertCount(1, $tx['LineItems']);
        $this->assertEquals(250.0, $tx['LineItems'][0]['UnitAmount']);
        $this->assertSame('200', $tx['LineItems'][0]['AccountCode']);
        $this->assertSame('Year 7 Trip - Sara Parent (Edfundo Pay #' . $payment->id . ')', $tx['LineItems'][0]['Description']);
        $this->assertSame("edfundo-pay-{$payment->id}-0", $this->transactionPuts[0]['key']);

        $posting = XeroPaymentPosting::first();
        $this->assertSame('posted', $posting->status);
        $this->assertSame('tx-1', $posting->xero_transaction_id);
        $this->assertNotNull($posting->posted_at);
        $this->assertNotNull(XeroConnection::first()->last_posted_at);
    }

    public function test_the_xero_reference_is_the_wording_sent_to_the_payers_bank(): void
    {
        $this->connect();
        $payment = $this->confirmedPayment();
        $payment->invoice->update(['reference' => 'TRIP-2027-014']);

        $this->runPoster();

        $reference = $this->transactionPuts[0]['body']['BankTransactions'][0]['Reference'];
        $this->assertSame('Pay TRIP-2027-014 Twedex', $reference);
        $this->assertSame($payment->invoice->fresh()->bankNarrative(), $reference);
    }

    public function test_the_bank_wording_is_at_most_32_characters_and_never_cuts_a_character_in_half(): void
    {
        $long = Merchant::create(['name' => 'The International School of Dubai and Sharjah', 'email' => 'l@example.test', 'password' => 'password123', 'is_active' => true, 'must_change_password' => false]);
        $invoice = Invoice::create(['merchant_id' => $long->id, 'total_fee' => 10, 'status' => InvoiceStatus::Draft, 'link_type' => 'open', 'reference' => 'INV-1']);
        $this->assertSame('Pay INV-1 The International Scho', $invoice->bankNarrative());
        $this->assertLessThanOrEqual(32, strlen($invoice->bankNarrative()));

        $arabic = Merchant::create(['name' => 'مدرسة النخبة الدولية الخاصة', 'email' => 'a@example.test', 'password' => 'password123', 'is_active' => true, 'must_change_password' => false]);
        $invoice = Invoice::create(['merchant_id' => $arabic->id, 'total_fee' => 10, 'status' => InvoiceStatus::Draft, 'link_type' => 'open', 'reference' => 'INV-2']);
        $this->assertLessThanOrEqual(32, strlen($invoice->bankNarrative()));
        $this->assertTrue(mb_check_encoding($invoice->bankNarrative(), 'UTF-8'));
        $this->assertNotFalse(json_encode(['Reference' => $invoice->bankNarrative()]));
    }

    public function test_the_payer_becomes_a_contact_once_and_is_remembered(): void
    {
        $this->connect();
        $this->confirmedPayment(100, ['email' => 'sara@example.test']);
        $this->confirmedPayment(150, ['email' => 'SARA@example.test']);

        $this->runPoster();

        $this->assertCount(1, $this->contactPuts, 'the second payment reuses the contact');
        $this->assertSame(['Name' => 'Sara Parent', 'EmailAddress' => 'sara@example.test'], $this->contactPuts[0]['Contacts'][0]);
        $this->assertCount(2, $this->transactionPuts);
        $this->assertSame(1, XeroContact::count());
        $this->assertSame('contact-1', $this->transactionPuts[1]['body']['BankTransactions'][0]['Contact']['ContactID']);
    }

    public function test_an_existing_xero_contact_with_the_same_email_is_used(): void
    {
        $this->fakeXero(['contacts_get' => fn (string $where) => str_contains($where, 'EmailAddress')
            ? [['ContactID' => 'existing-9', 'Name' => 'S. Parent', 'EmailAddress' => 'sara@example.test', 'ContactStatus' => 'ACTIVE']]
            : []]);
        $this->connect();
        $this->confirmedPayment(100, ['email' => 'sara@example.test']);

        $this->runPoster();

        $this->assertCount(0, $this->contactPuts);
        $this->assertSame('existing-9', $this->transactionPuts[0]['body']['BankTransactions'][0]['Contact']['ContactID']);
    }

    public function test_an_archived_contact_is_not_used(): void
    {
        $this->fakeXero(['contacts_get' => fn (string $where) => [['ContactID' => 'old-1', 'Name' => 'Sara Parent', 'EmailAddress' => 'sara@example.test', 'ContactStatus' => 'ARCHIVED']]]);
        $this->connect();
        $this->confirmedPayment();

        $this->runPoster();

        $this->assertCount(1, $this->contactPuts);
        $this->assertNotSame('old-1', $this->transactionPuts[0]['body']['BankTransactions'][0]['Contact']['ContactID']);
    }

    public function test_a_different_person_with_the_same_name_gets_their_own_contact(): void
    {
        $this->fakeXero([
            'contacts_get' => fn (string $where) => str_contains($where, 'Name')
                ? [['ContactID' => 'someone-else', 'Name' => 'Sara Parent', 'EmailAddress' => 'other@example.test', 'ContactStatus' => 'ACTIVE']]
                : [],
            // Xero refuses a second contact with the same name.
            'contact_put' => fn (array $body) => str_contains($body['Contacts'][0]['Name'], '(')
                ? Http::response(['Contacts' => [['ContactID' => 'contact-new']]], 200)
                : Http::response(['Type' => 'ValidationException', 'Message' => 'A validation exception occurred',
                    'Elements' => [['ValidationErrors' => [['Message' => 'The contact name Sara Parent is already assigned to another contact.']]]]], 400),
        ]);
        $this->connect();
        $this->confirmedPayment(100, ['email' => 'sara@example.test']);

        $this->runPoster();

        $this->assertCount(2, $this->contactPuts);
        $this->assertSame('Sara Parent (sara@example.test)', $this->contactPuts[1]['Contacts'][0]['Name']);
        $this->assertSame('contact-new', $this->transactionPuts[0]['body']['BankTransactions'][0]['Contact']['ContactID']);
        $this->assertSame('posted', XeroPaymentPosting::first()->status);
    }

    public function test_each_product_can_use_its_own_income_account(): void
    {
        $this->connect();
        $uniform = Product::create(['merchant_id' => $this->merchant->id, 'name' => 'Uniform', 'description' => '', 'fee' => 80, 'state' => 'active', 'xero_account_code' => '210']);
        $trip = Product::create(['merchant_id' => $this->merchant->id, 'name' => 'Trip', 'description' => '', 'fee' => 170, 'state' => 'active']);

        $this->confirmedPayment(250, ['details' => [
            ['title' => 'Uniform', 'fee' => 80, 'product_id' => $uniform->id],
            ['title' => 'Trip', 'fee' => 170, 'product_id' => $trip->id],
        ]]);

        $this->runPoster();

        $lines = $this->transactionPuts[0]['body']['BankTransactions'][0]['LineItems'];
        $this->assertCount(2, $lines);
        $this->assertSame(['210', '200'], [$lines[0]['AccountCode'], $lines[1]['AccountCode']]);
        $this->assertEquals([80.0, 170.0], [$lines[0]['UnitAmount'], $lines[1]['UnitAmount']]);
    }

    public function test_one_line_is_used_when_the_items_do_not_add_up_to_the_amount_paid(): void
    {
        $this->connect();
        $this->confirmedPayment(250, ['details' => [['title' => 'Trip', 'fee' => 200, 'product_id' => null]]]);

        $this->runPoster();

        $lines = $this->transactionPuts[0]['body']['BankTransactions'][0]['LineItems'];
        $this->assertCount(1, $lines);
        $this->assertEquals(250.0, $lines[0]['UnitAmount']);
    }

    // -- when Xero says no --------------------------------------------------

    public function test_a_temporary_error_is_retried_later_with_the_same_key(): void
    {
        $this->connect();
        $payment = $this->confirmedPayment();
        $this->fakeXero(['transaction' => fn (array $body) => Http::response('down', 503)]);

        $this->runPoster();

        $posting = XeroPaymentPosting::first();
        $this->assertSame('pending', $posting->status);
        $this->assertSame(1, $posting->attempts);
        $this->assertTrue($posting->next_attempt_at->isFuture());

        // Not tried again until it is due...
        $this->runPoster();
        $this->assertCount(1, $this->transactionPuts);

        // ...and when it is, Xero is back and the same key is used.
        $this->fakeXero();
        $posting->update(['next_attempt_at' => now()->subSecond()]);
        $this->runPoster();

        $this->assertSame('posted', $posting->fresh()->status);
        $this->assertSame("edfundo-pay-{$payment->id}-0", $this->transactionPuts[count($this->transactionPuts) - 1]['key']);
    }

    public function test_a_payment_that_keeps_failing_is_given_up_on(): void
    {
        $this->connect();
        $this->confirmedPayment();
        $this->fakeXero(['transaction' => fn (array $body) => Http::response('down', 500)]);
        $posting = XeroPaymentPosting::first();

        for ($i = 0; $i < count(config('xero.retry_delays')) + 1; $i++) {
            XeroPaymentPosting::query()->update(['next_attempt_at' => now()->subSecond()]);
            $this->runPoster();
        }

        $this->assertSame('failed', $posting->fresh()->status);
    }

    public function test_a_refusal_from_xero_needs_attention_and_is_not_retried(): void
    {
        $this->connect();
        $this->confirmedPayment();
        $this->fakeXero(['transaction' => fn (array $body) => Http::response(['Type' => 'ValidationException', 'Message' => 'A validation exception occurred',
            'Elements' => [['ValidationErrors' => [['Message' => 'Account code \'200\' is not a valid code for this document.']]]]], 400)]);

        $this->runPoster();
        $this->runPoster();

        $posting = XeroPaymentPosting::first();
        $this->assertSame('needs_attention', $posting->status);
        $this->assertStringContainsString("Account code '200' is not a valid code", $posting->last_error);
        $this->assertCount(1, $this->transactionPuts);
    }

    public function test_a_rate_limit_waits_for_the_time_xero_asks(): void
    {
        $this->connect();
        $this->confirmedPayment();
        $this->fakeXero(['transaction' => fn (array $body) => Http::response('slow down', 429, ['Retry-After' => '120'])]);

        $this->runPoster();

        $posting = XeroPaymentPosting::first();
        $this->assertSame('pending', $posting->status);
        $this->assertEqualsWithDelta(120, now()->diffInSeconds($posting->next_attempt_at), 5);
    }

    public function test_trying_again_sends_it_with_a_new_key(): void
    {
        $this->connect();
        $payment = $this->confirmedPayment();
        $this->fakeXero(['transaction' => fn (array $body) => Http::response(['Message' => 'Bad'], 400)]);
        $this->runPoster();
        $posting = XeroPaymentPosting::first();
        $this->assertSame('needs_attention', $posting->status);

        $this->fakeXero();
        $this->asOwner()->post(route('merchant.integrations.xero.retry', $posting->id))->assertRedirect();
        $this->runPoster();

        $this->assertSame('posted', $posting->fresh()->status);
        $this->assertSame("edfundo-pay-{$payment->id}-0", $this->transactionPuts[0]['key']);
        $this->assertSame("edfundo-pay-{$payment->id}-1", $this->transactionPuts[1]['key']);
    }

    public function test_a_merchant_cannot_retry_another_merchants_payment(): void
    {
        $this->connect();
        $this->confirmedPayment();
        $posting = XeroPaymentPosting::first();
        $posting->update(['status' => 'needs_attention']);

        $other = Merchant::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => 'password123', 'is_active' => true, 'must_change_password' => false]);
        $this->flushSession();

        $this->actingAs($other, 'merchants')->post(route('merchant.integrations.xero.retry', $posting->id))->assertNotFound();
        $this->assertSame('needs_attention', $posting->fresh()->status);
    }

    // -- tokens and reconnecting -------------------------------------------

    public function test_an_expiring_token_is_refreshed_before_sending(): void
    {
        $this->connect(['access_token_expires_at' => now()->subMinute()]);
        $this->confirmedPayment();

        $this->runPoster();

        $connection = XeroConnection::first();
        $this->assertSame('new-access', $connection->access_token);
        $this->assertSame('new-refresh', $connection->refresh_token);
        $this->assertSame('posted', XeroPaymentPosting::first()->status);

        $refreshes = Http::recorded(fn (Request $r) => str_contains($r->url(), '/connect/token'));
        $this->assertCount(1, $refreshes);
        $this->assertStringContainsString('grant_type=refresh_token', $refreshes->first()[0]->body());
        $this->assertStringContainsString('refresh_token=old-refresh', $refreshes->first()[0]->body());
    }

    public function test_a_token_xero_turns_down_is_refreshed_and_the_call_retried(): void
    {
        $this->connect();
        $this->confirmedPayment();

        $calls = 0;
        $this->fakeXero(['transaction' => function (array $body) use (&$calls) {
            return ++$calls === 1
                ? Http::response('', 401)
                : Http::response(['BankTransactions' => [['BankTransactionID' => 'tx-ok']]], 200);
        }]);

        $this->runPoster();

        $this->assertSame('posted', XeroPaymentPosting::first()->status);
        $this->assertSame('new-access', XeroConnection::first()->access_token);
    }

    public function test_losing_access_holds_payments_and_emails_the_owner_once(): void
    {
        $this->connect(['access_token_expires_at' => now()->subMinute()]);
        $this->confirmedPayment();
        $this->fakeXero(['token' => fn () => Http::response(['error' => 'invalid_grant'], 400)]);

        $this->runPoster();
        $this->runPoster();

        $connection = XeroConnection::first();
        $this->assertSame('needs_reconnect', $connection->status);
        $this->assertNotNull($connection->reconnect_notified_at);
        Mail::assertSent(XeroReconnectMail::class, 1);
        Mail::assertSent(XeroReconnectMail::class, fn ($mail) => $mail->hasTo('owner@twedex.test'));

        // The payment waits: neither failed nor given up on.
        $posting = XeroPaymentPosting::first();
        $this->assertSame('pending', $posting->status);
        $this->assertSame(0, $posting->attempts);
        $this->assertCount(0, $this->transactionPuts);
    }

    public function test_payments_confirmed_while_disconnected_by_xero_are_kept_and_sent_after_reconnecting(): void
    {
        $connection = $this->connect(['status' => XeroConnection::STATUS_NEEDS_RECONNECT]);

        $this->confirmedPayment();
        $this->runPoster();
        $this->assertSame('pending', XeroPaymentPosting::first()->status);
        $this->assertCount(0, $this->transactionPuts);

        $connection->update(['status' => XeroConnection::STATUS_ACTIVE]);
        $this->runPoster();

        $this->assertSame('posted', XeroPaymentPosting::first()->status);
    }

    // -- invoices in Xero ---------------------------------------------------

    private const INVOICE_SCOPES = 'offline_access accounting.banktransactions accounting.invoices accounting.payments accounting.contacts accounting.settings.read';

    private function createTestInvoice(array $data = []): \Illuminate\Testing\TestResponse
    {
        return $this->asOwner()->post(route('merchant.integrations.xero.test-invoice'), $data + [
            'name' => 'Sara Parent', 'email' => 'sara@example.test', 'amount' => '250',
        ]);
    }

    public function test_a_test_invoice_is_created_in_xero_with_the_pay_link_on_it(): void
    {
        $this->connect(['scopes' => self::INVOICE_SCOPES]);
        $this->fakeXero();

        $this->createTestInvoice()->assertRedirect()->assertSessionHas('success');

        $invoice = Invoice::firstOrFail();
        $link = route('public.invoice.show', $invoice->uuid);

        $this->assertSame('batch', $invoice->link_type);
        $this->assertEquals(250, $invoice->total_fee);

        $this->assertCount(1, $this->invoicePuts);
        $sent = $this->invoicePuts[0]['body']['Invoices'][0];
        $this->assertSame('ACCREC', $sent['Type']);
        $this->assertSame('AUTHORISED', $sent['Status']);
        $this->assertSame('AED', $sent['CurrencyCode']);
        $this->assertSame('NoTax', $sent['LineAmountTypes']);
        $this->assertSame('contact-1', $sent['Contact']['ContactID']);
        $this->assertSame($link, $sent['Url']);
        $this->assertStringContainsString($link, $sent['Reference']);
        $this->assertStringContainsString($link, $sent['LineItems'][0]['Description']);
        $this->assertSame('200', $sent['LineItems'][0]['AccountCode']);
        $this->assertEquals(250, $sent['LineItems'][0]['UnitAmount']);
        $this->assertSame("edfundo-pay-invoice-{$invoice->id}", $this->invoicePuts[0]['key']);

        $row = XeroInvoice::firstOrFail();
        $this->assertSame($invoice->id, $row->invoice_id);
        $this->assertSame('inv-1', $row->xero_invoice_id);
        $this->assertSame('INV-001', $row->xero_invoice_number);
    }

    public function test_a_connection_made_before_invoices_must_reconnect_first(): void
    {
        $this->connect(['scopes' => 'offline_access accounting.banktransactions accounting.contacts accounting.settings.read']);
        $this->fakeXero();

        $this->createTestInvoice()->assertRedirect()->assertSessionHas('error');

        $this->assertCount(0, $this->invoicePuts);
        $this->assertSame(0, Invoice::count());
    }

    public function test_a_refused_invoice_leaves_no_payment_link_behind(): void
    {
        $this->connect(['scopes' => self::INVOICE_SCOPES]);
        $this->fakeXero(['invoice' => fn () => Http::response(['Message' => 'A validation exception occurred', 'Elements' => [['ValidationErrors' => [['Message' => 'Account code 200 is not a valid code']]]]], 400)]);

        $this->createTestInvoice()->assertRedirect()->assertSessionHas('error');

        $this->assertSame(0, Invoice::count());
        $this->assertSame(0, InvoiceDetail::count());
        $this->assertSame(0, XeroInvoice::count());
    }

    public function test_the_test_invoice_form_checks_its_input(): void
    {
        $this->connect(['scopes' => self::INVOICE_SCOPES]);
        $this->fakeXero();

        $this->createTestInvoice(['email' => 'not-an-email', 'amount' => '0'])->assertSessionHasErrors(['email', 'amount']);

        $this->assertCount(0, $this->invoicePuts);
    }

    public function test_paying_a_link_with_a_xero_invoice_records_the_payment_against_that_invoice(): void
    {
        $this->connect(['scopes' => self::INVOICE_SCOPES]);
        $this->fakeXero();

        $payment = $this->confirmedPayment(250);
        XeroInvoice::create([
            'merchant_id' => $this->merchant->id, 'invoice_id' => $payment->invoice_id, 'tenant_id' => 'tenant-1',
            'xero_invoice_id' => 'xinv-9', 'xero_invoice_number' => 'INV-009', 'xero_contact_id' => 'contact-77', 'amount' => 250,
        ]);

        Artisan::call('xero:post-payments');

        $this->assertCount(0, $this->transactionPuts, 'not also recorded as received money');
        $this->assertCount(1, $this->paymentPuts);
        $sent = $this->paymentPuts[0]['body']['Payments'][0];
        $this->assertSame('xinv-9', $sent['Invoice']['InvoiceID']);
        $this->assertSame('bank-1', $sent['Account']['AccountID']);
        $this->assertEquals(250, $sent['Amount']);
        $this->assertSame($payment->invoice->bankNarrative(), $sent['Reference']);
        $this->assertSame("edfundo-pay-{$payment->id}-0", $this->paymentPuts[0]['key']);

        $posting = XeroPaymentPosting::firstOrFail();
        $this->assertSame('posted', $posting->status);
        $this->assertSame('pay-1', $posting->xero_transaction_id);
        $this->assertSame('contact-77', $posting->xero_contact_id);
    }

    public function test_a_payment_xero_refuses_for_an_invoice_needs_attention(): void
    {
        $this->connect(['scopes' => self::INVOICE_SCOPES]);
        $this->fakeXero(['payment' => fn () => Http::response(['Elements' => [['ValidationErrors' => [['Message' => 'Payment amount exceeds the amount outstanding on this document']]]]], 400)]);

        $payment = $this->confirmedPayment(250);
        XeroInvoice::create([
            'merchant_id' => $this->merchant->id, 'invoice_id' => $payment->invoice_id, 'tenant_id' => 'tenant-1',
            'xero_invoice_id' => 'xinv-9', 'amount' => 250,
        ]);

        Artisan::call('xero:post-payments');

        $posting = XeroPaymentPosting::firstOrFail();
        $this->assertSame('needs_attention', $posting->status);
        $this->assertStringContainsString('exceeds', (string) $posting->last_error);
    }

    public function test_links_without_a_xero_invoice_are_still_recorded_as_received_money(): void
    {
        $this->connect(['scopes' => self::INVOICE_SCOPES]);
        $this->fakeXero();

        $this->confirmedPayment(250);
        Artisan::call('xero:post-payments');

        $this->assertCount(1, $this->transactionPuts);
        $this->assertCount(0, $this->paymentPuts);
    }

    public function test_the_page_offers_the_test_invoice_or_asks_for_a_reconnect(): void
    {
        $connection = $this->connect(['scopes' => 'offline_access accounting.contacts']);
        $this->fakeXero();

        $this->asOwner()->get(route('merchant.integrations.xero'))
            ->assertOk()->assertSee('Try an invoice in Xero')->assertSee('Reconnect Xero once')->assertDontSee('Create invoice in Xero');

        $connection->update(['scopes' => self::INVOICE_SCOPES]);
        $this->createTestInvoice()->assertSessionHas('success');

        $this->asOwner()->get(route('merchant.integrations.xero'))
            ->assertOk()->assertSee('Create invoice in Xero')->assertSee('INV-001')->assertSee('Open the pay page');
    }

    public function test_a_matched_contact_with_no_email_gets_the_payers_email_so_xero_can_send_the_invoice(): void
    {
        $this->connect(['scopes' => self::INVOICE_SCOPES]);
        $this->fakeXero(['contacts_get' => fn (string $where) => str_contains($where, 'Name') ? [['ContactID' => 'old-1', 'Name' => 'Sara Parent']] : []]);

        $this->createTestInvoice()->assertSessionHas('success');

        $this->assertSame('old-1', $this->invoicePuts[0]['body']['Invoices'][0]['Contact']['ContactID']);
        $this->assertCount(1, $this->contactUpdates);
        $this->assertSame('old-1', $this->contactUpdates[0]['id']);
        $this->assertSame('sara@example.test', $this->contactUpdates[0]['body']['Contacts'][0]['EmailAddress']);
        $this->assertCount(0, $this->contactPuts, 'no duplicate contact');
    }

    public function test_a_contact_that_already_has_an_email_is_left_alone(): void
    {
        $this->connect(['scopes' => self::INVOICE_SCOPES]);
        $this->fakeXero(['contacts_get' => fn (string $where) => str_contains($where, 'Name') ? [['ContactID' => 'old-1', 'Name' => 'Sara Parent', 'EmailAddress' => 'sara@example.test']] : []]);

        $this->createTestInvoice()->assertSessionHas('success');

        $this->assertCount(0, $this->contactUpdates);
    }

    // -- the "Pay now" button -----------------------------------------------

    /** A Xero invoice with its payment link, ready for the Pay now button to find. */
    private function linkedInvoice(array $overrides = []): XeroInvoice
    {
        $invoice = Invoice::create(['merchant_id' => $this->merchant->id, 'total_fee' => 100, 'status' => InvoiceStatus::Draft, 'link_type' => 'batch']);

        return XeroInvoice::create($overrides + [
            'merchant_id' => $this->merchant->id, 'invoice_id' => $invoice->id, 'tenant_id' => 'tenant-1',
            'xero_invoice_id' => 'xinv-1', 'xero_invoice_number' => 'INV-0001', 'amount' => 100,
        ]);
    }

    public function test_the_pay_now_button_sends_the_payer_to_their_own_payment_page(): void
    {
        $connection = $this->connect(['scopes' => self::INVOICE_SCOPES]);
        $row = $this->linkedInvoice();
        $url = $connection->payNowUrl();

        $this->assertStringContainsString('inv=[INVOICENUMBER]&amount=[AMOUNTDUE]', $url);

        $key = $connection->fresh()->pay_key;
        foreach (['100', '100.00', 'AED 100.00'] as $amount) {
            $this->get(route('public.xero-pay', $key) . '?' . http_build_query(['inv' => 'INV-0001', 'amount' => $amount]))
                ->assertRedirect(route('public.invoice.show', $row->invoice->uuid));
        }
    }

    public function test_the_pay_now_button_shows_nothing_unless_number_and_amount_both_match(): void
    {
        $connection = $this->connect(['scopes' => self::INVOICE_SCOPES]);
        $this->linkedInvoice();
        $connection->payNowUrl();
        $key = $connection->fresh()->pay_key;

        foreach ([
            ['inv' => 'INV-0001', 'amount' => '99.00'],
            ['inv' => 'INV-0001', 'amount' => '[AMOUNTDUE]'],
            ['inv' => 'INV-0001'],
            ['inv' => 'INV-0002', 'amount' => '100'],
            ['amount' => '100'],
        ] as $query) {
            $this->get(route('public.xero-pay', $key) . '?' . http_build_query($query))
                ->assertNotFound()->assertSee("We couldn't find that invoice", false)->assertDontSee('Sara');
        }
    }

    public function test_one_merchants_button_cannot_reach_another_merchants_invoices(): void
    {
        $this->connect(['scopes' => self::INVOICE_SCOPES]);
        $this->linkedInvoice();

        $other = Merchant::create([
            'name' => 'Other School', 'email' => 'owner@other.test', 'password' => 'password123',
        ]);
        $theirs = XeroConnection::create(['merchant_id' => $other->id, 'status' => 'active', 'tenant_id' => 'tenant-2', 'access_token' => 'x', 'refresh_token' => 'y', 'scopes' => self::INVOICE_SCOPES]);
        $theirs->payNowUrl();

        $this->get(route('public.xero-pay', $theirs->fresh()->pay_key) . '?inv=INV-0001&amount=100')->assertNotFound();
        $this->get(route('public.xero-pay', 'not-a-real-key') . '?inv=INV-0001&amount=100')->assertNotFound();
    }

    public function test_the_pay_now_button_is_off_when_xero_is_off(): void
    {
        $connection = $this->connect(['scopes' => self::INVOICE_SCOPES]);
        $this->linkedInvoice();
        $connection->payNowUrl();
        config(['xero.enabled' => false]);

        $this->get(route('public.xero-pay', $connection->fresh()->pay_key) . '?inv=INV-0001&amount=100')->assertNotFound();
    }

    public function test_the_page_shows_the_address_to_give_xero(): void
    {
        $this->connect(['scopes' => self::INVOICE_SCOPES]);
        $this->fakeXero();

        $key = null;
        $this->asOwner()->get(route('merchant.integrations.xero'))->assertOk()->assertSee('Custom payment URL')->assertSee('Add another online payment option')->assertSee('Manage themes')->assertSee('Copy')->assertSee('[INVOICENUMBER]', false);
        $key = XeroConnection::first()->pay_key;
        $this->assertNotEmpty($key);
        $this->assertGreaterThanOrEqual(32, strlen($key));
    }

    // -- bulk: create a trip's invoices in Xero -----------------------------

    /** A product with payers, and a Xero connection ready to invoice. */
    private function tripWithPayers(int $payers = 3, array $connection = []): Product
    {
        $this->connect($connection + ['scopes' => self::INVOICE_SCOPES, 'pay_button_confirmed_at' => now()]);

        $product = Product::create(['merchant_id' => $this->merchant->id, 'name' => 'Japan 2027', 'description' => '', 'fee' => 250, 'state' => 'active', 'xero_account_code' => '210']);

        foreach (range(1, $payers) as $i) {
            app(PayerService::class)->addOne($product, ['name' => "Parent {$i}", 'student_name' => "Child {$i}", 'email' => "parent{$i}@example.test", 'amount' => 250]);
        }

        return $product;
    }

    private function createTripInvoices(Product $product): \Illuminate\Testing\TestResponse
    {
        return $this->asOwner()->post(route('merchant.products.payers.xero-invoices', $product->id));
    }

    public function test_a_trips_unpaid_payers_are_queued_and_then_created_in_xero(): void
    {
        $product = $this->tripWithPayers(3);
        $this->fakeXero();

        $this->createTripInvoices($product)->assertRedirect()->assertSessionHas('success');

        $this->assertSame(3, XeroInvoice::where('status', 'pending')->count());
        $this->assertCount(0, $this->invoicePuts, 'nothing is sent while the request is open');

        Artisan::call('xero:create-invoices');

        $this->assertCount(3, $this->invoicePuts);
        $this->assertSame(3, XeroInvoice::where('status', 'created')->whereNotNull('xero_invoice_number')->count());

        $sent = $this->invoicePuts[0]['body']['Invoices'][0];
        $this->assertSame('Japan 2027', $sent['Reference'], 'the trip, not a long link');
        $this->assertStringNotContainsString('http', $sent['LineItems'][0]['Description']);
        $this->assertStringStartsWith('http', $sent['Url']);
        $this->assertSame('210', $sent['LineItems'][0]['AccountCode'], "the trip's own income account");
        $this->assertSame('AUTHORISED', $sent['Status']);

        // Nobody is emailed by Edfundo Pay.
        Mail::assertNothingSent();
        $this->assertSame(0, Invoice::where('link_email_status', 'queued')->count());

        Artisan::call('xero:create-invoices');
        $this->assertCount(3, $this->invoicePuts, 'a second run creates nothing more');
    }

    public function test_clicking_again_does_not_create_a_second_invoice_for_anyone(): void
    {
        $product = $this->tripWithPayers(2);
        $this->fakeXero();

        $this->createTripInvoices($product)->assertSessionHas('success');
        Artisan::call('xero:create-invoices');
        $this->createTripInvoices($product)->assertSessionHas('error');
        Artisan::call('xero:create-invoices');

        $this->assertCount(2, $this->invoicePuts);
        $this->assertSame(2, XeroInvoice::count());
    }

    public function test_invoices_are_created_a_few_at_a_time(): void
    {
        $product = $this->tripWithPayers(3);
        $this->fakeXero();
        config(['xero.invoice_batch_size' => 2]);

        $this->createTripInvoices($product);

        Artisan::call('xero:create-invoices');
        $this->assertCount(2, $this->invoicePuts);

        Artisan::call('xero:create-invoices');
        $this->assertCount(3, $this->invoicePuts);
    }

    public function test_invoices_wait_until_the_pay_button_is_confirmed_and_xero_allows_invoices(): void
    {
        $product = $this->tripWithPayers(2, ['pay_button_confirmed_at' => null]);
        $this->fakeXero();

        $this->createTripInvoices($product)->assertSessionHas('error');
        $this->assertSame(0, XeroInvoice::count());

        XeroConnection::first()->update(['pay_button_confirmed_at' => now(), 'scopes' => 'offline_access accounting.contacts']);
        $this->createTripInvoices($product)->assertSessionHas('error');
        $this->assertSame(0, XeroInvoice::count());
    }

    public function test_someone_who_paid_while_waiting_is_not_invoiced(): void
    {
        $product = $this->tripWithPayers(2);
        $this->fakeXero();

        $this->createTripInvoices($product);
        $paid = Invoice::orderBy('id')->first();
        $paid->update(['status' => InvoiceStatus::Paid]);

        Artisan::call('xero:create-invoices');

        $this->assertCount(1, $this->invoicePuts);
        $this->assertSame('skipped', XeroInvoice::where('invoice_id', $paid->id)->value('status'));
    }

    public function test_an_invoice_xero_refuses_is_flagged_and_can_be_queued_again(): void
    {
        $product = $this->tripWithPayers(1);
        $this->fakeXero(['invoice' => fn () => Http::response(['Elements' => [['ValidationErrors' => [['Message' => 'Account code 210 is not a valid code']]]]], 400)]);

        $this->createTripInvoices($product);
        Artisan::call('xero:create-invoices');

        $row = XeroInvoice::firstOrFail();
        $this->assertSame('needs_attention', $row->status);
        $this->assertStringContainsString('210', (string) $row->last_error);

        $this->fakeXero();
        $this->createTripInvoices($product)->assertSessionHas('success');
        Artisan::call('xero:create-invoices');

        $this->assertSame('created', $row->fresh()->status);
        $this->assertSame(1, XeroInvoice::count());
    }

    public function test_a_busy_xero_leaves_the_invoice_waiting_to_try_again(): void
    {
        $product = $this->tripWithPayers(1);
        $this->fakeXero(['invoice' => fn () => Http::response('down', 503)]);

        $this->createTripInvoices($product);
        Artisan::call('xero:create-invoices');

        $row = XeroInvoice::firstOrFail();
        $this->assertSame('pending', $row->status);
        $this->assertSame(1, $row->attempts);
        $this->assertTrue($row->next_attempt_at->isFuture());

        Artisan::call('xero:create-invoices');
        $this->assertSame(1, $row->fresh()->attempts, 'not retried before its time');
    }

    public function test_the_product_page_offers_the_button_and_shows_each_payers_xero_status(): void
    {
        $product = $this->tripWithPayers(2);
        $this->fakeXero();

        $this->asOwner()->get(route('merchant.products.show', $product->id))
            ->assertOk()->assertSee('Create invoices in Xero (2)');

        $this->createTripInvoices($product);
        $this->asOwner()->get(route('merchant.products.show', $product->id))
            ->assertOk()->assertSee('Waiting for Xero')->assertDontSee('Create invoices in Xero (');

        Artisan::call('xero:create-invoices');
        $this->asOwner()->get(route('merchant.products.show', $product->id))
            ->assertOk()->assertSee('In Xero INV-001')->assertSee('2 in Xero');

        XeroConnection::first()->update(['pay_button_confirmed_at' => null]);
        $this->asOwner()->get(route('merchant.products.show', $product->id))->assertOk()->assertSee('Pay by Bank button');
    }

    public function test_the_product_page_is_unchanged_for_a_merchant_without_xero(): void
    {
        $product = Product::create(['merchant_id' => $this->merchant->id, 'name' => 'Trip', 'description' => '', 'fee' => 100, 'state' => 'active']);

        $this->asOwner()->get(route('merchant.products.show', $product->id))->assertOk()->assertDontSee('Create invoices in Xero');
    }

    public function test_the_amount_cannot_change_once_the_invoice_is_in_xero(): void
    {
        $product = $this->tripWithPayers(1);
        $this->fakeXero();
        $this->createTripInvoices($product);
        Artisan::call('xero:create-invoices');

        $invoice = Invoice::firstOrFail();

        $this->asOwner()->put(route('merchant.invoices.update', $invoice->id), ['total_fee' => 300])->assertSessionHas('error');
        $this->assertEquals(250, $invoice->fresh()->total_fee);

        $this->asOwner()->put(route('merchant.invoices.update', $invoice->id), ['total_fee' => 250, 'due_date' => '2027-02-01'])->assertSessionMissing('error');
    }

    public function test_the_amount_can_change_when_there_is_no_xero_invoice_yet(): void
    {
        $product = $this->tripWithPayers(1);
        $invoice = Invoice::firstOrFail();

        $this->asOwner()->put(route('merchant.invoices.update', $invoice->id), ['total_fee' => 300])->assertSessionMissing('error');
        $this->assertEquals(300, $invoice->fresh()->total_fee);
    }

    public function test_removing_a_payer_who_is_in_xero_says_to_void_it_there(): void
    {
        $product = $this->tripWithPayers(1);
        $this->fakeXero();
        $this->createTripInvoices($product);
        Artisan::call('xero:create-invoices');

        $invoice = Invoice::firstOrFail();
        $this->asOwner()->post(route('merchant.products.payers.remove', [$product->id, $invoice->id]))
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'void it in Xero'));
    }

    public function test_the_owner_confirms_the_pay_button_and_staff_cannot(): void
    {
        $this->connect(['scopes' => self::INVOICE_SCOPES]);
        $this->fakeXero();

        $this->asOwner()->post(route('merchant.integrations.xero.pay-button'), ['confirmed' => 1])->assertSessionHas('success');
        $this->assertNotNull(XeroConnection::first()->pay_button_confirmed_at);

        $this->asOwner()->post(route('merchant.integrations.xero.pay-button'), ['confirmed' => 0])->assertSessionHas('success');
        $this->assertNull(XeroConnection::first()->pay_button_confirmed_at);

        $staff = MerchantUser::create([
            'merchant_id' => $this->merchant->id, 'name' => 'Staff Person', 'email' => 'staff2@twedex.test',
            'password' => 'memberpass1', 'role' => 'staff',
        ]);
        $this->flushSession();
        $this->withSession(['merchant_member_id' => $staff->id])->actingAs($this->merchant, 'merchants')
            ->post(route('merchant.integrations.xero.pay-button'), ['confirmed' => 1])->assertRedirect();
        $this->assertNull(XeroConnection::first()->pay_button_confirmed_at);
    }

    public function test_payers_with_a_xero_invoice_are_not_emailed_links_or_reminders_by_edfundo_pay(): void
    {
        $product = $this->tripWithPayers(3);
        $this->fakeXero();

        $invoices = Invoice::orderBy('id')->get();
        foreach ($invoices as $invoice) {
            $invoice->forceFill(['link_email_status' => 'sent'])->save();
        }

        // The first payer has an invoice in Xero; the second is waiting for one; the third has neither.
        XeroInvoice::create(['merchant_id' => $this->merchant->id, 'invoice_id' => $invoices[0]->id, 'status' => 'created', 'tenant_id' => 'tenant-1', 'xero_invoice_id' => 'x1', 'xero_invoice_number' => 'INV-001', 'amount' => 250]);
        XeroInvoice::create(['merchant_id' => $this->merchant->id, 'invoice_id' => $invoices[1]->id, 'status' => 'pending', 'tenant_id' => 'tenant-1', 'amount' => 250]);

        ProductReminder::create(['product_id' => $product->id, 'send_date' => now()->toDateString(), 'message' => 'Please pay.']);
        $this->artisan('reminders:send')->assertExitCode(0);

        Mail::assertSent(InvoiceReminderMail::class, 1);
        Mail::assertSent(InvoiceReminderMail::class, fn ($m) => $m->hasTo('parent3@example.test'));
    }

    public function test_the_send_links_button_leaves_out_payers_who_have_a_xero_invoice(): void
    {
        $product = $this->tripWithPayers(3);
        $this->fakeXero();

        $this->assertSame(3, app(PayerService::class)->summary($product)['sendable']);

        $first = Invoice::orderBy('id')->first();
        XeroInvoice::create(['merchant_id' => $this->merchant->id, 'invoice_id' => $first->id, 'status' => 'created', 'tenant_id' => 'tenant-1', 'xero_invoice_id' => 'x1', 'xero_invoice_number' => 'INV-001', 'amount' => 250]);

        $this->assertSame(2, app(PayerService::class)->summary($product)['sendable']);

        $this->asOwner()->post(route('merchant.invoices.resend-link', $first->id))->assertSessionHas('error');
        Mail::assertNothingSent();
    }

    public function test_the_reminders_section_says_xero_payers_are_chased_from_xero(): void
    {
        $product = $this->tripWithPayers(1);
        $this->fakeXero();

        $this->asOwner()->get(route('merchant.products.show', $product->id))->assertOk()->assertDontSee('are not sent these reminders');

        $this->createTripInvoices($product);

        $this->asOwner()->get(route('merchant.products.show', $product->id))->assertOk()->assertSee('are not sent these reminders');
    }

    public function test_the_connection_knows_whether_xero_allowed_invoices(): void
    {
        $this->assertTrue((new XeroConnection(['scopes' => self::INVOICE_SCOPES]))->canInvoice());
        $this->assertFalse((new XeroConnection(['scopes' => 'offline_access accounting.invoices']))->canInvoice());
        $this->assertFalse((new XeroConnection(['scopes' => null]))->canInvoice());
    }

    // -- keeping quiet connections alive ------------------------------------

    private function tokenCalls(): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), '/connect/token'))->count();
    }

    public function test_an_idle_connection_is_refreshed_before_xero_lets_it_expire(): void
    {
        $this->connect(['access_token_expires_at' => now()->subDays(40)]);

        Artisan::call('xero:keep-alive');

        $connection = XeroConnection::first();
        $this->assertSame(1, $this->tokenCalls());
        $this->assertSame('new-refresh', $connection->refresh_token);
        $this->assertTrue($connection->access_token_expires_at->isFuture(), 'the 60-day clock restarts');
        $this->assertSame('active', $connection->status);
        Mail::assertNothingSent();
    }

    public function test_a_connection_used_recently_is_left_alone(): void
    {
        $this->connect(['access_token_expires_at' => now()->subDays(5)]);

        Artisan::call('xero:keep-alive');

        $this->assertSame(0, $this->tokenCalls());
        $this->assertSame('old-refresh', XeroConnection::first()->refresh_token);
    }

    public function test_only_active_connections_are_refreshed(): void
    {
        $connection = $this->connect(['access_token_expires_at' => now()->subDays(40), 'status' => XeroConnection::STATUS_NEEDS_RECONNECT]);
        Artisan::call('xero:keep-alive');

        $connection->update(['status' => XeroConnection::STATUS_DISCONNECTED, 'refresh_token' => null]);
        Artisan::call('xero:keep-alive');

        $this->assertSame(0, $this->tokenCalls());
    }

    public function test_an_expired_connection_is_flagged_and_the_owner_emailed_once(): void
    {
        $this->connect(['access_token_expires_at' => now()->subDays(70)]);
        $this->fakeXero(['token' => fn () => Http::response(['error' => 'invalid_grant'], 400)]);

        Artisan::call('xero:keep-alive');
        Artisan::call('xero:keep-alive');

        $this->assertSame('needs_reconnect', XeroConnection::first()->status);
        Mail::assertSent(XeroReconnectMail::class, 1);
    }

    public function test_a_xero_outage_leaves_the_connection_active_for_tomorrows_run(): void
    {
        $this->connect(['access_token_expires_at' => now()->subDays(40)]);
        $this->fakeXero(['token' => fn () => Http::response('down', 503)]);

        Artisan::call('xero:keep-alive');

        $connection = XeroConnection::first();
        $this->assertSame('active', $connection->status);
        $this->assertSame('old-refresh', $connection->refresh_token);
        Mail::assertNothingSent();
    }

    public function test_keep_alive_does_nothing_when_the_feature_is_off(): void
    {
        $this->connect(['access_token_expires_at' => now()->subDays(40)]);
        config(['xero.enabled' => false]);

        Artisan::call('xero:keep-alive');

        $this->assertSame(0, $this->tokenCalls());
    }

    // -- connecting ---------------------------------------------------------

    public function test_connect_sends_the_merchant_to_xero_with_a_state(): void
    {
        $response = $this->asOwner()->get(route('merchant.integrations.xero.connect'));

        $response->assertRedirect();
        $url = $response->headers->get('Location');
        $this->assertStringStartsWith('https://login.xero.com/identity/connect/authorize?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame('test-client', $q['client_id']);
        $this->assertSame('https://pay.test/merchant/integrations/xero/callback', $q['redirect_uri']);
        $this->assertStringContainsString('accounting.banktransactions', $q['scope']);
        $this->assertStringContainsString('offline_access', $q['scope']);
        $this->assertSame(session('xero_oauth_state'), $q['state']);
    }

    public function test_coming_back_from_xero_connects_the_only_organisation(): void
    {
        $this->asOwner()->withSession(['xero_oauth_state' => 'abc'])
            ->get(route('merchant.integrations.xero.callback', ['code' => 'the-code', 'state' => 'abc']))
            ->assertRedirect(route('merchant.integrations.xero'))
            ->assertSessionHas('success');

        $connection = XeroConnection::first();
        $this->assertSame('active', $connection->status);
        $this->assertSame('tenant-1', $connection->tenant_id);
        $this->assertSame('Twedex Ltd', $connection->tenant_name);
        $this->assertSame('AED', $connection->base_currency);
        $this->assertSame('new-access', $connection->access_token);
        $this->assertFalse($connection->isConfigured(), 'still needs a bank account and income account');

        // The tokens are encrypted in the database, not stored as they are.
        $raw = \DB::table('xero_connections')->first();
        $this->assertStringNotContainsString('new-access', $raw->access_token);
        $this->assertStringNotContainsString('new-refresh', $raw->refresh_token);
    }

    public function test_a_wrong_state_is_refused(): void
    {
        $this->asOwner()->withSession(['xero_oauth_state' => 'abc'])
            ->get(route('merchant.integrations.xero.callback', ['code' => 'the-code', 'state' => 'forged']))
            ->assertRedirect(route('merchant.integrations.xero'))
            ->assertSessionHas('error');

        $this->assertSame(0, XeroConnection::count());
        $tokenCalls = Http::recorded(fn (Request $r) => str_contains($r->url(), '/connect/token'));
        $this->assertCount(0, $tokenCalls);
    }

    public function test_cancelling_at_xero_connects_nothing(): void
    {
        $this->asOwner()->withSession(['xero_oauth_state' => 'abc'])
            ->get(route('merchant.integrations.xero.callback', ['error' => 'access_denied', 'state' => 'abc']))
            ->assertSessionHas('error');

        $this->assertSame(0, XeroConnection::count());
    }

    public function test_with_several_organisations_the_merchant_chooses(): void
    {
        $this->fakeXero(['connections' => [
            ['id' => 'c1', 'tenantId' => 't1', 'tenantName' => 'School A', 'tenantType' => 'ORGANISATION'],
            ['id' => 'c2', 'tenantId' => 't2', 'tenantName' => 'School B', 'tenantType' => 'ORGANISATION'],
            ['id' => 'c3', 'tenantId' => 't3', 'tenantName' => 'An accountant', 'tenantType' => 'PRACTICEMANAGER'],
        ]]);

        $this->asOwner()->withSession(['xero_oauth_state' => 'abc'])
            ->get(route('merchant.integrations.xero.callback', ['code' => 'c', 'state' => 'abc']));

        $this->assertSame('pending', XeroConnection::first()->status);
        $this->assertNull(XeroConnection::first()->tenant_id);

        $this->asOwner()->get(route('merchant.integrations.xero'))
            ->assertOk()->assertSee('School A')->assertSee('School B')->assertDontSee('An accountant');

        $this->asOwner()->post(route('merchant.integrations.xero.organisation'), ['tenant_id' => 't2'])
            ->assertRedirect(route('merchant.integrations.xero'));

        $connection = XeroConnection::first();
        $this->assertSame('active', $connection->status);
        $this->assertSame('t2', $connection->tenant_id);
        $this->assertSame('School B', $connection->tenant_name);

        $this->asOwner()->post(route('merchant.integrations.xero.organisation'), ['tenant_id' => 'not-shared'])
            ->assertRedirect(route('merchant.integrations.xero'));
        $this->assertSame('t2', $connection->fresh()->tenant_id);
    }

    public function test_reconnecting_the_same_organisation_keeps_the_settings(): void
    {
        $this->connect(['status' => XeroConnection::STATUS_NEEDS_RECONNECT, 'reconnect_notified_at' => now()]);

        $this->asOwner()->withSession(['xero_oauth_state' => 'abc'])
            ->get(route('merchant.integrations.xero.callback', ['code' => 'c', 'state' => 'abc']));

        $connection = XeroConnection::first();
        $this->assertSame('active', $connection->status);
        $this->assertSame('bank-1', $connection->bank_account_id);
        $this->assertNull($connection->reconnect_notified_at);
        $this->assertSame(1, XeroConnection::count());
    }

    // -- settings -----------------------------------------------------------

    public function test_the_settings_page_lists_aed_banks_and_income_accounts_only(): void
    {
        $this->connect(['bank_account_id' => null, 'default_account_code' => null]);

        $this->asOwner()->get(route('merchant.integrations.xero'))
            ->assertOk()
            ->assertSee('Business Bank')
            ->assertDontSee('Dollar Bank')
            ->assertSee('Trip income')
            ->assertSee('Uniform income')
            ->assertDontSee('Advertising');
    }

    public function test_saving_the_settings_stores_the_accounts_and_product_overrides(): void
    {
        $this->connect(['bank_account_id' => null, 'default_account_code' => null]);
        $uniform = Product::create(['merchant_id' => $this->merchant->id, 'name' => 'Uniform', 'description' => '', 'fee' => 80, 'state' => 'active']);
        $other = Merchant::create(['name' => 'Other', 'email' => 'o@example.test', 'password' => 'password123', 'is_active' => true, 'must_change_password' => false]);
        $theirs = Product::create(['merchant_id' => $other->id, 'name' => 'Theirs', 'description' => '', 'fee' => 10, 'state' => 'active']);

        $this->asOwner()->post(route('merchant.integrations.xero.settings'), [
            'bank_account_id' => 'bank-1',
            'default_account_code' => '200',
            'product_account' => [$uniform->id => '210', $theirs->id => '210'],
        ])->assertSessionHas('success');

        $connection = XeroConnection::first();
        $this->assertSame('bank-1', $connection->bank_account_id);
        $this->assertSame('Business Bank', $connection->bank_account_name);
        $this->assertSame('200', $connection->default_account_code);
        $this->assertSame('Trip income', $connection->default_account_name);
        $this->assertTrue($connection->isConfigured());
        $this->assertSame('210', $uniform->fresh()->xero_account_code);
        $this->assertNull($theirs->fresh()->xero_account_code, "another merchant's product is not changed");

        // Clearing the box goes back to the default.
        $this->asOwner()->post(route('merchant.integrations.xero.settings'), [
            'bank_account_id' => 'bank-1', 'default_account_code' => '200', 'product_account' => [$uniform->id => ''],
        ]);
        $this->assertNull($uniform->fresh()->xero_account_code);
    }

    public function test_accounts_that_are_not_in_xero_are_refused(): void
    {
        $this->connect(['bank_account_id' => null, 'default_account_code' => null]);

        foreach ([
            ['bank_account_id' => 'bank-usd', 'default_account_code' => '200'],   // not an AED bank
            ['bank_account_id' => 'bank-1', 'default_account_code' => '400'],     // an expense account
            ['bank_account_id' => 'bank-1', 'default_account_code' => '200', 'product_account' => [1 => '999']],
        ] as $input) {
            $this->asOwner()->post(route('merchant.integrations.xero.settings'), $input)->assertSessionHas('error');
        }

        $this->assertNull(XeroConnection::first()->bank_account_id);
    }

    public function test_an_organisation_in_another_currency_cannot_be_set_up(): void
    {
        $this->connect(['base_currency' => 'GBP', 'bank_account_id' => null, 'default_account_code' => null]);

        $this->asOwner()->post(route('merchant.integrations.xero.settings'), ['bank_account_id' => 'bank-1', 'default_account_code' => '200'])
            ->assertSessionHas('error');

        $this->assertNull(XeroConnection::first()->bank_account_id);
        $this->asOwner()->get(route('merchant.integrations.xero'))->assertSee('uses GBP');
    }

    // -- who can see it -----------------------------------------------------

    public function test_only_the_owner_can_use_the_xero_page(): void
    {
        $this->connect();
        $staff = MerchantUser::create([
            'merchant_id' => $this->merchant->id, 'name' => 'Staff Person', 'email' => 'staff@twedex.test',
            'password' => 'memberpass1', 'role' => 'staff',
        ]);

        $this->withSession(['merchant_member_id' => $staff->id])->actingAs($this->merchant, 'merchants')
            ->get(route('merchant.integrations.xero'))->assertRedirect()->assertSessionHas('error');

        $this->withSession(['merchant_member_id' => $staff->id])->actingAs($this->merchant, 'merchants')
            ->post(route('merchant.integrations.xero.disconnect'))->assertRedirect()->assertSessionHas('error');

        $this->assertSame('active', XeroConnection::first()->status);
    }

    public function test_the_page_is_not_there_when_the_feature_is_off(): void
    {
        config(['xero.enabled' => false]);

        $this->asOwner()->get(route('merchant.integrations.xero'))->assertNotFound();
        $this->asOwner()->get(route('merchant.integrations.xero.connect'))->assertNotFound();
        $this->asOwner()->get(route('merchant.settings.api-keys'))->assertOk()->assertDontSee('integrations/xero');
    }

    public function test_the_xero_tab_shows_when_the_feature_is_on(): void
    {
        $this->asOwner()->get(route('merchant.settings.api-keys'))->assertOk()->assertSee(route('merchant.integrations.xero'));
    }

    // -- disconnecting ------------------------------------------------------

    public function test_disconnecting_wipes_the_tokens_and_flags_what_was_waiting(): void
    {
        $this->connect();
        $this->confirmedPayment();

        $this->asOwner()->post(route('merchant.integrations.xero.disconnect'))->assertRedirect(route('merchant.integrations.xero'));

        $connection = XeroConnection::first();
        $this->assertSame('disconnected', $connection->status);
        $this->assertNull($connection->access_token);
        $this->assertNull($connection->refresh_token);

        $deleted = Http::recorded(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), '/connections/conn-1'));
        $this->assertCount(1, $deleted);

        $posting = XeroPaymentPosting::first();
        $this->assertSame('needs_attention', $posting->status);
        $this->assertStringContainsString('disconnected', $posting->last_error);

        // And nothing new is queued afterwards.
        $this->confirmedPayment();
        $this->assertSame(1, XeroPaymentPosting::count());
    }

    // -- showing it ---------------------------------------------------------

    public function test_payments_show_whether_they_reached_xero(): void
    {
        $this->connect();
        $payment = $this->confirmedPayment();
        $this->runPoster();

        $this->asOwner()->get(route('merchant.payments.index'))->assertOk()->assertSee('Xero: Sent to Xero');
        $this->asOwner()->get(route('merchant.payments.show', $payment->id))->assertOk()->assertSee('Sent to Xero');
        $this->asOwner()->get(route('merchant.integrations.xero'))->assertOk()->assertSee('Edfundo Pay', false)->assertSee('#' . $payment->id);
    }
}
