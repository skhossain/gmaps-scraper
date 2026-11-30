<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BulkRun extends Model
{
    public const ACTIVE = ['queued', 'running'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'template' => 'array',
            'filters' => 'array',
            'settings' => 'array',
            'recipient_ids' => 'array',
            'errors' => 'array',
            'skip_sent' => 'boolean',
            'stop_requested' => 'boolean',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }
}
