<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            // Open links only: most successful payments the link accepts
            // (e.g. the first 20 parents to pay for a trip). Null = no limit.
            $table->unsignedInteger('max_payments')->nullable()->after('custom_fields');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('max_payments');
        });
    }
};
