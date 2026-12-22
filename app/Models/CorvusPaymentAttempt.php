<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CorvusPaymentAttempt extends Model
{
    protected $guarded = ['id'];
    protected $hidden = ['payment_id', 'request_hash', 'store_id', 'sdk_approval', 'sdk_signature'];
    protected $casts = [
        'payment_id' => 'encrypted',
        'expires_at' => 'datetime',
        'issued_at' => 'datetime',
        'checked_at' => 'datetime',
        'amount_cents' => 'integer',
    ];

    public function active(): bool
    {
        return in_array($this->state, ['initializing', 'ready', 'pending'], true);
    }
}
