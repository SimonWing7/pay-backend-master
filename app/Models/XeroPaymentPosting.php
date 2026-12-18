<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class XeroPaymentPosting extends Model
{
    public const PENDING = 'pending';
    public const POSTED = 'posted';
    public const FAILED = 'failed';                     // retries used up
    public const NEEDS_ATTENTION = 'needs_attention';   // Xero refused it; a person has to look

    protected $fillable = [
        'merchant_id', 'app_user_payment_id', 'amount', 'payment_date', 'status',
        'xero_transaction_id', 'xero_contact_id', 'attempts', 'generation', 'next_attempt_at',
        'last_error', 'posted_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'payment_date' => 'date',
            'next_attempt_at' => 'datetime',
            'posted_at' => 'datetime',
        ];
    }

    public function payment()
    {
        return $this->belongsTo(AppUserPayment::class, 'app_user_payment_id');
    }

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }

    public function canRetry(): bool
    {
        return in_array($this->status, [self::FAILED, self::NEEDS_ATTENTION], true);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::POSTED => 'Sent to Xero',
            self::PENDING => 'Waiting to send',
            self::FAILED => 'Could not send',
            default => 'Needs attention',
        };
    }
}
