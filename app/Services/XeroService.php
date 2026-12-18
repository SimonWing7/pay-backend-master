<?php

namespace App\Services;

use App\Mail\XeroReconnectMail;
use App\Models\AppUserPayment;
use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\Merchant;
use App\Models\Product;
use App\Models\XeroConnection;
use App\Models\XeroContact;
use App\Models\XeroInvoice;
use App\Models\XeroPaymentPosting;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Edfundo Pay's side of the Xero connection: signing a merchant in, keeping the
 * tokens fresh, and recording each confirmed payment in their books as
 * "received money" against the bank account they chose.
 */
class XeroService extends Service
{
    // -- Setup --------------------------------------------------------------

    public function isEnabled(): bool
    {
        return (bool) config('xero.enabled')
            && config('xero.client_id') !== ''
            && config('xero.client_secret') !== '';
    }

    public function redirectUri(): string
    {
        return config('xero.redirect_uri') ?: route('merchant.integrations.xero.callback');
    }

    public function authorizeUrl(string $state): string
    {
        return config('xero.authorize_url') . '?' . http_build_query([
            'response_type' => 'code',
            'client_id' => config('xero.client_id'),
            'redirect_uri' => $this->redirectUri(),
            'scope' => config('xero.scopes'),
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    // -- Connecting ---------------------------------------------------------

    /**
     * Finish signing in: swap the code for tokens and note which Xero
     * organisation(s) the merchant allowed. With exactly one organisation it is
     * used straight away; with several the merchant chooses (status "pending").
     */
    public function connect(Merchant $merchant, string $code): XeroConnection
    {
        $tokens = $this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->redirectUri(),
        ]);

        $organisations = $this->organisations($tokens['access_token']);

        if ($organisations === []) {
            throw new XeroApiException('No Xero organisation was shared with Edfundo Pay. Try again and tick the organisation to connect.', XeroApiException::PERMANENT);
        }

        $connection = XeroConnection::firstOrNew(['merchant_id' => $merchant->id]);
        $connection->fill([
            'access_token' => $tokens['access_token'],
            'refresh_token' => $tokens['refresh_token'],
            'access_token_expires_at' => now()->addSeconds((int) ($tokens['expires_in'] ?? 1800)),
            'scopes' => $tokens['scope'] ?? null,
            'last_error' => null,
            'reconnect_notified_at' => null,
        ]);

        // A merchant reconnecting the organisation they already had keeps their choices.
        $previous = $connection->tenant_id;
        $same = $previous ? collect($organisations)->firstWhere('tenantId', $previous) : null;

        if ($same) {
            $this->useOrganisation($connection, $same);
        } elseif (count($organisations) === 1) {
            $this->useOrganisation($connection, $organisations[0]);
        } else {
            $this->resetOrganisation($connection);
            $connection->status = XeroConnection::STATUS_PENDING;
            $connection->save();
        }

        return $connection;
    }

    /** Point the connection at one organisation and read its currency. */
    public function useOrganisation(XeroConnection $connection, array $organisation): void
    {
        if ($connection->tenant_id !== $organisation['tenantId']) {
            $this->resetOrganisation($connection);
        }

        $connection->fill([
            'tenant_id' => $organisation['tenantId'],
            'tenant_name' => $organisation['tenantName'] ?? null,
            'xero_connection_id' => $organisation['id'] ?? $connection->xero_connection_id,
            'status' => XeroConnection::STATUS_ACTIVE,
            'connected_at' => $connection->connected_at ?? now(),
        ]);
        $connection->save();

        try {
            $org = $this->request($connection, 'GET', '/Organisation')['Organisations'][0] ?? [];
            $connection->base_currency = $org['BaseCurrency'] ?? null;
            $connection->save();
        } catch (XeroApiException $e) {
            Log::warning('Xero: could not read organisation', ['merchant_id' => $connection->merchant_id, 'error' => $e->getMessage()]);
        }
    }

    private function resetOrganisation(XeroConnection $connection): void
    {
        $connection->fill([
            'tenant_id' => null, 'tenant_name' => null, 'base_currency' => null,
            'bank_account_id' => null, 'bank_account_name' => null,
            'default_account_code' => null, 'default_account_name' => null,
        ]);
    }

    /** The organisations (not practices) the signed-in person has shared. */
    public function organisations(string $accessToken): array
    {
        try {
            $response = Http::withToken($accessToken)->acceptJson()->timeout(20)->get(config('xero.connections_url'));
        } catch (ConnectionException $e) {
            throw new XeroApiException('Could not reach Xero. Please try again.', XeroApiException::TEMPORARY);
        }

        if (!$response->successful()) {
            throw new XeroApiException('Xero would not list the organisations.', $response->serverError() ? XeroApiException::TEMPORARY : XeroApiException::PERMANENT, $response->status());
        }

        return collect($response->json() ?? [])
            ->filter(fn ($c) => ($c['tenantType'] ?? 'ORGANISATION') === 'ORGANISATION')
            ->values()
            ->all();
    }

    /** The organisations currently shared with this merchant's sign-in (for the chooser). */
    public function connectedOrganisations(XeroConnection $connection): array
    {
        return $this->organisations($this->accessToken($connection));
    }

    /** Sign out at Xero and wipe the tokens. Best effort: the local wipe always happens. */
    public function disconnect(XeroConnection $connection): void
    {
        try {
            if ($connection->xero_connection_id && $connection->access_token) {
                Http::withToken($this->accessToken($connection))->timeout(15)
                    ->delete(config('xero.connections_url') . '/' . $connection->xero_connection_id);
            }
        } catch (\Throwable $e) {
            Log::info('Xero: disconnect at Xero failed (continuing)', ['merchant_id' => $connection->merchant_id, 'error' => $e->getMessage()]);
        }

        $connection->update([
            'status' => XeroConnection::STATUS_DISCONNECTED,
            'access_token' => null,
            'refresh_token' => null,
            'access_token_expires_at' => null,
            'xero_connection_id' => null,
        ]);

        // Anything still waiting can no longer be sent; say so rather than leave it hanging.
        XeroPaymentPosting::where('merchant_id', $connection->merchant_id)
            ->where('status', XeroPaymentPosting::PENDING)
            ->update([
                'status' => XeroPaymentPosting::NEEDS_ATTENTION,
                'last_error' => 'Xero was disconnected before this payment was sent.',
            ]);
    }

    // -- Tokens -------------------------------------------------------------

    private function tokenRequest(array $form): array
    {
        try {
            $response = Http::withBasicAuth((string) config('xero.client_id'), (string) config('xero.client_secret'))
                ->asForm()->acceptJson()->timeout(20)
                ->post(config('xero.token_url'), $form);
        } catch (ConnectionException $e) {
            throw new XeroApiException('Could not reach Xero. Please try again.', XeroApiException::TEMPORARY);
        }

        if ($response->successful() && $response->json('access_token')) {
            return $response->json();
        }

        $error = (string) $response->json('error');

        if ($response->status() === 400 && in_array($error, ['invalid_grant', 'invalid_client', 'unauthorized_client'], true)) {
            throw new XeroApiException("Xero refused the sign-in ({$error}).", XeroApiException::AUTH, 400);
        }

        throw new XeroApiException(
            'Xero sign-in failed' . ($error !== '' ? " ({$error})" : '') . '.',
            ($response->serverError() || $response->status() === 429) ? XeroApiException::TEMPORARY : XeroApiException::PERMANENT,
            $response->status()
        );
    }

    /**
     * A valid access token, refreshing it first when it is about to expire.
     * Xero's refresh tokens are single-use, so two processes refreshing at once
     * would lock the merchant out: the refresh is done under a lock, and the
     * stored tokens are re-read inside it in case someone else just did it.
     *
     * @param string|null $rejected a token Xero just turned down; forces a refresh
     */
    public function accessToken(XeroConnection $connection, ?string $rejected = null): string
    {
        if (!$connection->refresh_token) {
            throw new XeroApiException('Xero is not connected.', XeroApiException::AUTH);
        }

        if ($this->tokenIsFresh($connection, $rejected)) {
            return $connection->access_token;
        }

        $lock = Cache::lock('xero-refresh:' . $connection->id, 20);

        try {
            $lock->block(15);
        } catch (LockTimeoutException $e) {
            throw new XeroApiException('Another Xero refresh is in progress.', XeroApiException::TEMPORARY);
        }

        try {
            $connection->refresh();

            if (!$connection->refresh_token) {
                throw new XeroApiException('Xero is not connected.', XeroApiException::AUTH);
            }

            if ($this->tokenIsFresh($connection, $rejected)) {
                return $connection->access_token;
            }

            try {
                $tokens = $this->tokenRequest([
                    'grant_type' => 'refresh_token',
                    'refresh_token' => $connection->refresh_token,
                ]);
            } catch (XeroApiException $e) {
                if ($e->kind === XeroApiException::AUTH) {
                    $this->markNeedsReconnect($connection, 'Xero no longer accepts this connection.');
                }
                throw $e;
            }

            $connection->update([
                'access_token' => $tokens['access_token'],
                'refresh_token' => $tokens['refresh_token'] ?? $connection->refresh_token,
                'access_token_expires_at' => now()->addSeconds((int) ($tokens['expires_in'] ?? 1800)),
            ]);

            return $connection->access_token;
        } finally {
            $lock->release();
        }
    }

    private function tokenIsFresh(XeroConnection $connection, ?string $rejected): bool
    {
        return $connection->access_token
            && $connection->access_token !== $rejected
            && $connection->access_token_expires_at
            && $connection->access_token_expires_at->gt(now()->addSeconds(60));
    }

    /** The connection has lost access: hold payments and tell the merchant, once. */
    public function markNeedsReconnect(XeroConnection $connection, string $reason): void
    {
        $connection->update([
            'status' => XeroConnection::STATUS_NEEDS_RECONNECT,
            'last_error' => $reason,
        ]);

        if ($connection->reconnect_notified_at) {
            return;
        }

        $connection->loadMissing('merchant');
        $to = $connection->merchant?->email;

        if ($to) {
            try {
                Mail::to($to)->send(new XeroReconnectMail($connection->merchant));
                $connection->update(['reconnect_notified_at' => now()]);
            } catch (\Throwable $e) {
                Log::error('Xero reconnect email failed', ['merchant_id' => $connection->merchant_id, 'error' => $e->getMessage()]);
            }
        }
    }

    // -- Calling Xero -------------------------------------------------------

    /**
     * One call to the Xero accounting API for the merchant's organisation.
     *
     * @throws XeroApiException
     */
    public function request(XeroConnection $connection, string $method, string $path, array $query = [], ?array $json = null, array $headers = []): array
    {
        if (!$connection->tenant_id) {
            throw new XeroApiException('No Xero organisation is chosen.', XeroApiException::PERMANENT);
        }

        $token = $this->accessToken($connection);
        $response = $this->send($connection, $token, $method, $path, $query, $json, $headers);

        if ($response->status() === 401) {
            // The token was turned down early (e.g. revoked and reissued): refresh once and retry.
            $token = $this->accessToken($connection, $token);
            $response = $this->send($connection, $token, $method, $path, $query, $json, $headers);
        }

        return $this->handle($connection, $response);
    }

    private function send(XeroConnection $connection, string $token, string $method, string $path, array $query, ?array $json, array $headers): Response
    {
        $options = [];
        if ($query !== []) {
            $options['query'] = $query;
        }
        if ($json !== null) {
            $options['json'] = $json;
        }

        try {
            return Http::withToken($token)
                ->withHeaders(array_merge(['Xero-Tenant-Id' => $connection->tenant_id, 'Accept' => 'application/json'], $headers))
                ->timeout(25)
                ->send(strtoupper($method), config('xero.api_url') . $path, $options);
        } catch (ConnectionException $e) {
            throw new XeroApiException('Could not reach Xero.', XeroApiException::TEMPORARY);
        }
    }

    private function handle(XeroConnection $connection, Response $response): array
    {
        if ($response->successful()) {
            return $response->json() ?? [];
        }

        $status = $response->status();

        if ($status === 401 || $status === 403) {
            $this->markNeedsReconnect($connection, 'Xero refused access. Reconnect Xero to continue.');
            throw new XeroApiException('Xero refused access. Reconnect Xero to continue.', XeroApiException::AUTH, $status);
        }

        if ($status === 429) {
            throw new XeroApiException('Xero says too many requests; waiting.', XeroApiException::TEMPORARY, 429, (int) $response->header('Retry-After') ?: 60);
        }

        if ($status >= 500) {
            throw new XeroApiException("Xero had a problem (HTTP {$status}).", XeroApiException::TEMPORARY, $status);
        }

        throw new XeroApiException($this->errorMessage($response), XeroApiException::PERMANENT, $status);
    }

    /** Xero's own words for what was wrong, without tokens or the whole body. */
    private function errorMessage(Response $response): string
    {
        $json = $response->json();
        $messages = [];

        if (is_array($json)) {
            foreach (($json['Elements'] ?? []) as $element) {
                foreach (($element['ValidationErrors'] ?? []) as $error) {
                    $messages[] = $error['Message'] ?? null;
                }
            }
            foreach (($json['ValidationErrors'] ?? []) as $error) {
                $messages[] = $error['Message'] ?? null;
            }
            if ($messages === [] && !empty($json['Message'])) {
                $messages[] = $json['Message'];
            }
            if ($messages === [] && !empty($json['Detail'])) {
                $messages[] = $json['Detail'];
            }
        }

        $messages = array_values(array_unique(array_filter($messages)));

        return $messages !== []
            ? mb_substr(implode(' ', $messages), 0, 500)
            : "Xero refused the request (HTTP {$response->status()}).";
    }

    // -- The merchant's chart of accounts -----------------------------------

    /**
     * The bank accounts and income accounts to choose from. Cached for a few
     * minutes: Xero limits calls per day and the settings page is revisited.
     *
     * @return array{banks: list<array>, income: list<array>}
     */
    public function accounts(XeroConnection $connection, bool $fresh = false): array
    {
        $key = "xero-accounts:{$connection->id}:{$connection->tenant_id}";

        if ($fresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, 300, function () use ($connection) {
            $banks = [];
            $income = [];

            foreach (($this->request($connection, 'GET', '/Accounts')['Accounts'] ?? []) as $account) {
                if (($account['Status'] ?? '') !== 'ACTIVE') {
                    continue;
                }

                if (($account['Type'] ?? '') === 'BANK') {
                    $currency = $account['CurrencyCode'] ?? null;
                    if ($currency === null || $currency === config('xero.currency')) {
                        $banks[] = ['id' => $account['AccountID'], 'name' => $account['Name'], 'code' => $account['Code'] ?? ''];
                    }
                } elseif (($account['Class'] ?? '') === 'REVENUE' && !empty($account['Code'])) {
                    $income[] = ['code' => (string) $account['Code'], 'name' => $account['Name']];
                }
            }

            usort($banks, fn ($a, $b) => strcasecmp($a['name'], $b['name']));
            usort($income, fn ($a, $b) => strnatcasecmp($a['code'], $b['code']));

            return ['banks' => $banks, 'income' => $income];
        });
    }

    // -- Sending payments ---------------------------------------------------

    /**
     * Called when a payment is confirmed. Queues it for Xero if the merchant has
     * finished connecting; never throws, so it can never get in the way of the
     * payment itself.
     */
    public function queuePosting(AppUserPayment $payment): ?XeroPaymentPosting
    {
        if (!config('xero.enabled')) {
            return null;
        }

        try {
            $payment->loadMissing('invoice');
            $invoice = $payment->invoice;

            if (!$invoice) {
                return null;
            }

            $connection = XeroConnection::where('merchant_id', $invoice->merchant_id)->first();

            if (!$connection || !$connection->acceptsPostings() || (float) $invoice->total_fee <= 0) {
                return null;
            }

            return XeroPaymentPosting::firstOrCreate(
                ['app_user_payment_id' => $payment->id],
                [
                    'merchant_id' => $invoice->merchant_id,
                    'amount' => round((float) $invoice->total_fee, 2),
                    'payment_date' => now()->dubai()->toDateString(),
                    'status' => XeroPaymentPosting::PENDING,
                ]
            );
        } catch (\Throwable $e) {
            Log::error('Xero: could not queue payment', ['payment_id' => $payment->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Record one payment in Xero as received money. Throws XeroApiException on
     * any problem; the caller decides whether to retry.
     */
    public function post(XeroPaymentPosting $posting): void
    {
        $connection = XeroConnection::where('merchant_id', $posting->merchant_id)->first();

        if (!$connection || !$connection->isActive() || !$connection->isConfigured()) {
            throw new XeroApiException('Xero is not connected and set up.', XeroApiException::AUTH);
        }

        $payment = AppUserPayment::with(['invoice.invoiceDetails.product', 'invoice.consumer', 'invoice.merchant'])->findOrFail($posting->app_user_payment_id);
        $invoice = $payment->invoice;
        $amount = round((float) $posting->amount, 2);

        // A link that has an invoice in Xero is paid against that invoice.
        $xeroInvoice = $invoice ? XeroInvoice::where('invoice_id', $invoice->id)->where('status', XeroInvoice::CREATED)->whereNotNull('xero_invoice_id')->first() : null;
        if ($xeroInvoice) {
            $this->payInvoice($connection, $posting, $payment, $invoice, $xeroInvoice, $amount);

            return;
        }

        $payer = trim((string) ($payment->customer_name ?: $invoice?->consumer?->name));
        $email = $payment->customer_email ?: $invoice?->consumer?->email;

        $contactId = $posting->xero_contact_id ?: $this->contactId($connection, $payer, $email, $payment->id);
        if ($contactId !== $posting->xero_contact_id) {
            $posting->update(['xero_contact_id' => $contactId]);
        }

        $payload = ['BankTransactions' => [[
            'Type' => 'RECEIVE',
            'Contact' => ['ContactID' => $contactId],
            'BankAccount' => ['AccountID' => $connection->bank_account_id],
            'Date' => $posting->payment_date->toDateString(),
            // The same text the payer's bank is sent, so the bank statement line and
            // this entry carry matching wording. Falls back to our payment number.
            'Reference' => $invoice?->bankNarrative() ?: 'Edfundo Pay #' . $payment->id,
            'LineAmountTypes' => 'NoTax',
            'Status' => 'AUTHORISED',
            'LineItems' => $this->lineItems($connection, $invoice, $amount, $payer, $payment->id),
        ]]];

        // Same key on every automatic retry, so a request that did reach Xero
        // but whose answer was lost cannot become two entries. A manual retry
        // (after fixing the cause) gets a new key.
        $response = $this->request(
            $connection, 'PUT', '/BankTransactions', [], $payload,
            ['Idempotency-Key' => "edfundo-pay-{$payment->id}-{$posting->generation}"]
        );

        $transaction = $response['BankTransactions'][0] ?? [];

        $errors = collect($transaction['ValidationErrors'] ?? [])->pluck('Message')->filter()->implode(' ');
        if ($errors !== '' || empty($transaction['BankTransactionID'])) {
            throw new XeroApiException($errors !== '' ? mb_substr($errors, 0, 500) : 'Xero did not confirm the entry.', XeroApiException::PERMANENT);
        }

        $posting->update([
            'status' => XeroPaymentPosting::POSTED,
            'xero_transaction_id' => $transaction['BankTransactionID'],
            'posted_at' => now(),
            'last_error' => null,
            'next_attempt_at' => null,
        ]);

        $connection->update(['last_posted_at' => now(), 'last_error' => null]);
    }

    /**
     * One line per item paid for, each under that product's income account,
     * when the lines add up to what was paid; otherwise a single line.
     */
    /**
     * Record a confirmed payment against the merchant's Xero invoice, which
     * Xero then shows as paid. The payment carries the bank statement wording
     * so the deposit can be matched to it in one click.
     */
    private function payInvoice(XeroConnection $connection, XeroPaymentPosting $posting, AppUserPayment $payment, Invoice $invoice, XeroInvoice $xeroInvoice, float $amount): void
    {
        $response = $this->request(
            $connection, 'PUT', '/Payments', [], ['Payments' => [[
                'Invoice' => ['InvoiceID' => $xeroInvoice->xero_invoice_id],
                'Account' => ['AccountID' => $connection->bank_account_id],
                'Date' => $posting->payment_date->toDateString(),
                'Amount' => $amount,
                'Reference' => $invoice->bankNarrative(),
            ]]],
            ['Idempotency-Key' => "edfundo-pay-{$payment->id}-{$posting->generation}"]
        );

        $record = $response['Payments'][0] ?? [];

        $errors = collect($record['ValidationErrors'] ?? [])->pluck('Message')->filter()->implode(' ');
        if ($errors !== '' || empty($record['PaymentID'])) {
            throw new XeroApiException($errors !== '' ? mb_substr($errors, 0, 500) : 'Xero did not confirm the payment.', XeroApiException::PERMANENT);
        }

        // xero_transaction_id holds the Xero payment's id for these.
        $posting->update([
            'status' => XeroPaymentPosting::POSTED,
            'xero_transaction_id' => $record['PaymentID'],
            'xero_contact_id' => $xeroInvoice->xero_contact_id,
            'posted_at' => now(),
            'last_error' => null,
            'next_attempt_at' => null,
        ]);

        $connection->update(['last_posted_at' => now(), 'last_error' => null]);
    }

    // -- Invoices -------------------------------------------------------------

    /**
     * Create an approved invoice in the merchant's Xero for one payment link and
     * mark its queue row as created. Throws XeroApiException on any problem.
     *
     * Options: `reference` (the invoice's Reference in Xero) and `link_in_text`
     * (also print the pay link in the reference and first line; only the test
     * card does, because real invoices carry the Pay by Bank button instead).
     * The link is always in the invoice's URL field, which only the merchant sees.
     */
    public function createInvoice(XeroConnection $connection, Invoice $invoice, string $payer, ?string $email, array $options = []): XeroInvoice
    {
        $invoice->loadMissing('invoiceDetails.product');

        $linkInText = $options['link_in_text'] ?? true;
        $link = route('public.invoice.show', $invoice->uuid);
        $contactId = $this->contactId($connection, $payer, $email, $invoice->id);
        $amount = round((float) $invoice->total_fee, 2);
        $details = $invoice->invoiceDetails;

        $lines = $details->map(fn ($detail) => [
            'Description' => mb_substr(($detail->title ?: 'Payment') . ($payer !== '' ? ' - ' . $payer : ''), 0, 350),
            'Quantity' => 1,
            'UnitAmount' => round((float) $detail->fee, 2),
            'AccountCode' => $detail->product?->xero_account_code ?: $connection->default_account_code,
        ])->values()->all();

        if ($lines === []) {
            $lines = [[
                'Description' => 'Payment', 'Quantity' => 1, 'UnitAmount' => $amount, 'AccountCode' => $connection->default_account_code,
            ]];
        }

        if ($linkInText) {
            $lines[0]['Description'] .= "\nPay by bank: " . $link;
        }

        $reference = $linkInText ? 'Pay by bank: ' . $link : ($options['reference'] ?? null);

        $body = [
            'Type' => 'ACCREC',
            'Contact' => ['ContactID' => $contactId],
            'Date' => now()->dubai()->toDateString(),
            'DueDate' => ($invoice->due_date ?? now()->dubai()->addDays(14))->toDateString(),
            'CurrencyCode' => config('xero.currency'),
            'LineAmountTypes' => 'NoTax',
            'Status' => 'AUTHORISED',
            'Url' => $link,
            'LineItems' => $lines,
        ];

        if ($reference !== null && $reference !== '') {
            $body['Reference'] = mb_substr($reference, 0, 255);
        }

        $response = $this->request(
            $connection, 'PUT', '/Invoices', [], ['Invoices' => [$body]],
            ['Idempotency-Key' => "edfundo-pay-invoice-{$invoice->id}"]
        );

        $created = $response['Invoices'][0] ?? [];

        $errors = collect($created['ValidationErrors'] ?? [])->pluck('Message')->filter()->implode(' ');
        if ($errors !== '' || empty($created['InvoiceID'])) {
            throw new XeroApiException($errors !== '' ? mb_substr($errors, 0, 500) : 'Xero did not confirm the invoice.', XeroApiException::PERMANENT);
        }

        return XeroInvoice::updateOrCreate(['invoice_id' => $invoice->id], [
            'merchant_id' => $connection->merchant_id,
            'status' => XeroInvoice::CREATED,
            'tenant_id' => $connection->tenant_id,
            'xero_invoice_id' => $created['InvoiceID'],
            'xero_invoice_number' => $created['InvoiceNumber'] ?? null,
            'xero_contact_id' => $contactId,
            'amount' => $amount,
            'next_attempt_at' => null,
            'last_error' => null,
            'created_in_xero_at' => now(),
        ]);
    }

    /**
     * Why this merchant cannot create invoices in Xero yet, in words for them,
     * or null when they can.
     */
    public function invoicingBlocker(?XeroConnection $connection): ?string
    {
        if (!config('xero.enabled')) {
            return 'Xero is not switched on.';
        }

        if (!$connection || !$connection->isActive() || !$connection->tenant_id) {
            return 'Connect Xero first (Settings, Xero).';
        }

        if (!$connection->isConfigured()) {
            return 'Choose your bank account and income account on the Xero settings page first.';
        }

        if (!$connection->canInvoice()) {
            return 'Reconnect Xero once on the Xero settings page so it can allow invoices.';
        }

        if (!$connection->pay_button_confirmed_at) {
            return 'Add the Pay by Bank button in Xero and confirm it on the Xero settings page first, so your payers can pay from their invoices.';
        }

        return null;
    }

    /**
     * Queue a Xero invoice for each unpaid payer of the product that has none
     * yet, and put back in the queue any that failed or that Xero refused.
     * Returns how many are now waiting. xero:create-invoices does the creating.
     */
    public function queueInvoices(XeroConnection $connection, Product $product): int
    {
        $invoices = app(PayerService::class)->payersQuery($product)
            ->where('status', InvoiceStatus::Draft->value)
            ->with('xeroInvoice')
            ->get(['id', 'total_fee']);

        $queued = 0;

        foreach ($invoices as $invoice) {
            $row = $invoice->xeroInvoice;

            if ($row && !$row->canRetry() && $row->status !== XeroInvoice::SKIPPED) {
                continue; // already in Xero, or already waiting
            }

            XeroInvoice::updateOrCreate(['invoice_id' => $invoice->id], [
                'merchant_id' => $connection->merchant_id,
                'status' => XeroInvoice::PENDING,
                'tenant_id' => $connection->tenant_id,
                'amount' => round((float) $invoice->total_fee, 2),
                'attempts' => 0,
                'next_attempt_at' => null,
                'last_error' => null,
            ]);
            $queued++;
        }

        return $queued;
    }

    private function lineItems(XeroConnection $connection, ?Invoice $invoice, float $amount, string $payer, int $paymentId): array
    {
        // Our payment number goes on every line, so an entry can always be traced back.
        $tag = ' (Edfundo Pay #' . $paymentId . ')';
        $describe = fn (string $title) => mb_substr($title . ($payer !== '' ? ' - ' . $payer : ''), 0, 400 - mb_strlen($tag)) . $tag;
        $details = $invoice?->invoiceDetails ?? collect();

        if ($details->isNotEmpty() && abs(round((float) $details->sum('fee'), 2) - $amount) < 0.01) {
            return $details->map(fn ($detail) => [
                'Description' => $describe($detail->title ?: 'Payment'),
                'Quantity' => 1,
                'UnitAmount' => round((float) $detail->fee, 2),
                'AccountCode' => $detail->product?->xero_account_code ?: $connection->default_account_code,
            ])->values()->all();
        }

        return [[
            'Description' => $describe($details->first()?->title ?: 'Payment'),
            'Quantity' => 1,
            'UnitAmount' => $amount,
            'AccountCode' => $details->first()?->product?->xero_account_code ?: $connection->default_account_code,
        ]];
    }

    // -- Contacts -----------------------------------------------------------

    /** The Xero contact for this payer: remembered, found by email or name, or created. */
    private function contactId(XeroConnection $connection, string $name, ?string $email, int $paymentId): string
    {
        $email = $email ? mb_strtolower(trim($email)) : null;
        $name = $name !== '' ? mb_substr($name, 0, 255) : 'Edfundo Pay customer';
        $key = $email ?: 'name:' . mb_strtolower($name);

        $known = XeroContact::where('merchant_id', $connection->merchant_id)
            ->where('tenant_id', $connection->tenant_id)
            ->where('lookup_key', $key)
            ->first();

        if ($known) {
            return $known->xero_contact_id;
        }

        $id = null;

        if ($email) {
            $id = $this->findContact($connection, 'EmailAddress', $email)['ContactID'] ?? null;
        }

        if (!$id) {
            $found = $this->findContact($connection, 'Name', $name);

            if ($found) {
                $theirs = mb_strtolower((string) ($found['EmailAddress'] ?? ''));
                // Same name but a different email address is a different person.
                if (!$email || $theirs === '' || $theirs === $email) {
                    $id = $found['ContactID'];

                    // Xero emails an invoice to the contact's address, so give a
                    // contact that has none the one we know. Never change one it has.
                    if ($email && $theirs === '') {
                        $this->fillContactEmail($connection, $id, $email);
                    }
                }
            }
        }

        $id ??= $this->createContact($connection, $name, $email, $paymentId);

        XeroContact::updateOrCreate(
            ['merchant_id' => $connection->merchant_id, 'tenant_id' => $connection->tenant_id, 'lookup_key' => $key],
            ['xero_contact_id' => $id]
        );

        return $id;
    }

    /** First active contact whose field equals the value, or null. */
    /** Best effort: a contact without an email still works for payments, so a failure here is only logged. */
    private function fillContactEmail(XeroConnection $connection, string $contactId, string $email): void
    {
        try {
            $this->request($connection, 'POST', '/Contacts/' . $contactId, [], ['Contacts' => [['ContactID' => $contactId, 'EmailAddress' => $email]]]);
        } catch (XeroApiException $e) {
            if ($e->kind === XeroApiException::AUTH) {
                throw $e;
            }
            Log::warning('Xero: could not add the email to a contact', ['merchant_id' => $connection->merchant_id, 'error' => $e->getMessage()]);
        }
    }

    private function findContact(XeroConnection $connection, string $field, string $value): ?array
    {
        $value = str_replace(['"', '\\', "\r", "\n"], '', $value);

        $contacts = $this->request($connection, 'GET', '/Contacts', ['where' => "{$field}==\"{$value}\""])['Contacts'] ?? [];

        foreach ($contacts as $contact) {
            if (($contact['ContactStatus'] ?? 'ACTIVE') !== 'ARCHIVED') {
                return $contact;
            }
        }

        return null;
    }

    private function createContact(XeroConnection $connection, string $name, ?string $email, int $paymentId): string
    {
        $make = function (string $contactName) use ($connection, $email) {
            $body = ['Name' => $contactName];
            if ($email) {
                $body['EmailAddress'] = $email;
            }

            return $this->request($connection, 'PUT', '/Contacts', [], ['Contacts' => [$body]])['Contacts'][0] ?? [];
        };

        try {
            $contact = $make($name);
        } catch (XeroApiException $e) {
            // Contact names are unique in Xero; a different person with the same name needs a distinct one.
            if ($e->kind !== XeroApiException::PERMANENT || stripos($e->getMessage(), 'name') === false) {
                throw $e;
            }
            $contact = $make(mb_substr($name, 0, 230) . ' (' . ($email ?: 'Edfundo Pay ' . $paymentId) . ')');
        }

        if (empty($contact['ContactID'])) {
            throw new XeroApiException('Xero did not return the contact.', XeroApiException::PERMANENT);
        }

        return $contact['ContactID'];
    }
}
