<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A business from Google Maps (or added by hand). Never deleted, only deactivated. */
class Business extends Model
{
    protected $guarded = ['id', 'phone_digits', 'phone_tail', 'last_activity'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'no_whatsapp' => 'boolean',
            'last_activity' => 'datetime',
        ];
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    public function notes(): HasMany
    {
        return $this->hasMany(ContactNote::class);
    }

    /** Finds a business by any phone format: matches on the last 10 digits (8801712345678 = 01712-345678). */
    public static function findByPhone(string $phone): ?self
    {
        $tail = substr(preg_replace('/\D/', '', $phone), -10);

        return strlen($tail) >= 8
            ? static::where('phone_tail', $tail)->orderByDesc('active')->orderBy('id')->first()
            : null;
    }
}
