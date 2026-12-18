<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Product extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'merchant_id',
        'merchant_entity_id',
        'name',
        'description',
        'fee',
        'uuid',
        'state',
        'custom_fields',
        'fallback_payment_url',
        'xero_account_code',
    ];

    /**
     * Boot the model.
     */
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($product) {
            if (empty($product->uuid)) {
                $product->uuid = (string) Str::uuid();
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
            'fee'           => 'double',
            'custom_fields' => 'array',
        ];
    }

    /**
     * Get the merchant that owns the product.
     */
    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }

    public function merchantEntity()
    {
        return $this->belongsTo(MerchantEntity::class);
    }

    /**
     * Get the invoice details for the product.
     */
    public function invoiceDetails()
    {
        return $this->hasMany(InvoiceDetail::class);
    }

    /**
     * Scheduled payment-reminder broadcasts for this product's invoices.
     */
    public function reminders()
    {
        return $this->hasMany(ProductReminder::class);
    }
}

