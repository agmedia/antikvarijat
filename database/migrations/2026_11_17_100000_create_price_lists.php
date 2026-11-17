<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreatePriceLists extends Migration
{
    public function up()
    {
        // Separate tables: no rebuild or mass update of the large products table.
        Schema::create('product_anchor_prices', function (Blueprint $table) {
            $table->unsignedBigInteger('product_id')->primary();
            $table->decimal('price', 15, 2);
            $table->date('reference_date');
            $table->dateTime('captured_at');
            $table->string('source', 32);
        });

        Schema::create('price_list_baselines', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->date('reference_date');
            $table->unsignedBigInteger('max_product_id');
            $table->unsignedBigInteger('last_product_id')->default(0);
            $table->decimal('currency_rate', 20, 10);
            $table->dateTime('started_at');
            $table->dateTime('completed_at')->nullable();
        });

        Schema::create('price_list_publications', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->date('publication_date')->unique();
            $table->string('status', 16)->default('processing');
            $table->unsignedBigInteger('max_product_id');
            $table->unsignedBigInteger('last_product_id')->default(0);
            $table->unsignedBigInteger('product_count')->default(0);
            $table->unsignedBigInteger('bytes_written')->default(0);
            $table->decimal('currency_rate', 20, 10);
            $table->string('filename');
            $table->dateTime('started_at');
            $table->dateTime('published_at')->nullable();
            $table->string('sha256', 64)->nullable();
        });
    }

    public function down()
    {
        Schema::dropIfExists('price_list_publications');
        Schema::dropIfExists('price_list_baselines');
        Schema::dropIfExists('product_anchor_prices');
    }
}
