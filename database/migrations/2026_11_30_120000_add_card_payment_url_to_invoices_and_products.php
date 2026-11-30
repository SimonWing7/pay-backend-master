<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A card payment link from the merchant's own payment gateway, offered
        // to payers whose bank isn't supported. Overrides the merchant-wide
        // gateway URL from Settings for this product / payment link.
        foreach (['invoices', 'products'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->string('fallback_payment_url', 2048)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['invoices', 'products'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropColumn('fallback_payment_url');
            });
        }
    }
};
