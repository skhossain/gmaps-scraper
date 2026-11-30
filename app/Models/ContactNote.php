<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContactNote extends Model
{
    const UPDATED_AT = null;

    public const KINDS = ['note', 'call', 'meeting', 'whatsapp', 'sms', 'email'];

    protected $fillable = ['business_id', 'kind', 'note', 'user_id'];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
