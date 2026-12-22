<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class MobileBanner extends Model
{
    protected $fillable = [
        'title', 'title_en', 'subtitle', 'subtitle_en', 'image_url', 'image_url_en',
        'category_path', 'book_id', 'post_id', 'active', 'sort_order', 'starts_at', 'ends_at',
    ];

    protected $casts = [
        'active' => 'boolean',
        'book_id' => 'integer',
        'post_id' => 'integer',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
    ];
}
