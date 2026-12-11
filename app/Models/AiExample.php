<?php

namespace App\Models;

use Database\Factories\AiExampleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * A question and our team's answer, chosen by the team to teach the AI how to answer customers of these business
 * types (no types: every customer). The AI follows its tone and approach; prices and links still come from the
 * knowledge file and the settings.
 */
class AiExample extends Model
{
    /** @use HasFactory<AiExampleFactory> */
    use HasFactory;

    protected $fillable = ['types', 'question', 'answer', 'wa_id', 'created_by'];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The newest examples for a customer of these types: theirs and the ones for every customer.
     *
     * @param  list<string>  $types
     * @return Collection<int, AiExample>
     */
    public static function forTypes(array $types, int $limit): Collection
    {
        return self::latest('id')->limit(500)->get()
            ->filter(fn (AiExample $e) => $e->types === null || array_intersect(explode(' ', $e->types), $types))
            ->take($limit)->values();
    }

    /**
     * Business types as stored: upper case, space separated, null for every customer.
     *
     * @param  list<string>|string|null  $types
     */
    public static function normalizeTypes(array|string|null $types): ?string
    {
        $list = is_array($types) ? $types : preg_split('/\s+/', (string) $types, -1, PREG_SPLIT_NO_EMPTY);
        $list = array_values(array_unique(array_filter(array_map(fn ($t) => strtoupper(trim((string) $t)), $list), fn (string $t) => preg_match('/^[A-Z][A-Z0-9_]*$/', $t))));

        return $list ? implode(' ', $list) : null;
    }
}
