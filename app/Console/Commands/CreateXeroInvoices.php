<?php

namespace App\Console\Commands;

use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\XeroConnection;
use App\Models\XeroInvoice;
use App\Services\XeroApiException;
use App\Services\XeroService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Creates the queued invoices in merchants' Xero, a few per merchant a minute so
 * a trip with a thousand payers stays inside Xero's call limit.
 */
class CreateXeroInvoices extends Command
{
    protected $signature = 'xero:create-invoices {--limit= : Most invoices to create per merchant in this run}';

    protected $description = 'Create queued payment-link invoices in merchants\' Xero';

    public function handle(XeroService $xero): int
    {
        if (!config('xero.enabled')) {
            return self::SUCCESS;
        }

        $limit = (int) ($this->option('limit') ?: config('xero.invoice_batch_size', 12));
        $created = 0;

        $connections = XeroConnection::where('status', XeroConnection::STATUS_ACTIVE)
            ->whereIn('merchant_id', XeroInvoice::where('status', XeroInvoice::PENDING)->select('merchant_id'))
            ->get();

        foreach ($connections as $connection) {
            if (!$connection->isConfigured() || !$connection->canInvoice()) {
                continue;
            }

            $rows = XeroInvoice::where('merchant_id', $connection->merchant_id)
                ->where('status', XeroInvoice::PENDING)
                ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
                ->orderBy('id')
                ->limit($limit)
                ->get();

            foreach ($rows as $row) {
                $invoice = Invoice::with(['consumer', 'merchant', 'invoiceDetails.product'])->find($row->invoice_id);

                // Paid or removed while it waited: nothing to invoice any more.
                if (!$invoice || $invoice->status !== InvoiceStatus::Draft) {
                    $row->update(['status' => XeroInvoice::SKIPPED, 'last_error' => 'Paid or removed before it was sent to Xero.', 'next_attempt_at' => null]);
                    continue;
                }

                try {
                    $xero->createInvoice(
                        $connection,
                        $invoice,
                        trim((string) $invoice->consumer?->name),
                        $invoice->consumer?->email,
                        ['link_in_text' => false, 'reference' => $invoice->reference ?: $invoice->invoiceDetails->first()?->product?->name]
                    );
                    $created++;
                } catch (XeroApiException $e) {
                    if ($e->kind === XeroApiException::AUTH) {
                        break; // connection lost: leave the rest waiting
                    }

                    $this->recordFailure($row, $e->getMessage(), $e->kind === XeroApiException::PERMANENT, $e->retryAfter);

                    if ($e->status === 429) {
                        break 2; // Xero asked us to slow down: stop this run
                    }
                } catch (\Throwable $e) {
                    Log::error('Xero: unexpected error creating an invoice', ['xero_invoice_row' => $row->id, 'error' => $e->getMessage()]);
                    $this->recordFailure($row, 'Unexpected error: ' . mb_substr($e->getMessage(), 0, 200), false, null);
                }

                usleep(400_000);
            }
        }

        $this->info("Created {$created} invoice(s) in Xero.");

        return self::SUCCESS;
    }

    private function recordFailure(XeroInvoice $row, string $message, bool $permanent, ?int $retryAfter): void
    {
        $attempts = $row->attempts + 1;

        if ($permanent) {
            $row->update(['attempts' => $attempts, 'status' => XeroInvoice::NEEDS_ATTENTION, 'last_error' => mb_substr($message, 0, 500), 'next_attempt_at' => null]);

            return;
        }

        $delays = config('xero.retry_delays', [60, 300, 900, 3600, 10800]);

        if ($attempts > count($delays)) {
            $row->update(['attempts' => $attempts, 'status' => XeroInvoice::FAILED, 'last_error' => mb_substr($message, 0, 500), 'next_attempt_at' => null]);

            return;
        }

        $row->update([
            'attempts' => $attempts,
            'last_error' => mb_substr($message, 0, 500),
            'next_attempt_at' => now()->addSeconds($retryAfter ?: $delays[$attempts - 1]),
        ]);
    }
}
