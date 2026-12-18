<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Identifies the merchant in the address behind their Xero "Pay now"
        // button. Random and unguessable, so one merchant's button can never
        // reach another merchant's invoices.
        Schema::table('xero_connections', function (Blueprint $table) {
            $table->string('pay_key', 40)->nullable()->unique()->after('merchant_id');
        });
    }

    public function down(): void
    {
        Schema::table('xero_connections', function (Blueprint $table) {
            $table->dropUnique(['pay_key']);
            $table->dropColumn('pay_key');
        });
    }
};
