<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The live webshop already uses these columns. Its original user_details migration omitted them.
        foreach (['company', 'oib'] as $column) {
            if (! Schema::hasColumn('user_details', $column)) {
                Schema::table('user_details', static fn (Blueprint $table) => $table->string($column)->nullable());
            }
        }

        Schema::table('user_details', static function (Blueprint $table) {
            $table->string('house_number', 24)->nullable();
        });

        Schema::create('customer_addresses', static function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->string('label', 60)->nullable();
            $table->string('first_name', 90);
            $table->string('last_name', 90);
            $table->string('email', 191);
            $table->string('phone', 40);
            $table->string('street', 165);
            $table->string('house_number', 24);
            $table->string('zip', 20);
            $table->string('city', 100);
            $table->string('country', 100);
            $table->string('company', 191)->nullable();
            $table->string('oib', 32)->nullable();
            $table->timestamps();
        });

        // Web wishlist entries are requests to receive stock alerts. Saving a favorite never opts in.
        Schema::create('customer_favorites', static function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->unsignedBigInteger('product_id');
            $table->timestamp('created_at');
            $table->primary(['user_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_favorites');
        Schema::dropIfExists('customer_addresses');
        Schema::table('user_details', static function (Blueprint $table) {
            $table->dropColumn('house_number');
        });
        // Preserve the webshop's existing company and oib data.
    }
};
