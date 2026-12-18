<?php

namespace App\Console\Commands;

use App\Models\XeroConnection;
use App\Services\XeroApiException;
use App\Services\XeroService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Xero stops accepting a connection that has not been used for 60 days. A
 * merchant who is quiet between trips would come back to payments held until
 * they reconnect, so refresh any connection not used for a month. Each refresh
 * restarts Xero's 60-day clock.
 */
class KeepXeroConnectionsAlive extends Command
{
    protected $signature = 'xero:keep-alive {--days=30 : Refresh connections not used for this many days}';

    protected $description = 'Refresh idle Xero connections so they do not expire';

    public function handle(XeroService $xero): int
    {
        if (!config('xero.enabled')) {
            return self::SUCCESS;
        }

        // The access token lasts about 30 minutes from its last refresh, so its
        // expiry time tells us when the connection was last used.
        $cutoff = now()->subDays((int) $this->option('days'));

        $idle = XeroConnection::where('status', XeroConnection::STATUS_ACTIVE)
            ->whereNotNull('refresh_token')
            ->where(fn ($q) => $q->whereNull('access_token_expires_at')->orWhere('access_token_expires_at', '<', $cutoff))
            ->get();

        $refreshed = 0;
        $lost = 0;

        foreach ($idle as $connection) {
            try {
                $xero->accessToken($connection);
                $refreshed++;
            } catch (XeroApiException $e) {
                if ($e->kind === XeroApiException::AUTH) {
                    // Already marked "needs reconnecting" and the owner emailed.
                    $lost++;
                } else {
                    // Xero down or busy: the next daily run tries again.
                    Log::warning('Xero keep-alive: will retry tomorrow', ['merchant_id' => $connection->merchant_id, 'error' => $e->getMessage()]);
                }
            }
        }

        $this->info("Refreshed {$refreshed} idle Xero connection(s); {$lost} need reconnecting.");

        return self::SUCCESS;
    }
}
