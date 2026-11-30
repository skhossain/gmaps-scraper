<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PushSubscription extends Model
{
    const UPDATED_AT = null;

    protected $fillable = ['user_id', 'kind', 'endpoint', 'keys', 'user_agent'];

    protected function casts(): array
    {
        return ['keys' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
