<?php

namespace App\Services;

use App\Models\Invoice;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Models\AppUserPayment;
use Illuminate\Database\Eloquent\Collection;

class PaymentService extends Service
{
    public function __construct(protected WebhookService $webhookService) {}

    private function buildPaymentQuery(?int $merchantId, array $filters, string $sortBy, string $sortDir)
    {
        $query = AppUserPayment::with(['appUser', 'invoice.merchant', 'invoice.consumer', 'invoice.invoiceDetails']);

        if ($merchantId) {
            $query->whereHas('invoice', function ($q) use ($merchantId) {
                $q->where('merchant_id', $merchantId);
            });
        }

        if (!empty($filters['entity_id'])) {
            $query->whereHas('invoice', function ($q) use ($filters) {
                $q->where('merchant_entity_id', $filters['entity_id']);
            });
        }

        if (!empty($filters['product_id'])) {
            $query->whereHas('invoice.invoiceDetails', function ($q) use ($filters) {
                $q->where('product_id', $filters['product_id']);
            });
        }

        // Apply filters
        if (($filters['status'] ?? null) === 'review') {
            $query->needsReview();
        } elseif (isset($filters['status']) && $filters['status'] !== '' && $filters['status'] !== null) {
            $query->where('status', $filters['status']);
        }

        if (!empty($filters['date_from'])) {
            $query->whereDate('created_at', '>=', $filters['date_from']);
        }

        if (!empty($filters['date_to'])) {
            $query->whereDate('created_at', '<=', $filters['date_to']);
        }

        // A particular payment link: its number (#12), its name/title or product
        // name, or the reference it was created with.
        if (!empty($filters['link'])) {
            $link = trim(ltrim(trim((string) $filters['link']), '#'));
            if ($link !== '') {
                $like = '%' . addcslashes($link, '%_\\') . '%';
                $query->whereHas('invoice', function ($q) use ($link, $like) {
                    $q->where(function ($q) use ($link, $like) {
                        if (ctype_digit($link)) {
                            // A number means "link number" (or an all-digit
                            // reference, such as an order number): exact
                            // matches only, so "2" doesn't match "Term 2".
                            $q->where('id', (int) $link)->orWhere('reference', $link);
                            return;
                        }
                        $q->where('reference', 'like', $like)
                          ->orWhereHas('invoiceDetails', function ($d) use ($like) {
                              $d->where('title', 'like', $like)
                                ->orWhereHas('product', fn ($p) => $p->where('name', 'like', $like));
                          });
                    });
                });
            }
        }

        if (!empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('token', 'like', "%{$search}%")
                  // customer_name/email/mobile are what's actually captured
                  // on real web/hosted-checkout payments — appUser is only
                  // ever set for the mobile app's own logged-in users, null
                  // for virtually everything a merchant would ask about.
                  ->orWhere('customer_name', 'like', "%{$search}%")
                  ->orWhere('customer_email', 'like', "%{$search}%")
                  ->orWhere('customer_mobile', 'like', "%{$search}%")
                  ->orWhereHas('appUser', function ($q) use ($search) {
                      $q->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('device_id', 'like', "%{$search}%");
                  })
                  ->orWhereHas('invoice', function ($q) use ($search) {
                      $q->where('uuid', 'like', "%{$search}%");
                  });
            });
        }

        // Apply sorting
        $allowedSorts = ['created_at', 'updated_at', 'status'];
        $sortBy = in_array($sortBy, $allowedSorts) ? $sortBy : 'created_at';
        $sortDir = in_array(strtolower($sortDir), ['asc', 'desc']) ? strtolower($sortDir) : 'desc';
        $query->orderBy($sortBy, $sortDir);

        return $query;
    }

    public function getAll(?int $merchantId = null, array $filters = [], string $sortBy = 'created_at', string $sortDir = 'desc', int $perPage = 15)
    {
        return $this->buildPaymentQuery($merchantId, $filters, $sortBy, $sortDir)
            ->paginate($perPage)
            ->withQueryString();
    }

    public function getAllForExport(?int $merchantId = null, array $filters = [], string $sortBy = 'created_at', string $sortDir = 'desc'): Collection
    {
        return $this->buildPaymentQuery($merchantId, $filters, $sortBy, $sortDir)->get();
    }

    public function getById(int $id, ?int $merchantId = null): ?AppUserPayment
    {
        $query = AppUserPayment::where('id', $id);

        if ($merchantId) {
            $query->whereHas('invoice', function ($q) use ($merchantId) {
                $q->where('merchant_id', $merchantId);
            });
        }

        return $query->with(['appUser', 'invoice.merchant', 'invoice.consumer'])->first();
    }

    public function getPaymentStats(int $days = 30): array
    {
        $startDate = now()->subDays($days);

        $payments = AppUserPayment::selectRaw('DATE(created_at) as date, COUNT(*) as count')
            ->where('created_at', '>=', $startDate)
            ->groupBy('date')
            ->orderBy('date', 'asc')
            ->get();

        // Create a complete date range
        $dateRange = [];
        $stats = [];

        for ($i = $days; $i >= 0; $i--) {
            $date = now()->subDays($i)->format('Y-m-d');
            $dateLabel = now()->subDays($i)->format('M d');
            $dateRange[] = $dateLabel;
            $stats[$date] = 0;
        }

        // Fill in actual data
        foreach ($payments as $payment) {
            $date = $payment->date;
            if (isset($stats[$date])) {
                $stats[$date] = $payment->count;
            }
        }

        return [
            'labels' => $dateRange,
            'data' => array_values($stats),
            'total' => AppUserPayment::count(),
        ];
    }

    /**
     * Payment counts grouped by status, for the dashboard's status pie chart.
     */
    public function getStatusBreakdown(int $days = 30): array
    {
        $counts = AppUserPayment::selectRaw('status, COUNT(*) as count')
            ->where('created_at', '>=', now()->subDays($days))
            ->groupBy('status')
            ->pluck('count', 'status');

        return [
            'labels' => ['Complete', 'Initiated', 'Failed', 'Abandoned'],
            'data'   => [
                (int) ($counts[\App\Enums\PaymentStatus::Complete->value] ?? 0),
                (int) ($counts[\App\Enums\PaymentStatus::Initiated->value] ?? 0),
                (int) ($counts[\App\Enums\PaymentStatus::Failed->value] ?? 0),
                (int) ($counts[\App\Enums\PaymentStatus::Abandoned->value] ?? 0),
            ],
        ];
    }

    /**
     * Payment counts grouped by merchant, top N by volume with the rest
     * collapsed into "Other" — for the dashboard's merchant pie chart.
     */
    public function getMerchantBreakdown(int $limit = 10): array
    {
        $rows = AppUserPayment::selectRaw('merchants.name as merchant_name, COUNT(*) as count')
            ->join('invoices', 'app_user_payments.invoice_id', '=', 'invoices.id')
            ->join('merchants', 'invoices.merchant_id', '=', 'merchants.id')
            ->whereNull('app_user_payments.deleted_at')
            ->whereNull('invoices.deleted_at')
            ->groupBy('merchants.id', 'merchants.name')
            ->orderByDesc('count')
            ->get();

        $top = $rows->take($limit);
        $otherCount = $rows->skip($limit)->sum('count');

        $labels = $top->pluck('merchant_name')->values()->all();
        $data = $top->pluck('count')->values()->all();

        if ($otherCount > 0) {
            $labels[] = 'Other';
            $data[] = $otherCount;
        }

        return ['labels' => $labels, 'data' => $data];
    }

    public function getTotalAmountAllTime(): float
    {
        $total = AppUserPayment::where('app_user_payments.status', \App\Enums\PaymentStatus::Complete->value)
            ->join('invoices', 'app_user_payments.invoice_id', '=', 'invoices.id')
            ->whereNull('app_user_payments.deleted_at')
            ->whereNull('invoices.deleted_at')
            ->sum('invoices.total_fee');

        return (float) ($total ?? 0);
    }

    public function getTotalAmountCurrentMonth(): float
    {
        $startOfMonth = now()->startOfMonth();
        $endOfMonth = now()->endOfMonth();

        $total = AppUserPayment::where('app_user_payments.status', \App\Enums\PaymentStatus::Complete->value)
            ->whereBetween('app_user_payments.created_at', [$startOfMonth, $endOfMonth])
            ->join('invoices', 'app_user_payments.invoice_id', '=', 'invoices.id')
            ->whereNull('app_user_payments.deleted_at')
            ->whereNull('invoices.deleted_at')
            ->sum('invoices.total_fee');

        return (float) ($total ?? 0);
    }

    /**
     * Payment counts grouped by entity, for a merchant with multiple legal
     * entities (see App\Models\MerchantEntity) — e.g. separate Dubai/Abu
     * Dhabi trade licenses under one login. Payments not tagged to any
     * entity (the common case — most merchants have none, and even ones
     * that do will have older invoices predating the entity's creation)
     * are grouped under "Unassigned" rather than dropped, so the totals
     * still add up to the merchant's full payment count.
     */
    public function getEntityBreakdownForMerchant(int $merchantId): array
    {
        $rows = AppUserPayment::selectRaw('invoices.merchant_entity_id, COUNT(*) as count')
            ->join('invoices', 'app_user_payments.invoice_id', '=', 'invoices.id')
            ->where('invoices.merchant_id', $merchantId)
            ->whereNull('app_user_payments.deleted_at')
            ->whereNull('invoices.deleted_at')
            ->groupBy('invoices.merchant_entity_id')
            ->get();

        $entityNames = \App\Models\MerchantEntity::where('merchant_id', $merchantId)->pluck('name', 'id');

        $labels = [];
        $data = [];
        $unassigned = 0;

        foreach ($rows as $row) {
            if ($row->merchant_entity_id && isset($entityNames[$row->merchant_entity_id])) {
                $labels[] = $entityNames[$row->merchant_entity_id];
                $data[] = $row->count;
            } else {
                $unassigned += $row->count;
            }
        }

        if ($unassigned > 0) {
            $labels[] = 'Unassigned';
            $data[] = $unassigned;
        }

        return ['labels' => $labels, 'data' => $data];
    }

    /**
     * Mirrors getPaymentStats() exactly (all statuses, not just Complete)
     * but scoped to one merchant — for the admin merchant detail page's
     * "same as the main dashboard" summary. Deliberately separate from
     * getPaymentStatsForMerchant() below, which is Complete-only and
     * already powers the merchant's own dashboard — changing its
     * semantics would affect that page too.
     */
    public function getAllStatusPaymentStatsForMerchant(int $merchantId, int $days = 30): array
    {
        $startDate = now()->subDays($days);

        $payments = AppUserPayment::selectRaw('DATE(app_user_payments.created_at) as date, COUNT(*) as count')
            ->join('invoices', 'app_user_payments.invoice_id', '=', 'invoices.id')
            ->where('invoices.merchant_id', $merchantId)
            ->where('app_user_payments.created_at', '>=', $startDate)
            ->whereNull('app_user_payments.deleted_at')
            ->whereNull('invoices.deleted_at')
            ->groupBy('date')
            ->orderBy('date', 'asc')
            ->get();

        $dateRange = [];
        $stats = [];

        for ($i = $days; $i >= 0; $i--) {
            $date = now()->subDays($i)->format('Y-m-d');
            $dateLabel = now()->subDays($i)->format('M d');
            $dateRange[] = $dateLabel;
            $stats[$date] = 0;
        }

        foreach ($payments as $payment) {
            $date = $payment->date;
            if (isset($stats[$date])) {
                $stats[$date] = $payment->count;
            }
        }

        return [
            'labels' => $dateRange,
            'data' => array_values($stats),
            'total' => AppUserPayment::whereHas('invoice', function ($q) use ($merchantId) {
                $q->where('merchant_id', $merchantId);
            })->whereNull('deleted_at')->count(),
        ];
    }

    /**
     * Payment counts grouped by status for one merchant — same shape as
     * getStatusBreakdown(), scoped down for the admin merchant detail page.
     */
    public function getStatusBreakdownForMerchant(int $merchantId, int $days = 30): array
    {
        $counts = AppUserPayment::selectRaw('app_user_payments.status, COUNT(*) as count')
            ->join('invoices', 'app_user_payments.invoice_id', '=', 'invoices.id')
            ->where('invoices.merchant_id', $merchantId)
            ->where('app_user_payments.created_at', '>=', now()->subDays($days))
            ->whereNull('app_user_payments.deleted_at')
            ->whereNull('invoices.deleted_at')
            ->groupBy('app_user_payments.status')
            ->pluck('count', 'status');

        return [
            'labels' => ['Complete', 'Initiated', 'Failed', 'Abandoned'],
            'data'   => [
                (int) ($counts[\App\Enums\PaymentStatus::Complete->value] ?? 0),
                (int) ($counts[\App\Enums\PaymentStatus::Initiated->value] ?? 0),
                (int) ($counts[\App\Enums\PaymentStatus::Failed->value] ?? 0),
                (int) ($counts[\App\Enums\PaymentStatus::Abandoned->value] ?? 0),
            ],
        ];
    }

    public function getPaymentStatsForMerchant(int $merchantId, int $days = 30): array
    {
        $startDate = now()->subDays($days);

        $payments = AppUserPayment::selectRaw('DATE(app_user_payments.created_at) as date, COUNT(*) as count')
            ->where('app_user_payments.created_at', '>=', $startDate)
            ->where('app_user_payments.status', \App\Enums\PaymentStatus::Complete->value)
            ->join('invoices', 'app_user_payments.invoice_id', '=', 'invoices.id')
            ->where('invoices.merchant_id', $merchantId)
            ->whereNull('app_user_payments.deleted_at')
            ->whereNull('invoices.deleted_at')
            ->groupBy('date')
            ->orderBy('date', 'asc')
            ->get();

        // Create a complete date range
        $dateRange = [];
        $stats = [];

        for ($i = $days; $i >= 0; $i--) {
            $date = now()->subDays($i)->format('Y-m-d');
            $dateLabel = now()->subDays($i)->format('M d');
            $dateRange[] = $dateLabel;
            $stats[$date] = 0;
        }

        // Fill in actual data
        foreach ($payments as $payment) {
            $date = $payment->date;
            if (isset($stats[$date])) {
                $stats[$date] = $payment->count;
            }
        }

        return [
            'labels' => $dateRange,
            'data' => array_values($stats),
            'total' => AppUserPayment::where('status', \App\Enums\PaymentStatus::Complete->value)
                ->whereHas('invoice', function ($q) use ($merchantId) {
                    $q->where('merchant_id', $merchantId);
                })
                ->whereNull('deleted_at')
                ->count(),
        ];
    }

    public function getIncomeStatsForMerchant(int $merchantId, int $days = 30): array
    {
        $startDate = now()->subDays($days);

        $income = AppUserPayment::selectRaw('DATE(app_user_payments.created_at) as date, SUM(invoices.total_fee) as total')
            ->where('app_user_payments.created_at', '>=', $startDate)
            ->where('app_user_payments.status', \App\Enums\PaymentStatus::Complete->value)
            ->join('invoices', 'app_user_payments.invoice_id', '=', 'invoices.id')
            ->where('invoices.merchant_id', $merchantId)
            ->whereNull('app_user_payments.deleted_at')
            ->whereNull('invoices.deleted_at')
            ->groupBy('date')
            ->orderBy('date', 'asc')
            ->get();

        // Create a complete date range
        $dateRange = [];
        $stats = [];

        for ($i = $days; $i >= 0; $i--) {
            $date = now()->subDays($i)->format('Y-m-d');
            $dateLabel = now()->subDays($i)->format('M d');
            $dateRange[] = $dateLabel;
            $stats[$date] = 0;
        }

        // Fill in actual data
        foreach ($income as $item) {
            $date = $item->date;
            if (isset($stats[$date])) {
                $stats[$date] = (float) ($item->total ?? 0);
            }
        }

        return [
            'labels' => $dateRange,
            'data' => array_values($stats),
        ];
    }

    public function getTotalIncomeForMerchant(int $merchantId): float
    {
        $total = AppUserPayment::where('app_user_payments.status', \App\Enums\PaymentStatus::Complete->value)
            ->join('invoices', 'app_user_payments.invoice_id', '=', 'invoices.id')
            ->where('invoices.merchant_id', $merchantId)
            ->whereNull('app_user_payments.deleted_at')
            ->whereNull('invoices.deleted_at')
            ->sum('invoices.total_fee');

        return (float) ($total ?? 0);
    }

    public function getTotalIncomeCurrentMonthForMerchant(int $merchantId): float
    {
        $startOfMonth = now()->startOfMonth();
        $endOfMonth = now()->endOfMonth();

        $total = AppUserPayment::where('app_user_payments.status', \App\Enums\PaymentStatus::Complete->value)
            ->whereBetween('app_user_payments.created_at', [$startOfMonth, $endOfMonth])
            ->join('invoices', 'app_user_payments.invoice_id', '=', 'invoices.id')
            ->where('invoices.merchant_id', $merchantId)
            ->whereNull('app_user_payments.deleted_at')
            ->whereNull('invoices.deleted_at')
            ->sum('invoices.total_fee');

        return (float) ($total ?? 0);
    }

    /**
     * Everything that happens when a Lean payment is confirmed as paid —
     * shared by the Lean webhook handler and the manual payments:confirm
     * command (for a payment Lean shows as Processed but whose final
     * webhook never reached us), so both do exactly the same thing.
     *
     * @param array $leanMetadata The lean_metadata to persist with the status change
     */
    public function confirmLeanPayment(AppUserPayment $payment, array $leanMetadata, bool $sendReceipt = true): void
    {
        $payment->update([
            'status'        => PaymentStatus::Complete,
            'lean_metadata' => $leanMetadata,
        ]);

        $payment->loadMissing('invoice.merchant');

        if ($payment->invoice && $payment->invoice->status !== InvoiceStatus::Paid && ($payment->invoice->link_type ?? 'personal') !== 'open') {
            $payment->invoice->update([
                'status' => InvoiceStatus::Paid,
            ]);
            \Illuminate\Support\Facades\Log::info('Lean: invoice marked as paid', [
                'invoice_id'        => $payment->invoice->id,
                'payment_intent_id' => $payment->lean_payment_intent_id,
            ]);
        }

        // Notify the merchant's own webhook receiver — safety net for
        // merchants (e.g. the Magento module) in case the customer's
        // browser never made it back to their return URL.
        $merchant = $payment->invoice?->merchant;
        if ($merchant && $payment->invoice) {
            $payment->loadMissing('invoice.consumer', 'invoice.invoiceDetails');
            $this->webhookService->dispatch($merchant, 'payment.paid', $this->buildWebhookPayload($payment));
        }

        if ($sendReceipt && !empty($payment->customer_email)) {
            try {
                // BCC rather than CC — keeps the merchant's internal address
                // out of what the customer sees and avoids an accidental
                // reply-all landing on it.
                $mail = \Illuminate\Support\Facades\Mail::to($payment->customer_email);
                if (!empty($merchant?->receipt_cc_email)) {
                    $mail->bcc($merchant->receipt_cc_email);
                }
                $mail->send(new \App\Mail\PaymentReceipt($payment));
                \Illuminate\Support\Facades\Log::info('PaymentReceipt email sent', [
                    'payment_id' => $payment->id,
                    'email'      => $payment->customer_email,
                    'bcc'        => $merchant?->receipt_cc_email,
                ]);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error('PaymentReceipt email failed', [
                    'payment_id' => $payment->id,
                    'error'      => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Manual reconciliation of a payment Lean left at PENDING_WITH_BANK —
     * someone has checked the merchant's bank account and found the money.
     * Shared by the admin and merchant buttons so both do exactly the same.
     *
     * @param array{type: string, id: int, name: string} $actor Who made the call (admin or merchant)
     */
    public function reconcileConfirm(AppUserPayment $payment, array $actor): void
    {
        $meta = array_merge($payment->lean_metadata ?? [], [
            'manual_confirmation' => [
                'at'         => now()->toIso8601String(),
                'by_type'    => $actor['type'],
                'by_id'      => $actor['id'],
                'by_name'    => $actor['name'],
                'reason'     => 'Reconciled manually against the merchant bank account (PENDING_WITH_BANK)',
            ],
        ]);

        $this->confirmLeanPayment($payment, $meta);

        \Illuminate\Support\Facades\Log::warning('PENDING_WITH_BANK payment manually confirmed as paid', [
            'payment_id' => $payment->id,
            'by'         => $actor,
        ]);
    }

    /**
     * No matching credit was found — close the payment out as failed.
     *
     * @param array{type: string, id: int, name: string} $actor
     */
    public function reconcileReject(AppUserPayment $payment, array $actor): void
    {
        $meta = array_merge($payment->lean_metadata ?? [], [
            'manual_rejection' => [
                'at'      => now()->toIso8601String(),
                'by_type' => $actor['type'],
                'by_id'   => $actor['id'],
                'by_name' => $actor['name'],
                'reason'  => 'No matching credit found in the merchant bank account (PENDING_WITH_BANK)',
            ],
        ]);

        $payment->update(['status' => PaymentStatus::Failed, 'lean_metadata' => $meta]);

        $payment->loadMissing('invoice');
        // Batch invoices stay payable after a failed attempt (see LeanWebhookController).
        if ($payment->invoice && $payment->invoice->status === InvoiceStatus::Draft && !in_array($payment->invoice->link_type ?? 'personal', ['open', 'batch'], true)) {
            $payment->invoice->update(['status' => InvoiceStatus::Failed]);
        }

        \Illuminate\Support\Facades\Log::warning('PENDING_WITH_BANK payment manually marked as failed', [
            'payment_id' => $payment->id,
            'by'         => $actor,
        ]);
    }

    /**
     * Handle payment flow success event from SDK
     * Records the success event but keeps status as Initiated until webhook confirms
     */
    public function handleFlowSuccess(string $token, array $payload): ?AppUserPayment
    {
        // Find payment by token (could be internal token or nymcard_token)
        $payment = AppUserPayment::where('token', $token)
            ->orWhere('nymcard_token', $token)
            ->first();

        if (!$payment) {
            return null;
        }

        // Record success event but don't change status - webhook will verify
        $payment->update([
            'flow_success_data' => $payload,
            'flow_success_at' => now(),
            'status' => PaymentStatus::Complete
        ]);

        $payment = $payment->fresh(['invoice.merchant', 'invoice.consumer', 'invoice.invoiceDetails']);

        // Fire webhook to merchant if configured
        $merchant = $payment->invoice?->merchant;
        if ($merchant) {
            $this->webhookService->dispatch($merchant, 'payment.completed', $this->buildWebhookPayload($payment));
        }

        return $payment;
    }

    /**
     * Handle payment flow failure event from SDK
     */
    public function handleFlowFailure(string $token, array $payload): ?AppUserPayment
    {
        // Find payment by token (could be internal token or nymcard_token)
        $payment = AppUserPayment::where('token', $token)
            ->orWhere('nymcard_token', $token)
            ->first();

        if (!$payment) {
            return null;
        }

        // Mark as failed and record failure event
        $payment->update([
            'status' => \App\Enums\PaymentStatus::Failed,
            'flow_failure_data' => $payload,
            'flow_failure_at' => now(),
        ]);

        // Update invoice status to Failed
        if ($payment->invoice) {
            $payment->invoice->update([
                'status' => InvoiceStatus::Failed,
            ]);
        }

        $payment = $payment->fresh(['invoice.merchant', 'invoice.consumer', 'invoice.invoiceDetails']);

        // Fire webhook to merchant if configured
        $merchant = $payment->invoice?->merchant;
        if ($merchant) {
            $this->webhookService->dispatch($merchant, 'payment.failed', $this->buildWebhookPayload($payment));
        }

        return $payment;
    }

    /**
     * Send the merchant a fresh `payment.paid` for a payment that is already
     * Complete — used to replay a notification they missed (blocked by a
     * firewall, endpoint down, etc.). Returns null when nothing was sent.
     */
    public function resendPaidWebhook(AppUserPayment $payment): ?\App\Models\WebhookDelivery
    {
        $payment->loadMissing('invoice.merchant', 'invoice.consumer', 'invoice.invoiceDetails');

        $merchant = $payment->invoice?->merchant;
        if ($payment->status !== PaymentStatus::Complete || !$merchant) {
            return null;
        }

        return $this->webhookService->dispatch($merchant, 'payment.paid', $this->buildWebhookPayload($payment));
    }

    /**
     * Build the data payload sent to merchant webhooks.
     */
    public function buildWebhookPayload(AppUserPayment $payment, ?string $failureReason = null): array
    {
        return $this->webhookData(
            $payment->invoice,
            $payment,
            $payment->status === PaymentStatus::Complete ? 'paid' : 'failed',
            $failureReason
        );
    }

    /**
     * One payload shape for every merchant webhook. `id` and `reference` come
     * first and keep their original meaning: existing integrations (e.g. the
     * Magento module) read exactly these.
     */
    private function webhookData(?Invoice $invoice, ?AppUserPayment $payment, string $status, ?string $failureReason = null): array
    {
        $consumer = $invoice?->consumer;

        $payload = [
            'id'              => $invoice?->uuid,
            'reference'       => $invoice?->reference,
            'payment_link_id' => $invoice?->uuid,
            'payment_id'      => $payment?->id,
            'amount'          => (float) ($invoice?->total_fee ?? 0),
            'currency'        => 'AED',
            'status'          => $status,
            'description'     => $invoice?->invoiceDetails?->first()?->title,
            'customer'        => $consumer ? [
                'name'   => $consumer->name,
                'email'  => $consumer->email,
                'mobile' => $consumer->mobile_number,
            ] : null,
            'paid_at' => $status === 'paid' ? $payment?->updated_at?->toIso8601String() : null,
        ];

        if ($failureReason !== null) {
            $payload['failure_reason'] = $failureReason;
        }

        return $payload;
    }

    /**
     * Tell the merchant's webhook receiver that a payment attempt failed or
     * was cancelled by the customer. The caller decides when this is a real
     * transition (so a repeated bank notification doesn't send it twice).
     *
     * @param string $reason failed | rejected | cancelled | abandoned
     */
    public function notifyPaymentFailed(AppUserPayment $payment, string $reason): void
    {
        $payment->loadMissing('invoice.merchant', 'invoice.consumer', 'invoice.invoiceDetails');

        $merchant = $payment->invoice?->merchant;
        if ($merchant) {
            $this->webhookService->dispatch($merchant, 'payment.failed', $this->buildWebhookPayload($payment, $reason));
        }
    }

    /**
     * A payment link nobody ever started paying expired after its validity
     * window. There is no payment attempt, so `payment_id` is null.
     */
    public function notifyLinkExpired(Invoice $invoice): void
    {
        $invoice->loadMissing('merchant', 'consumer', 'invoiceDetails');

        if ($invoice->merchant) {
            $this->webhookService->dispatch(
                $invoice->merchant,
                'payment.failed',
                $this->webhookData($invoice, null, 'failed', 'expired')
            );
        }
    }

    /**
     * Handle payment flow done event from SDK
     * Just records the event without changing status
     */
    public function handleFlowDone(string $token, array $payload): ?AppUserPayment
    {
        // Find payment by token (could be internal token or nymcard_token)
        $payment = AppUserPayment::where('token', $token)
            ->orWhere('nymcard_token', $token)
            ->first();

        if (!$payment) {
            return null;
        }

        // Just record the done event
        $payment->update([
            'flow_done_data' => $payload,
            'flow_done_at' => now(),
        ]);

        return $payment->fresh();
    }
}

