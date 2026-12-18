<?php

namespace App\Console\Commands;

use App\Models\XeroConnection;
use App\Models\XeroPaymentPosting;
use App\Services\XeroApiException;
use App\Services\XeroService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class PostXeroPayments extends Command
{
    protected $signature = 'xero:post-payments {--limit= : Most payments to send in this run}';

    protected $description = 'Record confirmed payments in merchants\' Xero as received money';

    public function handle(XeroService $xero): int
    {
        if (!config('xero.enabled')) {
            return self::SUCCESS;
        }

        $limit = (int) ($this->option('limit') ?: config('xero.batch_size', 30));

        // Merchants whose connection is not active keep their payments waiting.
        $active = XeroConnection::where('status', XeroConnection::STATUS_ACTIVE)->pluck('merchant_id');

        $postings = XeroPaymentPosting::where('status', XeroPaymentPosting::PENDING)
            ->whereIn('merchant_id', $active)
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $sent = 0;
        $held = [];

        foreach ($postings as $posting) {
            if (in_array($posting->merchant_id, $held, true)) {
                continue;
            }

            try {
                $xero->post($posting);
                $sent++;
            } catch (XeroApiException $e) {
                if ($e->kind === XeroApiException::AUTH) {
                    // Connection lost: leave everything waiting and skip this merchant.
                    $held[] = $posting->merchant_id;
                    continue;
                }

                $this->recordFailure($posting, $e->getMessage(), $e->kind === XeroApiException::PERMANENT, $e->retryAfter);

                if ($e->status === 429) {
                    break; // Xero asked us to slow down: stop this run
                }
            } catch (\Throwable $e) {
                Log::error('Xero: unexpected error sending a payment', ['posting_id' => $posting->id, 'error' => $e->getMessage()]);
                $this->recordFailure($posting, 'Unexpected error: ' . mb_substr($e->getMessage(), 0, 200), false, null);
            }

            usleep(600_000); // stay well inside Xero's 60 calls a minute
        }

        $this->info("Sent {$sent} payment(s) to Xero.");

        return self::SUCCESS;
    }

    private function recordFailure(XeroPaymentPosting $posting, string $message, bool $permanent, ?int $retryAfter): void
    {
        $attempts = $posting->attempts + 1;

        if ($permanent) {
            $posting->update(['attempts' => $attempts, 'status' => XeroPaymentPosting::NEEDS_ATTENTION, 'last_error' => $message, 'next_attempt_at' => null]);

            return;
        }

        $delays = config('xero.retry_delays', [60, 300, 900, 3600, 10800]);

        if ($attempts > count($delays)) {
            $posting->update(['attempts' => $attempts, 'status' => XeroPaymentPosting::FAILED, 'last_error' => $message, 'next_attempt_at' => null]);

            return;
        }

        $posting->update([
            'attempts' => $attempts,
            'last_error' => $message,
            'next_attempt_at' => now()->addSeconds($retryAfter ?: $delays[$attempts - 1]),
        ]);
    }
}
