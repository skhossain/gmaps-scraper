<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A Google Maps collector run; executed by the Node worker in collector-worker/. */
class ScrapeRun extends Model
{
    public const ACTIVE = ['queued', 'running'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'jobs' => 'array',
            'progress' => 'array',
            'totals' => 'array',
            'stop_requested' => 'boolean',
            'heartbeat_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function logs(): HasMany
    {
        return $this->hasMany(ScrapeLog::class);
    }
}
