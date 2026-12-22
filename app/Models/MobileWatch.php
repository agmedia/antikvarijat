<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class MobileWatch extends Model
{
    protected $fillable = ['type', 'name', 'notify', 'criteria', 'fingerprint'];

    protected $casts = ['criteria' => 'array', 'notify' => 'boolean'];

    public function present(): array
    {
        return [
            'id' => (int) $this->id,
            'type' => $this->type,
            'name' => $this->name,
            'notify' => $this->notify,
        ] + ($this->type === 'search' ? ['filters' => $this->criteria] : $this->criteria);
    }
}
