<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Invoices are now queued for Xero and created in the background, so a row
        // exists before Xero has an invoice for it. Rows made so far are created ones.
        Schema::table('xero_invoices', function (Blueprint $table) {
            $table->string('xero_invoice_id')->nullable()->change();
            $table->string('status', 30)->default('created')->after('invoice_id');
            $table->unsignedInteger('attempts')->default(0)->after('amount');
            $table->timestamp('next_attempt_at')->nullable()->after('attempts');
            $table->text('last_error')->nullable()->after('next_attempt_at');
            $table->timestamp('created_in_xero_at')->nullable()->after('last_error');
            $table->index(['status', 'next_attempt_at']);
        });

        // The merchant says they have added the Pay by Bank button in Xero, so
        // invoices are not created (and sent) with no way to pay them.
        Schema::table('xero_connections', function (Blueprint $table) {
            $table->timestamp('pay_button_confirmed_at')->nullable()->after('pay_key');
        });
    }

    public function down(): void
    {
        Schema::table('xero_connections', function (Blueprint $table) {
            $table->dropColumn('pay_button_confirmed_at');
        });

        Schema::table('xero_invoices', function (Blueprint $table) {
            $table->dropIndex(['status', 'next_attempt_at']);
            $table->dropColumn(['status', 'attempts', 'next_attempt_at', 'last_error', 'created_in_xero_at']);
        });
    }
};
