<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class XeroConnection extends Model
{
    public const STATUS_PENDING = 'pending';               // signed in, organisation not chosen yet
    public const STATUS_ACTIVE = 'active';
    public const STATUS_NEEDS_RECONNECT = 'needs_reconnect';
    public const STATUS_DISCONNECTED = 'disconnected';

    protected $fillable = [
        'merchant_id', 'pay_key', 'pay_button_confirmed_at', 'status', 'xero_connection_id', 'tenant_id', 'tenant_name', 'base_currency',
        'access_token', 'refresh_token', 'access_token_expires_at', 'scopes',
        'bank_account_id', 'bank_account_name', 'default_account_code', 'default_account_name',
        'last_error', 'last_posted_at', 'reconnect_notified_at', 'connected_at',
    ];

    // The tokens are the keys to the merchant's books: never in JSON or logs.
    protected $hidden = ['access_token', 'refresh_token'];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'access_token_expires_at' => 'datetime',
            'last_posted_at' => 'datetime',
            'reconnect_notified_at' => 'datetime',
            'pay_button_confirmed_at' => 'datetime',
            'connected_at' => 'datetime',
        ];
    }

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }

    public function postings()
    {
        return $this->hasMany(XeroPaymentPosting::class, 'merchant_id', 'merchant_id');
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /** An AED organisation with a bank account and income account chosen. */
    public function isConfigured(): bool
    {
        return $this->tenant_id
            && $this->bank_account_id
            && $this->default_account_code
            && $this->base_currency === config('xero.currency', 'AED');
    }

    /**
     * Payments confirmed from now on are queued for Xero when the setup is
     * finished. A connection that has lost its access still queues them (they
     * wait until it is reconnected); a disconnected one does not.
     */
    public function acceptsPostings(): bool
    {
        return in_array($this->status, [self::STATUS_ACTIVE, self::STATUS_NEEDS_RECONNECT], true)
            && $this->isConfigured();
    }

    /** The address to give Xero for the "Pay now" button, with Xero's placeholders left in. */
    public function payNowUrl(): string
    {
        if (!$this->pay_key) {
            $this->forceFill(['pay_key' => \Illuminate\Support\Str::random(32)])->save();
        }

        return route('public.xero-pay', $this->pay_key) . '?inv=[INVOICENUMBER]&amount=[AMOUNTDUE]';
    }

    public function invoices()
    {
        return $this->hasMany(XeroInvoice::class, 'merchant_id', 'merchant_id');
    }

    /**
     * Whether Xero allowed us to create invoices and record payments against
     * them. Connections made before invoices were added lack these two and need
     * the merchant to reconnect once.
     */
    public function canInvoice(): bool
    {
        $granted = preg_split('/\s+/', trim((string) $this->scopes)) ?: [];

        return in_array('accounting.invoices', $granted, true) && in_array('accounting.payments', $granted, true);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_ACTIVE => 'Connected',
            self::STATUS_NEEDS_RECONNECT => 'Needs reconnecting',
            self::STATUS_PENDING => 'Choose organisation',
            default => 'Not connected',
        };
    }
}
