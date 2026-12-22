<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mobile_watches', static function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->string('type', 20);
            $table->string('name', 100)->nullable();
            $table->boolean('notify');
            $table->text('criteria');
            $table->string('fingerprint', 64);
            $table->timestamps();
            $table->unique(['user_id', 'fingerprint']);
        });

        // One row per customer and matching book, even when multiple subscriptions overlap.
        Schema::create('mobile_watch_books', static function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->unsignedBigInteger('product_id');
            $table->timestamp('processed_at')->nullable();
            $table->unique(['user_id', 'product_id']);
            $table->index(['user_id', 'processed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_watch_books');
        Schema::dropIfExists('mobile_watches');
    }
};
