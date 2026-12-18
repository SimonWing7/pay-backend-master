<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One Xero organisation per merchant.
        Schema::create('xero_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('pending'); // pending, active, needs_reconnect, disconnected
            $table->string('xero_connection_id')->nullable(); // Xero's id for this link, needed to disconnect
            $table->string('tenant_id')->nullable();
            $table->string('tenant_name')->nullable();
            $table->string('base_currency', 3)->nullable();
            $table->text('access_token')->nullable();  // encrypted
            $table->text('refresh_token')->nullable(); // encrypted
            $table->timestamp('access_token_expires_at')->nullable();
            $table->text('scopes')->nullable();
            $table->string('bank_account_id')->nullable();
            $table->string('bank_account_name')->nullable();
            $table->string('default_account_code', 50)->nullable();
            $table->string('default_account_name')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('last_posted_at')->nullable();
            $table->timestamp('reconnect_notified_at')->nullable();
            $table->timestamp('connected_at')->nullable();
            $table->timestamps();
        });

        // One row per payment sent (or waiting to be sent) to Xero.
        Schema::create('xero_payment_postings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('app_user_payment_id')->unique()->constrained('app_user_payments')->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            $table->date('payment_date'); // Dubai date the payment was confirmed
            $table->string('status', 20)->default('pending'); // pending, posted, failed, needs_attention
            $table->string('xero_transaction_id')->nullable();
            $table->string('xero_contact_id')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('generation')->default(0); // goes up on a manual retry; part of the idempotency key
            $table->timestamp('next_attempt_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'next_attempt_at']);
            $table->index(['merchant_id', 'status']);
        });

        // Remembers which Xero contact is which payer, so a parent paying again
        // does not cost another lookup (Xero limits calls per day).
        Schema::create('xero_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->string('tenant_id');
            $table->string('lookup_key'); // lower-case email, or "name:" plus lower-case name
            $table->string('xero_contact_id');
            $table->timestamps();

            $table->unique(['merchant_id', 'tenant_id', 'lookup_key']);
        });

        Schema::table('products', function (Blueprint $table) {
            // Which Xero income account this product's payments are recorded under.
            $table->string('xero_account_code', 50)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('xero_account_code');
        });
        Schema::dropIfExists('xero_contacts');
        Schema::dropIfExists('xero_payment_postings');
        Schema::dropIfExists('xero_connections');
    }
};
