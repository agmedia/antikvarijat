<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('mobile_banners', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('title_en')->nullable();
            $table->string('subtitle', 255)->nullable();
            $table->string('subtitle_en', 255)->nullable();
            $table->text('image_url');
            $table->text('image_url_en')->nullable();
            $table->string('category_path', 255)->nullable();
            $table->unsignedBigInteger('book_id')->nullable();
            $table->unsignedBigInteger('post_id')->nullable();
            $table->boolean('active')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->timestamps();
            $table->index(['active', 'sort_order', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_banners');
    }
};
