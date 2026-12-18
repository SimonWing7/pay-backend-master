<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;

class Merchant extends Authenticatable
{
    use HasFactory, Notifiable, SoftDeletes, \App\Models\Concerns\HasTwoFactor;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'is_active',
        'onboarding_status',
        'must_change_password',
        'iban',
        'bank_name',
        'account_holder_name',
        'lean_destination_id',
        'merchant_trading_name',
        'category_code',
        'sic_code',
        'support_email',
        'support_phone',
        'receipt_cc_email',
        'notification_email',
        'billing_email',
        'allow_payment_reconciliation',
        'show_reward_offer',
        'fee_percentage',
        'billing_enabled',
        'billing_method',
        'website',
        'webhook_url',
        'webhook_secret',
        'logo_path',
        'fallback_type',
        'fallback_payment_url',
        'fallback_bank_name',
        'fallback_account_name',
        'fallback_reference_note',
        'fallback_none_note',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            'allow_payment_reconciliation' => 'boolean',
            'show_reward_offer' => 'boolean',
            'fee_percentage' => 'decimal:2',
            'billing_enabled' => 'boolean',
        ];
    }

    /**
     * Get the consumers for the merchant.
     */
    public function consumers()
    {
        return $this->hasMany(Consumer::class);
    }

    /**
     * Get the products for the merchant.
     */
    public function products()
    {
        return $this->hasMany(Product::class);
    }

    /**
     * Get the invoices for the merchant.
     */
    public function invoices()
    {
        return $this->hasMany(Invoice::class);
    }

    /**
     * Legal entities (companies/trade licenses) under this merchant login —
     * see MerchantEntity for why this exists.
     */
    public function entities()
    {
        return $this->hasMany(MerchantEntity::class);
    }

    public const ONBOARDING_NOT_STARTED = 'not_started';
    public const ONBOARDING_IN_PROGRESS = 'in_progress';
    public const ONBOARDING_SUBMITTED = 'submitted';
    public const ONBOARDING_CHANGES_REQUESTED = 'changes_requested';
    public const ONBOARDING_APPROVED = 'approved';

    public function onboarding()
    {
        return $this->hasOne(MerchantOnboarding::class);
    }

    /** Onboarding approved by Edfundo — the merchant may take real payments. */
    public function isOnboarded(): bool
    {
        // A model built in memory before the DB default is applied has no value yet: that is 'approved'.
        return ($this->onboarding_status ?? self::ONBOARDING_APPROVED) === self::ONBOARDING_APPROVED;
    }

    /** Payers can only pay a merchant whose account is active AND approved. */
    public function acceptsPayments(): bool
    {
        return $this->is_active && $this->isOnboarded();
    }

    /** Still has onboarding to do (including after Edfundo asked for changes). */
    public function onboardingIncomplete(): bool
    {
        return in_array($this->onboarding_status, [
            self::ONBOARDING_NOT_STARTED, self::ONBOARDING_IN_PROGRESS, self::ONBOARDING_CHANGES_REQUESTED,
        ], true);
    }

    /** People invited into this account (the merchant login itself is the primary owner). */
    public function members()
    {
        return $this->hasMany(MerchantUser::class);
    }

    public function xeroConnection()
    {
        return $this->hasOne(XeroConnection::class);
    }

    public function billingCards()
    {
        return $this->hasMany(MerchantBillingCard::class);
    }

    /** The card Edfundo currently charges this merchant's monthly fees to. */
    public const BILLING_CARD = 'card';
    public const BILLING_INVOICE = 'invoice';

    /** Edfundo invoices this merchant (they pay by bank transfer) instead of charging a card. */
    public function billedByInvoice(): bool
    {
        return $this->billing_method === self::BILLING_INVOICE;
    }

    public function activeBillingCard()
    {
        return $this->hasOne(MerchantBillingCard::class)
            ->where('status', MerchantBillingCard::STATUS_ACTIVE)
            ->latestOfMany();
    }

    /**
     * Where fee statements and charge results are emailed: the dedicated
     * billing email if one is set, otherwise the same address as the
     * notification email, then support email, then the login email.
     */
    public function billingRecipient(): string
    {
        return $this->billing_email ?: $this->notification_email ?: $this->support_email ?: $this->email;
    }

    public function billingStatements()
    {
        return $this->hasMany(BillingStatement::class);
    }

    /**
     * Get the groups for the merchant.
     */
    public function groups()
    {
        return $this->hasMany(Group::class);
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new \App\Notifications\MerchantResetPasswordNotification($token, $this->email));
    }


    public function getLogoUrlAttribute(): ?string
    {
        return $this->logo_path
            ? Storage::disk('public')->url($this->logo_path)
            : null;
    }
}
