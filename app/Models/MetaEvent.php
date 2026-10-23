<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MetaEvent extends Model
{
    protected $guarded = [];

    protected $hidden = ['payload'];

    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array',
            'capi_enabled' => 'boolean',
            'sent_at' => 'datetime',
            'available_at' => 'datetime',
            'browser_claimed_at' => 'datetime',
        ];
    }

    public function browserEvent(): array
    {
        return [
            'event_name' => $this->event_name,
            'event_id' => $this->event_id,
            'custom_data' => $this->payload['custom_data'] ?? [],
        ];
    }
}
