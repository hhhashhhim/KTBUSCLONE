<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateBookingQrPayments extends Migration
{
    public function up()
    {
        Schema::create('booking_qr_accounts', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id')->unique();
            $t->unsignedBigInteger('account_head_id'); $t->timestamps();
        });
        Schema::create('booking_qr_payments', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('terminal_id');
            $t->unsignedBigInteger('account_head_id');
            $t->string('idempotency_key', 64); $t->unique(['company_id', 'idempotency_key'], 'qr_company_request_unique');
            $t->string('order_id', 40)->unique(); $t->string('transaction_id', 15)->unique();
            $t->string('environment', 16); $t->string('merchant_id'); $t->string('bank_terminal_id');
            $t->string('transaction_date', 8); $t->decimal('amount', 14, 2);
            $t->string('status', 32)->index(); $t->string('bank_code', 16)->nullable();
            $t->string('review_reason')->nullable(); $t->longText('qr_image')->nullable();
            $t->longText('snapshot'); $t->string('display_token_hash', 64)->unique();
            $t->timestamp('hold_until'); $t->timestamp('last_checked_at')->nullable();
            $t->timestamp('bank_confirmed_at')->nullable(); $t->timestamp('paid_at')->nullable();
            $t->timestamps();
        });
        Schema::table('tickets', function (Blueprint $t) {
            $t->string('payment_method', 16)->nullable()->index();
            $t->unsignedBigInteger('qr_payment_id')->nullable()->index();
        });
    }

    public function down()
    {
        // Never roll back a deployed payment migration while it contains payments.
        if (\Illuminate\Support\Facades\DB::table('booking_qr_payments')->exists()) {
            throw new \RuntimeException('QR payments exist. Preserve their audit history.');
        }
        Schema::table('tickets', function (Blueprint $t) { $t->dropColumn(['payment_method', 'qr_payment_id']); });
        Schema::dropIfExists('booking_qr_payments'); Schema::dropIfExists('booking_qr_accounts');
    }
}
