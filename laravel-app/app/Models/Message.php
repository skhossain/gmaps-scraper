<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** CRM message log. Saved as "draft" when WhatsApp/SMS is opened, "sent" once it really went out. */
class Message extends Model
{
    const UPDATED_AT = null;

    protected $fillable = ['business_id', 'channel', 'body', 'status', 'user_id', 'wa_message_id', 'sent_at'];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
