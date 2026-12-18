<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class XeroInvoice extends Model
{
    protected $fillable = [
        'merchant_id', 'invoice_id', 'tenant_id', 'xero_invoice_id', 'xero_invoice_number', 'xero_contact_id', 'amount',
    ];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    /** Opens the invoice inside Xero (for the merchant, who is signed in there). */
    public function xeroUrl(): string
    {
        return 'https://go.xero.com/AccountsReceivable/View.aspx?InvoiceID=' . $this->xero_invoice_id;
    }
}
