<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An Edfundo Pay payment link and its invoice in the merchant's Xero. The row
 * is made when the invoice is queued; the background command creates the invoice
 * in Xero. When the link is paid, the payment is recorded against that invoice.
 */
class XeroInvoice extends Model
{
    public const PENDING = 'pending';                   // queued, not in Xero yet
    public const CREATED = 'created';                   // invoice exists in Xero
    public const FAILED = 'failed';                     // Xero kept being unavailable; retries used up
    public const NEEDS_ATTENTION = 'needs_attention';   // Xero refused it; a person has to look
    public const SKIPPED = 'skipped';                   // paid or removed before it got to Xero

    protected $fillable = [
        'merchant_id', 'invoice_id', 'status', 'tenant_id', 'xero_invoice_id', 'xero_invoice_number', 'xero_contact_id',
        'amount', 'attempts', 'next_attempt_at', 'last_error', 'created_in_xero_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'next_attempt_at' => 'datetime',
            'created_in_xero_at' => 'datetime',
        ];
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    public function isCreated(): bool
    {
        return $this->status === self::CREATED && !empty($this->xero_invoice_id);
    }

    public function canRetry(): bool
    {
        return in_array($this->status, [self::FAILED, self::NEEDS_ATTENTION], true);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::CREATED => 'In Xero',
            self::PENDING => 'Waiting to go to Xero',
            self::FAILED => 'Could not send',
            self::NEEDS_ATTENTION => 'Needs attention',
            self::SKIPPED => 'Not sent to Xero',
            default => $this->status,
        };
    }

    /** Opens the invoice inside Xero (for the merchant, who is signed in there). */
    public function xeroUrl(): string
    {
        return 'https://go.xero.com/AccountsReceivable/View.aspx?InvoiceID=' . $this->xero_invoice_id;
    }
}
