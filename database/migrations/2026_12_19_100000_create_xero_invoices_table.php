<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An Edfundo Pay payment link that has an invoice in the merchant's Xero.
        // When such a link is paid, the payment is recorded against that Xero
        // invoice (so Xero marks it paid) instead of as received money.
        Schema::create('xero_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->foreignId('invoice_id')->unique()->constrained('invoices')->cascadeOnDelete();
            $table->string('tenant_id');
            $table->string('xero_invoice_id');
            $table->string('xero_invoice_number')->nullable();
            $table->string('xero_contact_id')->nullable();
            $table->decimal('amount', 12, 2);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('xero_invoices');
    }
};
