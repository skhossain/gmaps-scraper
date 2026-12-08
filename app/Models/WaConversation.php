<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A WhatsApp chat with one customer number. */
class WaConversation extends Model
{
    protected $primaryKey = 'wa_id';
    protected $keyType = 'string';
    public $incrementing = false;
    const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'last_message_at' => 'datetime',
            'last_inbound_at' => 'datetime',
            'ad_entry_at' => 'datetime',
            'entry_window_until' => 'datetime',
        ];
    }

    /** Free-form messages are allowed only within 24 hours of the customer's last message. */
    public function windowOpen(): bool
    {
        return $this->last_inbound_at !== null && $this->last_inbound_at->gt(now()->subDay());
    }

    /** Templates are free to this customer until then (Meta's free entry point window), unless the admin switched it off. */
    public function entryWindowOpen(): bool
    {
        return $this->entry_window_until !== null && $this->entry_window_until->isFuture() && \App\Support\AppSettings::freeEntryWindow();
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function adSource(): BelongsTo
    {
        return $this->belongsTo(AdSource::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(WaChatMessage::class, 'wa_id', 'wa_id');
    }

    public function notes(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(WaNote::class, 'wa_id', 'wa_id');
    }
}
