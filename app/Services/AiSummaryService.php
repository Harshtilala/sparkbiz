<?php

namespace App\Services;

use App\Models\Email;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class AiSummaryService
{
    /**
     * Summarize one email and assign a priority score (1-100).
     * Never throws: on API error, rate limit, or repeated bad JSON, it returns
     * a safe fallback result so email sync always succeeds.
     *
     * @return array{summary: string, score: int, priority: string, status: string, stop_batch: bool}
     */
    public function summarize(string $sender, string $subject, string $plainBody): array
    {
        $provider = (string) config('mailmind.ai.provider', 'gemini');
        $maxChars = (int) config('mailmind.ai.max_body_chars', 2000);
        $cleanBody = $this->cleanBodyText($plainBody, $maxChars);

        if (! $this->hasApiKey($provider)) {
            return $this->fallbackResult($cleanBody, stopBatch: true);
        }

        $basePrompt = $this->buildPrompt($sender, $subject, $cleanBody);

        // Attempt 1 + 1 retry if the model returns invalid JSON.
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $prompt = $attempt === 1
                ? $basePrompt
                : $basePrompt."\n\nIMPORTANT: Your previous response was not valid JSON. Return ONLY a raw JSON object with keys \"summary\" (string) and \"score\" (integer 1 to 100).";

            $callResult = $this->callProvider($provider, $prompt);

            if ($callResult['error']) {
                return $this->fallbackResult($cleanBody, stopBatch: $callResult['stop_batch']);
            }

            $parsed = $this->parseAndValidateJson($callResult['text']);

            if ($parsed !== null) {
                return [
                    'summary' => $parsed['summary'],
                    'score' => $parsed['score'],
                    'priority' => Email::priorityFromScore($parsed['score']),
                    'status' => 'done',
                    'stop_batch' => false,
                ];
            }

            Log::warning('MailMind AI returned invalid JSON.', [
                'provider' => $provider,
                'attempt' => $attempt,
            ]);
        }

        // Both attempts returned bad JSON -> fall back safely.
        return $this->fallbackResult($cleanBody, stopBatch: false);
    }

    /**
     * Build a safe default summary when AI cannot run.
     *
     * @return array{summary: string, score: int, priority: string, status: string, stop_batch: bool}
     */
    public function fallbackResult(string $plainBody, bool $stopBatch = false, string $status = 'fallback'): array
    {
        $preview = $this->cleanBodyText($plainBody, 160);
        $summary = $preview !== ''
            ? Str::limit($preview, 155, '...')
            : 'Summary unavailable. Open the email to read its contents.';

        $score = 50;

        return [
            'summary' => $summary,
            'score' => $score,
            'priority' => Email::priorityFromScore($score),
            'status' => $status,
            'stop_batch' => $stopBatch,
        ];
    }

    /**
     * Parse JSON text returned by the LLM and verify required keys.
     *
     * @return array{summary: string, score: int}|null
     */
    public function parseAndValidateJson(string $rawText): ?array
    {
        $trimmed = trim($rawText);

        // Strip optional ```json ... ``` markdown fences if a model wraps JSON.
        if (str_starts_with($trimmed, '```')) {
            $trimmed = (string) preg_replace('/^```(?:json)?\s*/i', '', $trimmed);
            $trimmed = (string) preg_replace('/\s*```$/', '', $trimmed);
            $trimmed = trim($trimmed);
        }

        $decoded = json_decode($trimmed, true);

        if (! is_array($decoded)) {
            return null;
        }

        $summary = $decoded['summary'] ?? null;
        $score = $decoded['score'] ?? null;

        if (! is_string($summary) || trim($summary) === '' || ! is_numeric($score)) {
            return null;
        }

        $clampedScore = max(1, min(100, (int) round((float) $score)));

        return [
            'summary' => Str::limit(trim(preg_replace('/\s+/', ' ', $summary) ?? $summary), 280, '...'),
            'score' => $clampedScore,
        ];
    }

    /**
     * Check whether the configured AI provider has an API key set.
     */
    protected function hasApiKey(string $provider): bool
    {
        if ($provider === 'groq') {
            return trim((string) config('mailmind.ai.groq.api_key', '')) !== '';
        }

        return trim((string) config('mailmind.ai.gemini.api_key', '')) !== '';
    }

    /**
     * Dispatch request to the configured LLM provider.
     *
     * @return array{text: string, error: bool, stop_batch: bool}
     */
    protected function callProvider(string $provider, string $prompt): array
    {
        try {
            if ($provider === 'groq') {
                return $this->callGroq($prompt);
            }

            return $this->callGemini($prompt);
        } catch (Throwable $e) {
            Log::warning('MailMind AI request exception.', [
                'provider' => $provider,
                'message' => $e->getMessage(),
            ]);

            return [
                'text' => '',
                'error' => true,
                'stop_batch' => false,
            ];
        }
    }

    /**
     * Call Google Gemini via the Interactions REST API with strict JSON schema output.
     *
     * @return array{text: string, error: bool, stop_batch: bool}
     */
    protected function callGemini(string $prompt): array
    {
        $apiKey = (string) config('mailmind.ai.gemini.api_key', '');
        $model = (string) config('mailmind.ai.gemini.model', 'gemini-3.8-flash');
        $timeout = (int) config('mailmind.ai.timeout_seconds', 20);

        $response = Http::timeout($timeout)
            ->withHeaders([
                'x-goog-api-key' => $apiKey,
                'Content-Type' => 'application/json',
            ])
            ->post('https://generativelanguage.googleapis.com/v1beta/interactions', [
                'model' => $model,
                'input' => $prompt,
                'response_format' => [
                    'type' => 'text',
                    'mime_type' => 'application/json',
                    'schema' => [
                        'type' => 'object',
                        'properties' => [
                            'summary' => [
                                'type' => 'string',
                                'description' => '1-2 short sentences summarizing the email.',
                            ],
                            'score' => [
                                'type' => 'integer',
                                'minimum' => 1,
                                'maximum' => 100,
                                'description' => 'Importance score from 1 (spam/low) to 100 (urgent/high).',
                            ],
                        ],
                        'required' => ['summary', 'score'],
                    ],
                ],
            ]);

        if (! $response->successful()) {
            return $this->handleFailedResponse('gemini', $response);
        }

        return [
            'text' => $this->extractGeminiText($response),
            'error' => false,
            'stop_batch' => false,
        ];
    }

    /**
     * Extract the final text output from the Gemini Interactions REST response.
     */
    protected function extractGeminiText(Response $response): string
    {
        $steps = $response->json('steps', []);

        if (is_array($steps)) {
            for ($i = count($steps) - 1; $i >= 0; $i--) {
                $step = $steps[$i];

                if (($step['type'] ?? '') !== 'model_output' || ! is_array($step['content'] ?? null)) {
                    continue;
                }

                foreach ($step['content'] as $contentItem) {
                    if (($contentItem['type'] ?? '') === 'text' && is_string($contentItem['text'] ?? null)) {
                        return $contentItem['text'];
                    }
                }
            }
        }

        return '';
    }

    /**
     * Call Groq's OpenAI-compatible chat completions endpoint.
     *
     * @return array{text: string, error: bool, stop_batch: bool}
     */
    protected function callGroq(string $prompt): array
    {
        $apiKey = (string) config('mailmind.ai.groq.api_key', '');
        $model = (string) config('mailmind.ai.groq.model', 'llama-3.3-70b-versatile');
        $timeout = (int) config('mailmind.ai.timeout_seconds', 20);

        $response = Http::timeout($timeout)
            ->withToken($apiKey)
            ->post('https://api.groq.com/openai/v1/chat/completions', [
                'model' => $model,
                'response_format' => ['type' => 'json_object'],
                'messages' => [
                    [
                        'role' => 'system',
                        'content' => 'Return only a JSON object with keys "summary" (1-2 lines string) and "score" (integer 1-100).',
                    ],
                    [
                        'role' => 'user',
                        'content' => $prompt,
                    ],
                ],
            ]);

        if (! $response->successful()) {
            return $this->handleFailedResponse('groq', $response);
        }

        return [
            'text' => (string) $response->json('choices.0.message.content', ''),
            'error' => false,
            'stop_batch' => false,
        ];
    }

    /**
     * Log failed AI HTTP responses and stop batching on rate limit or bad API key.
     *
     * @return array{text: string, error: bool, stop_batch: bool}
     */
    protected function handleFailedResponse(string $provider, Response $response): array
    {
        $status = $response->status();
        $errorMessage = (string) ($response->json('error.message')
            ?? $response->json('0.error.message')
            ?? '');

        Log::warning('MailMind AI HTTP error.', [
            'provider' => $provider,
            'status' => $status,
            'reason' => Str::limit($errorMessage, 180, ''),
        ]);

        // Stop hitting the API for the rest of this sync on bad key, bad request, or rate limit.
        $stopBatch = in_array($status, [400, 401, 403, 429], true);

        return [
            'text' => '',
            'error' => true,
            'stop_batch' => $stopBatch,
        ];
    }

    /**
     * Build the prompt sent to the LLM with only the fields needed for triage.
     */
    protected function buildPrompt(string $sender, string $subject, string $cleanBody): string
    {
        return implode("\n", [
            'Summarize the following email in 1-2 short, clear lines and assign an importance score from 1 to 100.',
            'Scoring guide: 70-100 = High (urgent, invoice/payment, deadline, client/work action needed), 40-69 = Medium (useful update, receipt, normal thread), 1-39 = Low (newsletter, promo, social alert, spam).',
            'Return ONLY valid JSON with keys "summary" and "score".',
            '',
            "From: {$sender}",
            "Subject: {$subject}",
            "Body: {$cleanBody}",
        ]);
    }

    /**
     * Strip HTML tags, collapse spaces, and truncate text to save tokens.
     */
    protected function cleanBodyText(string $text, int $maxChars): string
    {
        $plain = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $normalized = trim((string) preg_replace('/\s+/', ' ', $plain));

        return mb_substr($normalized, 0, $maxChars, 'UTF-8');
    }
}
