<?php

namespace App\Http\Controllers;

use App\Models\AiAlert;
use App\Models\AiExample;
use App\Models\AiQuestion;
use App\Services\WhatsApp\KnowledgeBase;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Teaching the AI reply: the answers the team chose as examples (saved with ⭐ in the inbox or here), and the
 * questions the AI could not answer, most asked first, until the team answers them.
 */
class AiTrainingController extends Controller
{
    public function page(): Response
    {
        return Inertia::render('AiTraining/Index', [
            'questions' => AiQuestion::query()->where(fn ($q) => $q->whereNull('resolved_at')->orWhere('resolved_at', '>', now()->subDays(30)))
                ->orderByRaw('resolved_at is not null')->orderByDesc('asked')->orderByDesc('last_asked_at')->limit(300)
                ->get(['id', 'topic', 'types', 'asked', 'last_wa_id', 'last_asked_at', 'resolved_at', 'resolution']),
            'examples' => AiExample::with('creator:id,username')->latest('id')->limit(500)->get()
                ->map(fn (AiExample $e) => [...$e->only('id', 'types', 'question', 'answer', 'wa_id', 'created_at'), 'by' => $e->creator?->username]),
            'types' => $this->types(),
            'perPrompt' => (int) config('whatsapp.ai_reply.examples'),
        ]);
    }

    /** Saves an answer as an example; with question_id it also answers that unanswered question. */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, [
            'wa_id' => ['nullable', 'string', 'max:20'],
            'question_id' => ['nullable', 'integer', Rule::exists('ai_questions', 'id')],
        ]);
        $example = AiExample::create([...$data, 'types' => AiExample::normalizeTypes($data['types'] ?? null), 'created_by' => $request->user()->id]);
        if ($question = AiQuestion::find($data['question_id'] ?? null)) {
            $question->update(['resolved_at' => now(), 'resolved_by' => $request->user()->id, 'resolution' => 'answered', 'example_id' => $example->id]);
        }
        Audit::log('ai.example.create', ['ai_example', $example->id], ['types' => $example->types, 'question' => mb_substr($example->question, 0, 200)]);

        return response()->json(['ok' => true, 'example' => $example]);
    }

    public function update(Request $request, AiExample $example): JsonResponse
    {
        $data = $this->validated($request);
        $example->update([...$data, 'types' => AiExample::normalizeTypes($data['types'] ?? null)]);
        Audit::log('ai.example.update', ['ai_example', $example->id], ['types' => $example->types]);

        return response()->json(['ok' => true, 'example' => $example]);
    }

    public function destroy(AiExample $example): JsonResponse
    {
        $example->delete();
        Audit::log('ai.example.delete', ['ai_example', $example->id], ['question' => mb_substr($example->question, 0, 200)]);

        return response()->json(['ok' => true]);
    }

    /** Closes an unanswered question without an example (added to the knowledge file, or not worth it); null opens it again. */
    public function resolve(Request $request, AiQuestion $question): JsonResponse
    {
        $data = $request->validate(['resolution' => ['nullable', Rule::in(['knowledge', 'ignored'])]]);
        $resolution = $data['resolution'] ?? null;
        $question->update(['resolved_at' => $resolution ? now() : null, 'resolved_by' => $resolution ? $request->user()->id : null, 'resolution' => $resolution]);
        Audit::log('ai.question.resolve', ['ai_question', $question->id], ['resolution' => $resolution ?? 'reopened']);

        return response()->json(['ok' => true]);
    }

    /** The open question the AI could not answer in this chat lately, so the inbox can offer to teach the agent's answer. */
    public function chatQuestion(string $waId): JsonResponse
    {
        $question = AiAlert::where('wa_id', $waId)->whereNotNull('question_id')->where('created_at', '>', now()->subDays(3))
            ->latest('id')->first()?->question;

        return response()->json(['question' => $question && ! $question->resolved_at ? $question->only('id', 'topic', 'types') : null]);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function validated(Request $request, array $extra = []): array
    {
        return $request->validate([
            'question' => ['required', 'string', 'max:2000'],
            'answer' => ['required', 'string', 'max:4000'],
            'types' => ['nullable', 'array'],
            'types.*' => ['string', 'regex:/^[A-Za-z][A-Za-z0-9_]*$/'],
            ...$extra,
        ]);
    }

    /** @return array<string, string> */
    private function types(): array
    {
        return is_file(config('whatsapp.ai_reply.knowledge_file')) ? KnowledgeBase::load()->labels() : [];
    }
}
