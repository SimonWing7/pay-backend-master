<?php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Models\Consumer;
use App\Models\Invoice;
use App\Models\InvoiceDetail;
use App\Models\Product;
use App\Models\XeroInvoice;
use App\Models\XeroConnection;
use App\Models\XeroPaymentPosting;
use App\Services\XeroApiException;
use App\Services\XeroService;
use App\Enums\InvoiceStatus;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * The merchant's Xero settings (owners only): connect, choose where payments
 * are recorded, see what was sent. See docs/xero-integration-design.md.
 */
class XeroController extends Controller
{
    public function __construct(protected XeroService $xero)
    {
    }

    private function ensureEnabled(): void
    {
        abort_unless($this->xero->isEnabled(), 404);
    }

    private function connectionFor(Request $request): ?XeroConnection
    {
        return XeroConnection::where('merchant_id', $request->user()->id)->first();
    }

    public function show(Request $request): View
    {
        $this->ensureEnabled();

        $merchant = $request->user();
        $connection = $this->connectionFor($request);
        $accounts = null;
        $organisations = null;
        $problem = null;

        if ($connection && $connection->status === XeroConnection::STATUS_PENDING) {
            try {
                $organisations = $this->xero->connectedOrganisations($connection);
            } catch (XeroApiException $e) {
                $problem = $e->getMessage();
            }
        } elseif ($connection && $connection->isActive() && $connection->tenant_id) {
            try {
                $accounts = $this->xero->accounts($connection, $request->boolean('refresh'));
            } catch (XeroApiException $e) {
                $problem = $e->getMessage();
            }
        }

        $products = $connection && $connection->tenant_id
            ? Product::where('merchant_id', $merchant->id)->where('state', 'active')->orderBy('name')->limit(100)->get(['id', 'name', 'xero_account_code'])
            : collect();

        $postings = $connection
            ? XeroPaymentPosting::with('payment.invoice.invoiceDetails')->where('merchant_id', $merchant->id)->latest('id')->limit(20)->get()
            : collect();

        $attention = $connection
            ? XeroPaymentPosting::where('merchant_id', $merchant->id)->whereIn('status', [XeroPaymentPosting::FAILED, XeroPaymentPosting::NEEDS_ATTENTION])->count()
            : 0;

        $testInvoices = $connection
            ? XeroInvoice::with('invoice')->where('merchant_id', $merchant->id)->latest('id')->limit(10)->get()
            : collect();

        return view('merchant.settings.xero', compact('connection', 'accounts', 'organisations', 'problem', 'products', 'postings', 'attention', 'testInvoices'));
    }

    public function connect(Request $request): RedirectResponse
    {
        $this->ensureEnabled();

        $state = Str::random(40);
        $request->session()->put('xero_oauth_state', $state);

        return redirect()->away($this->xero->authorizeUrl($state));
    }

    public function callback(Request $request): RedirectResponse
    {
        $this->ensureEnabled();

        $back = redirect()->route('merchant.integrations.xero');
        $expected = $request->session()->pull('xero_oauth_state');

        if ($request->filled('error')) {
            return $back->with('error', 'Xero was not connected: the sign-in was cancelled or refused.');
        }

        if (!$expected || !hash_equals($expected, (string) $request->query('state'))) {
            return $back->with('error', 'That sign-in link has expired. Please click Connect Xero again.');
        }

        if (!$request->filled('code')) {
            return $back->with('error', 'Xero did not send a sign-in code. Please try again.');
        }

        try {
            $connection = $this->xero->connect($request->user(), (string) $request->query('code'));
        } catch (XeroApiException $e) {
            return $back->with('error', $e->getMessage());
        }

        return $back->with('success', $connection->status === XeroConnection::STATUS_PENDING
            ? 'Signed in to Xero. Now choose which organisation to connect.'
            : 'Connected to ' . ($connection->tenant_name ?: 'Xero') . '. Choose where payments are recorded below.');
    }

    public function organisation(Request $request): RedirectResponse
    {
        $this->ensureEnabled();

        $data = $request->validate(['tenant_id' => 'required|string']);
        $connection = $this->connectionFor($request);

        if (!$connection || $connection->status !== XeroConnection::STATUS_PENDING) {
            return redirect()->route('merchant.integrations.xero');
        }

        try {
            $chosen = collect($this->xero->connectedOrganisations($connection))->firstWhere('tenantId', $data['tenant_id']);

            if (!$chosen) {
                return back()->with('error', 'That organisation is not shared with Edfundo Pay.');
            }

            $this->xero->useOrganisation($connection, $chosen);
        } catch (XeroApiException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('merchant.integrations.xero')->with('success', 'Connected to ' . $connection->tenant_name . '.');
    }

    public function settings(Request $request): RedirectResponse
    {
        $this->ensureEnabled();

        $connection = $this->connectionFor($request);

        if (!$connection || !$connection->isActive() || !$connection->tenant_id) {
            return redirect()->route('merchant.integrations.xero')->with('error', 'Connect Xero first.');
        }

        if ($connection->base_currency !== config('xero.currency')) {
            return back()->with('error', 'Edfundo Pay takes payments in ' . config('xero.currency') . ', so it can only send them to a Xero organisation whose currency is ' . config('xero.currency') . '.');
        }

        $data = $request->validate([
            'bank_account_id' => 'required|string',
            'default_account_code' => 'required|string|max:50',
            'product_account' => 'nullable|array',
            'product_account.*' => 'nullable|string|max:50',
        ]);

        try {
            $accounts = $this->xero->accounts($connection);
        } catch (XeroApiException $e) {
            return back()->with('error', $e->getMessage());
        }

        $bank = collect($accounts['banks'])->firstWhere('id', $data['bank_account_id']);
        $income = collect($accounts['income'])->keyBy('code');

        if (!$bank) {
            return back()->withInput()->with('error', 'Choose one of the bank accounts listed.');
        }

        if (!$income->has($data['default_account_code'])) {
            return back()->withInput()->with('error', 'Choose one of the income accounts listed.');
        }

        $overrides = collect($data['product_account'] ?? [])->filter(fn ($code) => $code !== null && $code !== '');

        foreach ($overrides as $code) {
            if (!$income->has($code)) {
                return back()->withInput()->with('error', 'One of the product income accounts is not in your Xero chart of accounts.');
            }
        }

        $connection->update([
            'bank_account_id' => $bank['id'],
            'bank_account_name' => $bank['name'],
            'default_account_code' => $data['default_account_code'],
            'default_account_name' => $income[$data['default_account_code']]['name'],
        ]);

        // Only this merchant's own products can be changed.
        Product::where('merchant_id', $request->user()->id)
            ->whereIn('id', array_keys($data['product_account'] ?? []))
            ->get()
            ->each(fn (Product $product) => $product->update([
                'xero_account_code' => $overrides->get($product->id),
            ]));

        return back()->with('success', 'Saved. Payments confirmed from now on are sent to Xero.');
    }

    /** The owner says they have (or have not) added the Pay by Bank button in Xero. */
    public function confirmButton(Request $request): RedirectResponse
    {
        $this->ensureEnabled();

        $connection = $this->connectionFor($request);

        if (!$connection || !$connection->isActive()) {
            return back()->with('error', 'Connect Xero first.');
        }

        $confirmed = $request->boolean('confirmed');
        $connection->update(['pay_button_confirmed_at' => $confirmed ? now() : null]);

        return back()->with('success', $confirmed
            ? 'Thanks. You can now create invoices in Xero from a product\'s payer list.'
            : 'Marked as not added. Invoices will not be created in Xero until you confirm it again.');
    }

    /**
     * TEST BUILD: make a real payment link for a test parent and an invoice for
     * it in Xero, with the link on the invoice, so the owner can send it from
     * Xero and see how it looks. Paying the link records the payment against
     * that invoice.
     */
    public function testInvoice(Request $request): RedirectResponse
    {
        $this->ensureEnabled();

        $connection = $this->connectionFor($request);

        if (!$connection || !$connection->isActive() || !$connection->isConfigured()) {
            return back()->with('error', 'Connect Xero and save a bank account and an income account first.');
        }

        if (!$connection->canInvoice()) {
            return back()->with('error', 'Reconnect Xero once so it can allow invoices.');
        }

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'amount' => 'required|numeric|min:1|max:100000',
        ]);

        $merchant = $request->user();
        $consumer = Consumer::firstOrCreate(
            ['merchant_id' => $merchant->id, 'email' => $data['email'], 'name' => $data['name']]
        );

        $invoice = Invoice::create([
            'merchant_id' => $merchant->id,
            'consumer_id' => $consumer->id,
            'total_fee' => round((float) $data['amount'], 2),
            'status' => InvoiceStatus::Draft,
            'link_type' => 'batch',
            'link_email_status' => 'not_sent',
        ]);

        InvoiceDetail::create([
            'invoice_id' => $invoice->id,
            'consumer_id' => $consumer->id,
            'fee' => $invoice->total_fee,
            'title' => 'Test invoice',
        ]);

        try {
            $this->xero->createInvoice($connection, $invoice, $data['name'], $data['email']);
        } catch (XeroApiException $e) {
            // Nothing in Xero, so take our side back out rather than leave a link that goes nowhere.
            $invoice->invoiceDetails()->forceDelete();
            $invoice->forceDelete();

            return back()->withInput()->with('error', 'Xero did not create the invoice: ' . $e->getMessage());
        }

        return back()->with('success', 'Invoice created in Xero. Open it there and send it to yourself to see how the link looks.');
    }

    public function retry(Request $request, int $id): RedirectResponse
    {
        $this->ensureEnabled();

        $posting = XeroPaymentPosting::where('merchant_id', $request->user()->id)->findOrFail($id);

        if ($posting->canRetry()) {
            $posting->update([
                'status' => XeroPaymentPosting::PENDING,
                'attempts' => 0,
                'generation' => $posting->generation + 1,
                'next_attempt_at' => null,
                'last_error' => null,
            ]);
        }

        return back()->with('success', 'Payment #' . $posting->app_user_payment_id . ' will be sent to Xero again within a minute.');
    }

    public function disconnect(Request $request): RedirectResponse
    {
        $this->ensureEnabled();

        $connection = $this->connectionFor($request);

        if ($connection) {
            $this->xero->disconnect($connection);
        }

        return redirect()->route('merchant.integrations.xero')->with('success', 'Xero has been disconnected.');
    }
}
