<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class WaChatMessage extends Model
{
    use SoftDeletes; // "deleted" messages stay in the table (audit), hidden from the inbox

    const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['ai' => 'boolean'];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(WaConversation::class, 'wa_id', 'wa_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The message this one quotes (null once that one is deleted from the inbox). */
    public function replyTo(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reply_to_id')->select(['id', 'direction', 'type', 'body']);
    }
}
