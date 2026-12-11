<?php

namespace App\Models;

use App\Support\AppSettings;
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
            'meta_pricing_at' => 'datetime',
            'entry_denied_at' => 'datetime',
            'ai_paused_until' => 'datetime',
        ];
    }

    /** The customer service window: 24 hours from the customer's last message. */
    public function windowOpen(): bool
    {
        return $this->last_inbound_at !== null && $this->last_inbound_at->gt(now()->subDay());
    }

    /**
     * Whether the app lets an agent send a normal (non-template) message: in the 24-hour window, or in the ad customer's
     * 7-day window while that option is on. Meta documents the first only, so it may still reject a later message.
     */
    public function canSendFreeForm(): bool
    {
        return $this->windowOpen() || $this->entryWindowOpen();
    }

    /** Templates are free to this customer until then (Meta's free entry point window), unless the admin switched it off. */
    public function entryWindowOpen(): bool
    {
        return $this->entry_window_until !== null && $this->entry_window_until->isFuture() && AppSettings::freeEntryWindow();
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

    public function notes(): HasMany
    {
        return $this->hasMany(WaNote::class, 'wa_id', 'wa_id');
    }
}
