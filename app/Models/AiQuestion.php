<?php

namespace App\Models;

use Database\Factories\AiQuestionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A question the AI could not answer from the knowledge (a FEATURE_UNKNOWN / PRODUCT_UNCLEAR alert), counted each
 * time a customer asks it, until the team answers it (an example for the AI), adds it to the knowledge file, or
 * ignores it.
 */
class AiQuestion extends Model
{
    /** @use HasFactory<AiQuestionFactory> */
    use HasFactory;

    /** The alert types that are a question the AI could not answer. */
    public const ALERT_TYPES = ['FEATURE_UNKNOWN', 'PRODUCT_UNCLEAR'];

    public const RESOLUTIONS = ['answered', 'knowledge', 'ignored'];

    protected $fillable = ['topic', 'types', 'asked', 'last_wa_id', 'last_asked_at', 'resolved_at', 'resolved_by', 'resolution', 'example_id'];

    protected function casts(): array
    {
        return ['last_asked_at' => 'datetime', 'resolved_at' => 'datetime', 'asked' => 'integer'];
    }

    /** @param  Builder<AiQuestion>  $query */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('resolved_at');
    }

    public function example(): BelongsTo
    {
        return $this->belongsTo(AiExample::class, 'example_id');
    }

    /** Counts the question: the same open topic (case ignored) from another customer counts once more, else it is a new question. */
    public static function record(string $topic, ?string $types, string $waId): self
    {
        $topic = mb_substr(trim($topic), 0, 300);
        $open = self::open()->whereRaw('lower(topic) = ?', [mb_strtolower($topic)])->first();
        if (! $open) {
            return self::create(['topic' => $topic, 'types' => $types, 'last_wa_id' => $waId, 'last_asked_at' => now()]);
        }
        $sameCustomer = $open->last_wa_id === $waId && $open->last_asked_at?->gt(now()->subDay()); // asking again is not another customer
        $open->update([
            'asked' => $open->asked + ($sameCustomer ? 0 : 1), 'last_wa_id' => $waId, 'last_asked_at' => now(),
            'types' => AiExample::normalizeTypes(trim($open->types.' '.$types)),
        ]);

        return $open;
    }
}
