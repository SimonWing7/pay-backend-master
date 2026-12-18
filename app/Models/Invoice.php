<?php

namespace App\Models;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Invoice extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'total_fee',
        'consumer_id',
        'merchant_id',
        'merchant_entity_id',
        'status',
        'uuid',
        'return_url',
        'cancel_url',
        'reference',
        'link_type',
        'link_email_status',
        'link_emailed_at',
        'link_email_error',
        'custom_fields',
        'max_payments',
        'due_date',
        'close_after_due',
        'fallback_payment_url',
    ];

    /**
     * Boot the model.
     */
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($invoice) {
            if (empty($invoice->uuid)) {
                $invoice->uuid = (string) Str::uuid();
            }
            if (!isset($invoice->status)) {
                $invoice->status = InvoiceStatus::Draft;
            }
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'total_fee' => 'double',
            'status' => InvoiceStatus::class,
            'custom_fields' => 'array',
            'max_payments' => 'integer',
            'due_date' => 'date',
            'close_after_due' => 'boolean',
            'link_emailed_at' => 'datetime',
        ];
    }

    /**
     * Add query parameters to a URL, keeping any it already has.
     *
     * @param array<string, string> $params
     */
    public static function appendQuery(string $url, array $params): string
    {
        $parsed   = parse_url($url);
        $existing = [];
        if (!empty($parsed['query'])) {
            parse_str($parsed['query'], $existing);
        }
        $merged = array_merge($existing, $params);

        $base = ($parsed['scheme'] ?? 'https') . '://' . ($parsed['host'] ?? '');
        if (!empty($parsed['port'])) {
            $base .= ':' . $parsed['port'];
        }
        if (!empty($parsed['path'])) {
            $base .= $parsed['path'];
        }

        return $base . '?' . http_build_query($merged);
    }

    /** Schemes that must never be put in a link on our page. */
    public static function isScriptUrl(string $url): bool
    {
        return (bool) preg_match('/^\s*(javascript|data|vbscript):/i', $url);
    }

    /**
     * Where the "choose another payment method" button sends the customer: the
     * merchant's own cancel_url, marked as cancelled so their handler can undo
     * the order and put the cart back. Null when the link has no cancel_url.
     */
    public function cancelReturnUrl(): ?string
    {
        if (empty($this->cancel_url) || self::isScriptUrl($this->cancel_url)) {
            return null;
        }

        return self::appendQuery($this->cancel_url, ['status' => 'cancelled', 'payment_link_id' => $this->uuid]);
    }

    /**
     * Get the consumer that owns the invoice.
     */
    public function consumer()
    {
        return $this->belongsTo(Consumer::class);
    }

    /**
     * Get the merchant that owns the invoice.
     */
    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }

    public function xeroInvoice()
    {
        return $this->hasOne(XeroInvoice::class);
    }

    /**
     * Payers who have (or are about to have) an invoice in the merchant's Xero are
     * chased from Xero, so Edfundo Pay does not also email them a link or reminders.
     */
    public function scopeNotInXero($query)
    {
        return $query->whereDoesntHave('xeroInvoice', fn ($q) => $q->whereIn('status', [XeroInvoice::CREATED, XeroInvoice::PENDING]));
    }

    public function isInXero(): bool
    {
        $row = $this->xeroInvoice;

        return $row !== null && in_array($row->status, [XeroInvoice::CREATED, XeroInvoice::PENDING], true);
    }

    public function merchantEntity()
    {
        return $this->belongsTo(MerchantEntity::class);
    }

    /**
     * Get the invoice details for the invoice.
     */
    public function invoiceDetails()
    {
        return $this->hasMany(InvoiceDetail::class);
    }

    /**
     * Get the app user payments for the invoice.
     */
    public function appUserPayments()
    {
        return $this->hasMany(AppUserPayment::class);
    }

    /**
     * The merchant's own card payment link for this payer: set on the
     * payment link itself, or on the product it belongs to (so editing the
     * product's link also updates every payer's link). The merchant-wide
     * gateway URL from Settings is the fallback and is handled by the page.
     */
    public function cardFallbackUrl(): ?string
    {
        $url = $this->fallback_payment_url
            ?: $this->invoiceDetails->map(fn ($d) => $d->product?->fallback_payment_url)->filter()->first();

        return $url && preg_match('#^https?://#i', $url) ? $url : null;
    }

    // -- Due date -------------------------------------------------------------

    /** Merchants are in the UAE: a due date runs to the end of that day in Dubai. */
    public function isPastDue(): bool
    {
        return $this->due_date !== null
            && now('Asia/Dubai')->toDateString() > $this->due_date->toDateString();
    }

    /**
     * The description sent to the payer's bank for this link's payments, which
     * is what appears on the bank statement (32 characters at most). The
     * merchant's Xero entry carries the same text as its reference, so the
     * deposit and the entry can be matched on it: keep the two in step by
     * always building it here.
     */
    public function bankNarrative(): string
    {
        return mb_strcut('Pay ' . ($this->reference ?: $this->id) . ' ' . ($this->merchant?->name ?? ''), 0, 32);
    }

    /** Past the due date on a link set to stop taking payments then. */
    public function isClosedForPayment(): bool
    {
        return (bool) $this->close_after_due && $this->isPastDue();
    }

    // -- Place limit (open links) ---------------------------------------------

    public function hasPlaceLimit(): bool
    {
        return ($this->link_type ?? 'personal') === 'open' && $this->max_payments !== null;
    }

    /** Payments that went through. */
    public function placesTaken(): int
    {
        return $this->appUserPayments()->where('status', PaymentStatus::Complete->value)->count();
    }

    /**
     * Places reserved by someone part-way through paying: a payment started
     * within the hold window, or one the bank accepted but never confirmed
     * (it may well have been paid, so it keeps its place until reconciled).
     */
    public function placesHeld(): int
    {
        return $this->appUserPayments()
            ->where('status', PaymentStatus::Initiated->value)
            ->where(function ($q) {
                $q->where('created_at', '>=', now()->subMinutes((int) config('invoices.place_hold_minutes', 90)))
                  ->orWhere('lean_metadata->latest_iso_status', 'PENDING_WITH_BANK');
            })
            ->count();
    }

    /** Places still on offer, or null when the link has no limit. */
    public function placesLeft(): ?int
    {
        if (!$this->hasPlaceLimit()) {
            return null;
        }

        return max(0, $this->max_payments - $this->placesTaken() - $this->placesHeld());
    }

    public function isSoldOut(): bool
    {
        return $this->hasPlaceLimit() && $this->placesLeft() === 0;
    }

    /**
     * Get the groups for the invoice.
     */
    public function groups()
    {
        return $this->belongsToMany(Group::class, 'invoice_group');
    }
}

