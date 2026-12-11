<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // How a merchant pays Edfundo's monthly fee: 'card' (charged to the
        // card they registered) or 'invoice' (Edfundo invoices them
        // separately and they pay by bank transfer).
        Schema::table('merchants', function (Blueprint $table) {
            $table->string('billing_method', 20)->default('card')->after('billing_enabled');
        });

        // Everyone who hasn't registered a card is billed by invoice today.
        DB::table('merchants')
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('merchant_billing_cards')
                    ->whereColumn('merchant_billing_cards.merchant_id', 'merchants.id')
                    ->where('merchant_billing_cards.status', 'active');
            })
            ->update(['billing_method' => 'invoice']);

        // An invoiced statement has no card charge date.
        Schema::table('billing_statements', function (Blueprint $table) {
            $table->timestamp('charge_due_at')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('merchants', function (Blueprint $table) {
            $table->dropColumn('billing_method');
        });
    }
};
