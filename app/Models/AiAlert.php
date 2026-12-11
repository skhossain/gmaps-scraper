<?php

namespace App\Models;

use Database\Factories\AiAlertFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A note from the AI reply to the team about one chat, kept on the AI alerts page until someone opens it. */
class AiAlert extends Model
{
    /** @use HasFactory<AiAlertFactory> */
    use HasFactory;

    public const KINDS = ['deal', 'confused'];

    /**
     * The alert types the AI may raise (the same names as in the knowledge file). kind: the colour / push title;
     * pauses: the AI stops answering that chat for a day so the team takes over, otherwise it keeps talking.
     *
     * @var array<string, array{kind: 'deal'|'confused', pauses: bool}>
     */
    public const TYPES = [
        'DEAL_READY' => ['kind' => 'deal', 'pauses' => true],
        'DEAL_REQUEST' => ['kind' => 'deal', 'pauses' => true],
        'MEET_BOOKED' => ['kind' => 'deal', 'pauses' => false],
        'PRICE_ASKED' => ['kind' => 'deal', 'pauses' => false], // prices switched off: an agent tells the price // raised by the app when the customer picks a Meet time
        'SUPPORT' => ['kind' => 'confused', 'pauses' => true],
        'CUSTOM_NEED' => ['kind' => 'confused', 'pauses' => true],
        'DEMO_REQUEST' => ['kind' => 'confused', 'pauses' => true],
        'PRICE_TOO_LOW' => ['kind' => 'confused', 'pauses' => false],
        'PRODUCT_UNCLEAR' => ['kind' => 'confused', 'pauses' => false],
        'FEATURE_UNKNOWN' => ['kind' => 'confused', 'pauses' => false],
        'PRICE_NOT_SET' => ['kind' => 'confused', 'pauses' => false],
        'NOT_INTERESTED' => ['kind' => 'confused', 'pauses' => false],
        'SECURITY' => ['kind' => 'confused', 'pauses' => false],
        'OTHER' => ['kind' => 'confused', 'pauses' => false],
    ];

    const UPDATED_AT = null;

    protected $fillable = ['wa_id', 'kind', 'type', 'note', 'details', 'read_at', 'read_by', 'question_id'];

    protected function casts(): array
    {
        return ['read_at' => 'datetime', 'details' => 'array'];
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(AiQuestion::class, 'question_id');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(WaConversation::class, 'wa_id', 'wa_id');
    }
}
