<?php

namespace App\Services;

use App\Exceptions\GeminiRateLimited;
use App\Support\AppSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Google AI Studio (Gemini API). Works on the free tier: a "too many requests" answer (429) is reported as
 * GeminiRateLimited, so the caller can wait and try again instead of failing.
 */
class Gemini
{
    public static function configured(): bool
    {
        return (bool) AppSettings::geminiKey();
    }

    /**
     * One answer as JSON that follows $schema (Gemini's structured output).
     *
     * @param  array<int, array{role: 'user'|'model', text: string, files?: array<int, array{mime: string, data: string}>}>  $history
     *                                                                                                                                 oldest first; the last turn is the customer's; files are sent as they are (audio, images, PDF)
     * @param  array<string, mixed>  $schema  an OpenAPI-style response schema
     * @return array<string, mixed>
     */
    public function json(string $systemInstruction, array $history, array $schema): array
    {
        if (! self::configured()) {
            throw new RuntimeException('Gemini is not configured: save a Google AI Studio key in Templates & settings.');
        }
        $model = AppSettings::geminiModel();
        $response = Http::withHeaders(['x-goog-api-key' => AppSettings::geminiKey()])
            ->timeout(90)
            ->retry(2, 3000, fn ($e) => $e instanceof ConnectionException, throw: false)
            ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent", [
                'system_instruction' => ['parts' => [['text' => $systemInstruction]]],
                'contents' => array_map(fn (array $turn) => ['role' => $turn['role'], 'parts' => [
                    ['text' => $turn['text']],
                    ...array_map(fn (array $f) => ['inline_data' => ['mime_type' => $f['mime'], 'data' => base64_encode($f['data'])]], $turn['files'] ?? []),
                ]], $history),
                'generationConfig' => ['temperature' => 0.4, 'responseMimeType' => 'application/json', 'responseSchema' => $schema],
            ]);
        if (in_array($response->status(), [429, 503], true)) {
            throw new GeminiRateLimited('Gemini is busy or the free limit is used up: '.($response->json('error.message') ?? $response->status()));
        }
        if ($response->failed()) {
            throw new RuntimeException('Gemini error '.$response->status().': '.($response->json('error.message') ?? $response->body()));
        }
        $text = collect($response->json('candidates.0.content.parts', []))->pluck('text')->implode('');
        $data = json_decode($text, true);
        if (! is_array($data)) {
            throw new RuntimeException('Gemini did not answer with JSON: '.mb_substr($text, 0, 200));
        }

        return $data;
    }
}
