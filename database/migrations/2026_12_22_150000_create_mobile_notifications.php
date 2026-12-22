<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mobile_devices', static function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->foreignId('access_token_id')->unique()->constrained('personal_access_tokens')->onDelete('cascade');
            $table->string('token_hash', 64)->unique();
            $table->text('encrypted_token');
            $table->string('environment', 12);
            $table->string('locale', 2);
            $table->timestamps();
        });

        Schema::create('mobile_notification_preferences', static function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->onDelete('cascade');
            $table->boolean('orders')->default(true);
            $table->boolean('books')->default(true);
            $table->boolean('promotions')->default(false);
            $table->timestamp('opted_in_at')->nullable();
            $table->timestamp('opted_out_at')->nullable();
            $table->timestamp('orders_since')->nullable();
        });

        Schema::create('mobile_push_deliveries', static function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained('mobile_devices')->onDelete('cascade');
            $table->string('fingerprint', 64)->unique();
            $table->string('kind', 16);
            $table->string('locale', 2);
            $table->text('payload');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_push_deliveries');
        Schema::dropIfExists('mobile_notification_preferences');
        Schema::dropIfExists('mobile_devices');
    }
};
