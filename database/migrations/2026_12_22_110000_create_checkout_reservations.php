<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Older database snapshots lack some fields used by the shared web checkout.
        // Leave them intact on rollback, as they may contain web order data.
        $existing = Schema::getColumnListing('orders');
        Schema::table('orders', function (Blueprint $table) use ($existing) {
            foreach (['payment_state', 'shipping_state', 'locale'] as $name) {
                if (!in_array($name, $existing, true)) {
                    $table->string($name)->nullable();
                }
            }
            if (!in_array('birthday_year', $existing, true)) {
                $table->integer('birthday_year')->nullable();
            }
            if (!in_array('napomena', $existing, true)) {
                $table->text('napomena')->nullable();
            }
            $table->string('source', 12)->default('web')->index();
            $table->char('mobile_token_hash', 64)->nullable();
            $table->char('mobile_key', 64)->nullable()->unique();
            $table->char('mobile_digest', 64)->nullable();
        });
        Schema::create('checkout_reservations', function (Blueprint $table) {
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('product_id')->index();
            $table->unsignedInteger('quantity');
            $table->dateTime('expires_at')->index();
            $table->dateTime('checked_at')->nullable()->index();
            $table->string('web_merchant', 64)->nullable();
            $table->dateTime('missing_since')->nullable();
            $table->primary(['order_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('checkout_reservations');
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['source']);
            $table->dropUnique(['mobile_key']);
            $table->dropColumn(['source', 'mobile_token_hash', 'mobile_key', 'mobile_digest']);
        });
    }
};
