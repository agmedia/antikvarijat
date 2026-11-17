<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductAnchorPrice extends Model
{
    protected $primaryKey = 'product_id';
    public $incrementing = false;
    public $timestamps = false;
    protected $guarded = ['*'];
}
