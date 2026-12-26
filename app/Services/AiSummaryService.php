<?php

namespace App\Services;

use App\Models\Email;
use Illuminate\Http\Client\ConnectionException;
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
     * Summarize multiple emails in ONE single AI request (saves Free Tier RPM quota).
     * Never throws: on API error, rate limit, or bad JSON twice, every email gets a safe fallback.
     *
     * @param  array<int, array{id: int, sender: string, subject: string, body: string}>  $items
     * @return array<int, array{summary: string, score: int, priority: string, status: string}>
     */
    public function summarizeBatch(array $items): array
    {
        if ($items === []) {
            return [];
        }

        $provider = (string) config('mailmind.ai.provider', 'gemini');
        $perItemMaxChars = min(600, max(200, (int) config('mailmind.ai.max_body_chars', 2000)));

        $fallbacks = [];
        $compactItems = [];

        foreach ($items as $item) {
            $id = (int) $item['id'];
            $cleanBody = $this->cleanBodyText($item['body'], $perItemMaxChars);
            $fallback = $this->fallbackResult($cleanBody);
            $fallbacks[$id] = [
                'summary' => $fallback['summary'],
                'score' => $fallback['score'],
                'priority' => $fallback['priority'],
                'status' => 'fallback',
            ];
            $compactItems[] = [
                'id' => $id,
                'from' => Str::limit($item['sender'], 80, ''),
                'subject' => Str::limit($item['subject'], 140, ''),
                'body' => $cleanBody,
            ];
        }

        if (! $this->hasApiKey($provider)) {
            return $fallbacks;
        }

        $basePrompt = $this->buildBatchPrompt($compactItems);

        // Attempt 1 + 1 retry if the model returns invalid JSON.
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $prompt = $attempt === 1
                ? $basePrompt
                : $basePrompt."\n\nIMPORTANT: Return ONLY a valid JSON array. Every item must have integer \"id\", non-empty string \"summary\", and integer \"score\" (1 to 100).";

            $callResult = $this->callProvider($provider, $prompt, isBatch: true);

            if ($callResult['error']) {
                return $fallbacks;
            }

            $parsedMap = $this->parseBatchJson($callResult['text']);

            if ($parsedMap !== []) {
                $results = $fallbacks;
                foreach ($parsedMap as $id => $entry) {
                    if (! isset($results[$id])) {
                        continue;
                    }
                    $results[$id] = [
                        'summary' => $entry['summary'],
                        'score' => $entry['score'],
                        'priority' => Email::priorityFromScore($entry['score']),
                        'status' => 'done',
                    ];
                }

                return $results;
            }

            Log::warning('MailMind AI returned invalid batch JSON.', [
                'provider' => $provider,
                'attempt' => $attempt,
            ]);
        }

        return $fallbacks;
    }

    /**
     * Parse a JSON array returned by batch summarization into [id => ['summary', 'score']].
     *
     * @return array<int, array{summary: string, score: int}>
     */
    public function parseBatchJson(string $rawText): array
    {
        $trimmed = trim($rawText);

        if (str_starts_with($trimmed, '```')) {
            $trimmed = (string) preg_replace('/^```(?:json)?\s*/i', '', $trimmed);
            $trimmed = (string) preg_replace('/\s*```$/', '', $trimmed);
            $trimmed = trim($trimmed);
        }

        $decoded = json_decode($trimmed, true);

        if (! is_array($decoded)) {
            return [];
        }

        // Support {"items": [...]} wrapper in case a provider wraps arrays in an object.
        if (isset($decoded['items']) && is_array($decoded['items'])) {
            $decoded = $decoded['items'];
        }

        $results = [];

        foreach ($decoded as $row) {
            if (! is_array($row)) {
                continue;
            }

            $id = $row['id'] ?? null;
            $summary = $row['summary'] ?? null;
            $score = $row['score'] ?? null;

            if (! is_numeric($id) || ! is_string($summary) || trim($summary) === '' || ! is_numeric($score)) {
                continue;
            }

            $results[(int) $id] = [
                'summary' => Str::limit(trim(preg_replace('/\s+/', ' ', $summary) ?? $summary), 280, '...'),
                'score' => max(1, min(100, (int) round((float) $score))),
            ];
        }

        return $results;
    }

    /**
     * Generate a new reply or improve the user's draft using the configured AI provider.
     * Never throws: returns an error flag and message if the AI provider is unavailable.
     *
     * @return array{reply: string, error: bool, message: string}
     */
    public function generateReply(string $sender, string $subject, string $plainBody, ?string $draft = null): array
    {
        $provider = (string) config('mailmind.ai.provider', 'gemini');
        $maxChars = (int) config('mailmind.ai.max_body_chars', 2000);
        $cleanBody = $this->cleanBodyText($plainBody, $maxChars);
        $cleanDraft = trim((string) $draft);

        if (! $this->hasApiKey($provider)) {
            return [
                'reply' => '',
                'error' => true,
                'message' => 'AI API key is not configured in .env.',
            ];
        }

        $prompt = $cleanDraft !== ''
            ? implode("\n", [
                'Improve and polish the user draft reply below so it is polite, clear, concise, and ready to send.',
                'Return ONLY the reply email body text (no Subject line, no markdown code blocks).',
                '',
                "Original From: {$sender}",
                "Original Subject: {$subject}",
                "Original Email: {$cleanBody}",
                '',
                "User Draft:\n{$cleanDraft}",
            ])
            : implode("\n", [
                'Write a polite, clear, concise reply to the email below.',
                'Return ONLY the reply email body text (no Subject line, no markdown code blocks).',
                '',
                "From: {$sender}",
                "Subject: {$subject}",
                "Email Body: {$cleanBody}",
            ]);

        $callResult = $this->callProvider($provider, $prompt, isBatch: false, jsonMode: false);

        // Retry once on transient network/SSL hiccup before reporting failure.
        if ($callResult['error'] && ! $callResult['stop_batch']) {
            usleep(400_000);
            $callResult = $this->callProvider($provider, $prompt, isBatch: false, jsonMode: false);
        }

        if ($callResult['error'] || trim($callResult['text']) === '') {
            return [
                'reply' => '',
                'error' => true,
                'message' => 'Could not generate reply right now. Please try again or type your reply manually.',
            ];
        }

        return [
            'reply' => trim($callResult['text']),
            'error' => false,
            'message' => $cleanDraft !== '' ? 'Draft improved with AI.' : 'Reply generated with AI.',
        ];
    }

    /**
     * Dispatch request to the configured LLM provider.
     *
     * @return array{text: string, error: bool, stop_batch: bool}
     */
    protected function callProvider(string $provider, string $prompt, bool $isBatch = false, bool $jsonMode = true): array
    {
        try {
            if ($provider === 'groq') {
                return $this->callGroq($prompt, $isBatch, $jsonMode);
            }

            return $this->callGemini($prompt, $isBatch, $jsonMode);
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
     * Call Google Gemini via the Interactions REST API.
     * Automatically falls back to generateContent if Interactions returns 503 or times out.
     *
     * @return array{text: string, error: bool, stop_batch: bool}
     */
    protected function callGemini(string $prompt, bool $isBatch = false, bool $jsonMode = true): array
    {
        $apiKey = (string) config('mailmind.ai.gemini.api_key', '');
        $model = (string) config('mailmind.ai.gemini.model', 'gemini-3.5-flash-lite');
        $timeout = (int) config('mailmind.ai.timeout_seconds', 25);

        $interactionsPayload = [
            'model' => $model,
            'input' => $prompt,
        ];

        if ($jsonMode) {
            $itemSchema = [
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
            ];

            if ($isBatch) {
                $itemSchema['properties']['id'] = ['type' => 'integer'];
                $itemSchema['required'][] = 'id';
            }

            $interactionsPayload['response_format'] = [
                'type' => 'text',
                'mime_type' => 'application/json',
                'schema' => $isBatch ? ['type' => 'array', 'items' => $itemSchema] : $itemSchema,
            ];
        }

        try {
            $response = Http::connectTimeout(12)
                ->timeout($timeout)
                ->withOptions(['version' => 1.1])
                ->withHeaders([
                    'x-goog-api-key' => $apiKey,
                    'Content-Type' => 'application/json',
                ])
                ->post('https://generativelanguage.googleapis.com/v1beta/interactions', $interactionsPayload);

            if ($response->successful()) {
                return [
                    'text' => $this->extractGeminiText($response),
                    'error' => false,
                    'stop_batch' => false,
                ];
            }

            // If Interactions endpoint is overloaded (503/500), try generateContent once.
            if (! in_array($response->status(), [500, 502, 503, 504], true)) {
                return $this->handleFailedResponse('gemini', $response);
            }
        } catch (Throwable $e) {
            Log::warning('MailMind Gemini Interactions timeout/exception, trying generateContent fallback.', [
                'model' => $model,
                'message' => $e->getMessage(),
            ]);
        }

        $generatePayload = [
            'contents' => [
                ['parts' => [['text' => $prompt]]],
            ],
        ];

        if ($jsonMode) {
            $generatePayload['generationConfig'] = [
                'responseMimeType' => 'application/json',
            ];
        }

        $fallbackResponse = Http::connectTimeout(12)
            ->timeout($timeout)
            ->withOptions(['version' => 1.1])
            ->retry(2, 350, fn (\Exception $e): bool => $e instanceof ConnectionException, throw: false)
            ->withHeaders([
                'x-goog-api-key' => $apiKey,
                'Content-Type' => 'application/json',
            ])
            ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent", $generatePayload);

        if (! $fallbackResponse->successful()) {
            return $this->handleFailedResponse('gemini', $fallbackResponse);
        }

        return [
            'text' => $this->extractGeminiText($fallbackResponse),
            'error' => false,
            'stop_batch' => false,
        ];
    }

    /**
     * Extract text output from either Interactions API ("steps") or generateContent ("candidates").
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

        return (string) $response->json('candidates.0.content.parts.0.text', '');
    }

    /**
     * Call Groq's OpenAI-compatible chat completions endpoint.
     *
     * @return array{text: string, error: bool, stop_batch: bool}
     */
    protected function callGroq(string $prompt, bool $isBatch = false, bool $jsonMode = true): array
    {
        $apiKey = (string) config('mailmind.ai.groq.api_key', '');
        $model = (string) config('mailmind.ai.groq.model', 'llama-3.3-70b-versatile');
        $timeout = (int) config('mailmind.ai.timeout_seconds', 25);

        $systemMessage = 'You are a helpful email assistant.';
        $payload = [
            'model' => $model,
            'messages' => [],
        ];

        if ($jsonMode) {
            $systemMessage = $isBatch
                ? 'Return only a JSON object {"items": [{"id": number, "summary": "1-2 line summary", "score": 1-100}, ...]}.'
                : 'Return only a JSON object with keys "summary" (1-2 lines string) and "score" (integer 1-100).';
            $payload['response_format'] = ['type' => 'json_object'];
        }

        $payload['messages'] = [
            ['role' => 'system', 'content' => $systemMessage],
            ['role' => 'user', 'content' => $prompt],
        ];

        $response = Http::connectTimeout(8)
            ->timeout($timeout)
            ->withToken($apiKey)
            ->post('https://api.groq.com/openai/v1/chat/completions', $payload);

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
     * Build the prompt for summarizing multiple emails in one call.
     *
     * @param  array<int, array{id: int, from: string, subject: string, body: string}>  $compactItems
     */
    protected function buildBatchPrompt(array $compactItems): string
    {
        $json = json_encode($compactItems, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return implode("\n", [
            'For EACH email in the JSON list below, write a clear 1-2 line summary and assign an importance score from 1 to 100.',
            'Scoring guide: 70-100 = High (urgent, invoice/payment, deadline, security alert, client/work action needed), 40-69 = Medium (useful update, receipt, order status, normal thread), 1-39 = Low (newsletter, promo, marketing, social alert, spam).',
            'Return ONLY valid JSON array of objects: [{"id": <same id>, "summary": "<1-2 lines>", "score": <1-100>}].',
            '',
            "Emails:\n{$json}",
        ]);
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
