<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateCorvusPaymentAttempts extends Migration
{
    public function up(): void
    {
        Schema::create('corvus_payment_attempts', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('order_id');
            $table->char('request_hash', 64);
            $table->string('order_number', 36)->unique();
            $table->string('environment', 16);
            $table->string('store_id', 32);
            $table->unsignedBigInteger('amount_cents');
            $table->string('state', 16);
            $table->text('payment_id')->nullable();
            $table->string('sdk_approval', 32)->nullable();
            $table->char('sdk_signature', 64)->nullable();
            $table->string('response_code', 12)->nullable();
            $table->string('reference', 64)->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();

            $table->unique(['order_id', 'request_hash']);
            $table->index(['order_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('corvus_payment_attempts');
    }
}
