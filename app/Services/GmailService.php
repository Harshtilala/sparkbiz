<?php

namespace App\Services;

use App\Exceptions\GmailReconnectException;
use App\Models\Email;
use App\Models\GmailAccount;
use App\Models\Reply;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class GmailService
{
    private const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const GMAIL_API_BASE = 'https://gmail.googleapis.com/gmail/v1/users/me';

    /**
     * Allowed sync date range options.
     *
     * @var array<int, string>
     */
    public const ALLOWED_RANGES = ['1', '3', '6', '12', 'all'];

    public function __construct(public AiSummaryService $aiSummaryService) {}

    /**
     * Build the Google OAuth 2.0 consent screen URL.
     * access_type=offline and prompt=consent ensure Google issues a refresh token.
     */
    public function getAuthorizationUrl(string $state): string
    {
        $clientId = (string) config('mailmind.google.client_id', '');
        $clientSecret = (string) config('mailmind.google.client_secret', '');

        if ($clientId === '' || $clientSecret === '') {
            throw new RuntimeException('Google OAuth is not configured. Add GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET to .env.');
        }

        $query = http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => (string) config('mailmind.google.redirect_uri'),
            'response_type' => 'code',
            'scope' => (string) config('mailmind.google.scope'),
            'access_type' => 'offline',
            'prompt' => 'consent',
            'include_granted_scopes' => 'true',
            'state' => $state,
        ]);

        return self::AUTH_URL.'?'.$query;
    }

    /**
     * Exchange the authorization code returned by Google for access + refresh tokens.
     *
     * @return array{access_token: string, refresh_token: ?string, expires_in: int}
     */
    public function exchangeCodeForTokens(string $code): array
    {
        $response = Http::asForm()
            ->timeout(15)
            ->post(self::TOKEN_URL, [
                'code' => $code,
                'client_id' => (string) config('mailmind.google.client_id'),
                'client_secret' => (string) config('mailmind.google.client_secret'),
                'redirect_uri' => (string) config('mailmind.google.redirect_uri'),
                'grant_type' => 'authorization_code',
            ]);

        if (! $response->successful()) {
            Log::warning('Google OAuth code exchange failed.', ['status' => $response->status()]);

            throw new RuntimeException('Failed to connect Gmail. Please try again.');
        }

        $accessToken = (string) $response->json('access_token', '');

        if ($accessToken === '') {
            throw new RuntimeException('Google did not return an access token.');
        }

        $refreshToken = $response->json('refresh_token');

        return [
            'access_token' => $accessToken,
            'refresh_token' => is_string($refreshToken) && $refreshToken !== '' ? $refreshToken : null,
            'expires_in' => max(60, (int) $response->json('expires_in', 3600)),
        ];
    }

    /**
     * Fetch the connected Gmail email address using the Gmail profile endpoint.
     */
    public function getProfileEmail(string $accessToken): ?string
    {
        $response = Http::withToken($accessToken)
            ->timeout(15)
            ->get(self::GMAIL_API_BASE.'/profile');

        if (! $response->successful()) {
            return null;
        }

        $email = $response->json('emailAddress');

        return is_string($email) && $email !== '' ? $email : null;
    }

    /**
     * Return a valid access token, refreshing it automatically when expired.
     * Marks the account as needs_reconnect if the refresh token is missing or revoked.
     */
    public function getValidAccessToken(GmailAccount $account): string
    {
        if (! $account->needs_reconnect && ! $account->isAccessTokenExpired()) {
            return (string) $account->access_token;
        }

        if (! $account->refresh_token) {
            $this->markNeedsReconnect($account);

            throw new GmailReconnectException;
        }

        $response = Http::asForm()
            ->timeout(15)
            ->post(self::TOKEN_URL, [
                'client_id' => (string) config('mailmind.google.client_id'),
                'client_secret' => (string) config('mailmind.google.client_secret'),
                'refresh_token' => (string) $account->refresh_token,
                'grant_type' => 'refresh_token',
            ]);

        if (! $response->successful()) {
            $error = (string) $response->json('error', '');
            Log::warning('Google token refresh failed.', ['status' => $response->status(), 'error' => $error]);

            if (in_array($response->status(), [400, 401], true) || $error === 'invalid_grant') {
                $this->markNeedsReconnect($account);

                throw new GmailReconnectException;
            }

            throw new RuntimeException('Temporary error refreshing Gmail access. Please try again.');
        }

        $newAccessToken = (string) $response->json('access_token', '');

        if ($newAccessToken === '') {
            $this->markNeedsReconnect($account);

            throw new GmailReconnectException;
        }

        $expiresIn = max(60, (int) $response->json('expires_in', 3600));
        $newRefreshToken = $response->json('refresh_token');

        $account->forceFill([
            'access_token' => $newAccessToken,
            'refresh_token' => is_string($newRefreshToken) && $newRefreshToken !== ''
                ? $newRefreshToken
                : $account->refresh_token,
            'token_expires_at' => now()->addSeconds($expiresIn),
            'needs_reconnect' => false,
        ])->save();

        return $newAccessToken;
    }

    /**
     * Sync up to 200 emails for the user within the selected date range.
     * Prevents duplicates, caps work per click, and summarizes only the newest new mails.
     *
     * @return array{synced: int, duplicates: int, ai_analyzed: int, ai_fallback: int, has_more: bool, range: string}
     */
    public function syncEmails(User $user, string $range, bool $loadMore = false): array
    {
        if (! in_array($range, self::ALLOWED_RANGES, true)) {
            $range = '1';
        }

        $account = $user->gmailAccount;

        if (! $account) {
            throw new GmailReconnectException('Please connect your Gmail account first.');
        }

        $accessToken = $this->getValidAccessToken($account);
        $maxMails = max(1, min(200, (int) config('mailmind.sync_max_mails', 200)));

        $queryParams = [
            'maxResults' => $maxMails,
            'includeSpamTrash' => 'true',
            'q' => $this->buildGmailQuery($range),
        ];

        // If the user clicked "Load next 200", continue from the saved page token.
        if ($loadMore && $account->last_sync_range === $range && $account->last_next_page_token) {
            $queryParams['pageToken'] = $account->last_next_page_token;
        }

        $listResponse = Http::withToken($accessToken)
            ->timeout(20)
            ->get(self::GMAIL_API_BASE.'/messages', $queryParams);

        if ($listResponse->status() === 401) {
            $this->markNeedsReconnect($account);

            throw new GmailReconnectException;
        }

        if (! $listResponse->successful()) {
            Log::warning('Gmail messages.list failed.', ['status' => $listResponse->status()]);

            throw new RuntimeException('Could not fetch emails from Gmail. Please try again.');
        }

        $messages = $listResponse->json('messages', []);
        $nextPageToken = $listResponse->json('nextPageToken');
        $hasMore = is_string($nextPageToken) && $nextPageToken !== '';

        $messageIds = [];
        if (is_array($messages)) {
            foreach ($messages as $message) {
                if (is_string($message['id'] ?? null)) {
                    $messageIds[] = $message['id'];
                }
            }
        }

        $messageIds = array_values(array_unique($messageIds));

        // Skip any message IDs already saved for this user (prevents duplicate API calls and rows).
        $existingIds = $messageIds === []
            ? []
            : $user->emails()
                ->whereIn('gmail_message_id', $messageIds)
                ->pluck('gmail_message_id')
                ->all();

        $existingLookup = array_flip($existingIds);
        $newIds = array_values(array_filter(
            $messageIds,
            static fn (string $id): bool => ! isset($existingLookup[$id])
        ));

        $duplicates = count($messageIds) - count($newIds);
        $createdEmails = [];
        $retryIds = [];
        $failedFetch = 0;

        // Fetch full details in gentle batches of 3 to avoid Gmail 403 per-second rate limits.
        foreach (array_chunk($newIds, 3) as $batchIndex => $batch) {
            if ($batchIndex > 0) {
                usleep(150_000);
            }

            $responses = Http::pool(function (Pool $pool) use ($batch, $accessToken): array {
                $requests = [];
                foreach ($batch as $messageId) {
                    $requests[$messageId] = $pool->as($messageId)
                        ->withToken($accessToken)
                        ->connectTimeout(8)
                        ->timeout(20)
                        ->get(self::GMAIL_API_BASE.'/messages/'.urlencode($messageId), [
                            'format' => 'full',
                        ]);
                }

                return $requests;
            });

            foreach ($batch as $messageId) {
                $response = $responses[$messageId] ?? null;

                if (! $response instanceof Response) {
                    $retryIds[] = $messageId;

                    continue;
                }

                if ($response->status() === 401) {
                    $this->markNeedsReconnect($account);

                    throw new GmailReconnectException;
                }

                if (in_array($response->status(), [403, 429, 500, 502, 503], true)) {
                    $retryIds[] = $messageId;

                    continue;
                }

                if (! $response->successful()) {
                    $failedFetch++;
                    Log::warning('Gmail messages.get failed.', [
                        'message_id' => $messageId,
                        'status' => $response->status(),
                    ]);

                    continue;
                }

                $email = $this->saveFetchedMessage($user, $response->json());
                if ($email === null) {
                    continue;
                }

                if ($email->wasRecentlyCreated) {
                    $createdEmails[] = $email;
                } else {
                    $duplicates++;
                }
            }
        }

        // Retry rate-limited messages (403/429/5xx) sequentially with backoff so we get all 200.
        foreach ($retryIds as $messageId) {
            $fetched = $this->fetchSingleMessageWithRetry($account, $accessToken, $messageId);

            if ($fetched === null) {
                $failedFetch++;

                continue;
            }

            $email = $this->saveFetchedMessage($user, $fetched);
            if ($email === null) {
                continue;
            }

            if ($email->wasRecentlyCreated) {
                $createdEmails[] = $email;
            } else {
                $duplicates++;
            }
        }

        // Summarize ONLY the newest newly-synced emails in ONE single AI batch request.
        $aiStats = $this->summarizeNewestEmails($createdEmails);

        $account->forceFill([
            'last_synced_at' => now(),
            'last_sync_range' => $range,
            'last_next_page_token' => $hasMore ? $nextPageToken : null,
            'has_more_mails' => $hasMore,
            'last_sync_count' => count($createdEmails),
        ])->save();

        return [
            'synced' => count($createdEmails),
            'duplicates' => $duplicates,
            'failed_fetch' => $failedFetch,
            'ai_analyzed' => $aiStats['analyzed'],
            'ai_fallback' => $aiStats['fallback'],
            'has_more' => $hasMore,
            'range' => $range,
        ];
    }

    /**
     * Retry a single Gmail message fetch sequentially with short backoff on 403/429/5xx.
     *
     * @return array<string, mixed>|null
     */
    protected function fetchSingleMessageWithRetry(GmailAccount $account, string $accessToken, string $messageId): ?array
    {
        $delaysMicros = [500_000, 1_200_000];

        foreach ($delaysMicros as $delay) {
            usleep($delay);

            $response = Http::withToken($accessToken)
                ->connectTimeout(8)
                ->timeout(20)
                ->get(self::GMAIL_API_BASE.'/messages/'.urlencode($messageId), [
                    'format' => 'full',
                ]);

            if ($response->status() === 401) {
                $this->markNeedsReconnect($account);

                throw new GmailReconnectException;
            }

            if ($response->successful()) {
                return $response->json();
            }

            if (! in_array($response->status(), [403, 429, 500, 502, 503], true)) {
                Log::warning('Gmail messages.get retry failed.', [
                    'message_id' => $messageId,
                    'status' => $response->status(),
                ]);

                return null;
            }
        }

        Log::warning('Gmail messages.get failed after retries.', [
            'message_id' => $messageId,
        ]);

        return null;
    }

    /**
     * Parse and store a fetched Gmail message without creating duplicates.
     *
     * @param  array<string, mixed>|null  $payload
     */
    protected function saveFetchedMessage(User $user, ?array $payload): ?Email
    {
        $parsed = $this->parseMessagePayload($payload);

        if ($parsed === null) {
            return null;
        }

        return Email::query()->firstOrCreate(
            [
                'user_id' => $user->id,
                'gmail_message_id' => $parsed['gmail_message_id'],
            ],
            array_merge($parsed, [
                'user_id' => $user->id,
                'ai_summary' => $parsed['snippet'] !== ''
                    ? $parsed['snippet']
                    : 'Open the email to read its contents.',
                'ai_score' => 50,
                'priority' => Email::priorityFromScore(50),
                'ai_status' => 'skipped',
            ])
        );
    }

    /**
     * Move a single message to Gmail Trash.
     * Returns "trashed" or "not_found" (already removed on Gmail side).
     */
    public function trashMessage(GmailAccount $account, string $gmailMessageId): string
    {
        $accessToken = $this->getValidAccessToken($account);

        $response = Http::withToken($accessToken)
            ->timeout(15)
            ->post(self::GMAIL_API_BASE.'/messages/'.urlencode($gmailMessageId).'/trash');

        if ($response->status() === 401) {
            $this->markNeedsReconnect($account);

            throw new GmailReconnectException;
        }

        if ($response->status() === 404) {
            return 'not_found';
        }

        if (! $response->successful()) {
            Log::warning('Gmail trash failed.', [
                'message_id' => $gmailMessageId,
                'status' => $response->status(),
            ]);

            throw new RuntimeException('Gmail API returned HTTP '.$response->status().' while moving message to Trash.');
        }

        return 'trashed';
    }

    /**
     * Send a reply to an existing email in the same Gmail thread using
     * In-Reply-To and References headers, save it to replies, and mark the email replied.
     */
    public function sendReply(User $user, Email $email, string $replyBody): Reply
    {
        $account = $user->gmailAccount;

        if (! $account) {
            throw new GmailReconnectException('Please connect Gmail before sending replies.');
        }

        $toEmail = $this->sanitizeHeaderValue((string) $email->sender_email);

        if ($toEmail === '' || ! filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Cannot reply because the original email has no valid sender email address.');
        }

        $accessToken = $this->getValidAccessToken($account);
        $threadHeaders = $this->resolveThreadHeaders($account, $accessToken, $email);

        $replySubject = $this->buildReplySubject($email->subject);
        $fromEmail = $this->sanitizeHeaderValue((string) ($account->google_email ?: $user->email));
        $inReplyTo = $threadHeaders['message_id'];
        $references = $threadHeaders['references'];

        $rawHeaders = [
            "From: {$fromEmail}",
            "To: {$toEmail}",
            'Subject: '.$this->encodeMimeHeader($replySubject),
            "In-Reply-To: {$inReplyTo}",
            "References: {$references}",
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
        ];

        $rawMessage = implode("\r\n", $rawHeaders)."\r\n\r\n".chunk_split(base64_encode($replyBody));
        $encodedRaw = rtrim(strtr(base64_encode($rawMessage), '+/', '-_'), '=');

        $payload = ['raw' => $encodedRaw];

        if ($email->gmail_thread_id) {
            $payload['threadId'] = $email->gmail_thread_id;
        }

        $response = Http::withToken($accessToken)
            ->connectTimeout(8)
            ->timeout(20)
            ->post(self::GMAIL_API_BASE.'/messages/send', $payload);

        if ($response->status() === 401) {
            $this->markNeedsReconnect($account);

            throw new GmailReconnectException;
        }

        if (! $response->successful()) {
            Log::warning('Gmail messages.send failed.', [
                'email_id' => $email->id,
                'status' => $response->status(),
            ]);

            throw new RuntimeException('Gmail API could not send the reply (HTTP '.$response->status().').');
        }

        $sentMessageId = $response->json('id');
        $sentThreadId = $response->json('threadId') ?? $email->gmail_thread_id;

        $reply = Reply::query()->create([
            'user_id' => $user->id,
            'email_id' => $email->id,
            'to_email' => $toEmail,
            'subject' => mb_substr($replySubject, 0, 490, 'UTF-8'),
            'body' => $replyBody,
            'gmail_message_id' => is_string($sentMessageId) ? $sentMessageId : null,
            'gmail_thread_id' => is_string($sentThreadId) ? $sentThreadId : null,
            'sent_at' => now(),
        ]);

        $email->forceFill([
            'is_replied' => true,
        ])->save();

        return $reply;
    }

    /**
     * Resolve the original Message-ID and References headers needed for Gmail threading.
     *
     * @return array{message_id: string, references: string}
     */
    protected function resolveThreadHeaders(GmailAccount $account, string $accessToken, Email $email): array
    {
        $messageId = $this->sanitizeHeaderValue((string) $email->internet_message_id);
        $references = '';

        if ($messageId === '') {
            $response = Http::withToken($accessToken)
                ->connectTimeout(8)
                ->timeout(15)
                ->get(self::GMAIL_API_BASE.'/messages/'.urlencode($email->gmail_message_id), [
                    'format' => 'metadata',
                    'metadataHeaders' => ['Message-ID', 'References'],
                ]);

            if ($response->status() === 401) {
                $this->markNeedsReconnect($account);

                throw new GmailReconnectException;
            }

            if ($response->successful()) {
                $headers = $this->indexHeaders($response->json('payload.headers', []));
                $messageId = $this->sanitizeHeaderValue($headers['message-id'] ?? '');
                $references = $this->sanitizeHeaderValue($headers['references'] ?? '');

                if ($messageId !== '') {
                    $email->forceFill(['internet_message_id' => mb_substr($messageId, 0, 490, 'UTF-8')])->save();
                }
            }
        }

        if ($messageId === '') {
            $messageId = "<{$email->gmail_message_id}@mail.gmail.com>";
        }

        $combinedReferences = trim($references !== '' ? "{$references} {$messageId}" : $messageId);

        return [
            'message_id' => $messageId,
            'references' => $combinedReferences,
        ];
    }

    /**
     * Strip CR/LF characters from email headers to prevent header injection.
     */
    protected function sanitizeHeaderValue(string $value): string
    {
        return trim((string) preg_replace('/[\r\n]+/', ' ', $value));
    }

    /**
     * Ensure reply subject starts with "Re:" without duplicating it.
     */
    protected function buildReplySubject(string $originalSubject): string
    {
        $clean = $this->sanitizeHeaderValue($originalSubject);

        if ($clean === '') {
            return 'Re: (No subject)';
        }

        return preg_match('/^re:/i', $clean) === 1 ? $clean : "Re: {$clean}";
    }

    /**
     * Encode UTF-8 subject lines safely using RFC 2047 Base64 encoding when needed.
     */
    protected function encodeMimeHeader(string $value): string
    {
        if (preg_match('/[^\x20-\x7e]/', $value) === 1) {
            return '=?UTF-8?B?'.base64_encode($value).'?=';
        }

        return $value;
    }

    /**
     * Analyze a single opened email with AI and save the updated summary and score.
     *
     * @return array{summary: string, score: int, priority: string, status: string}
     */
    public function analyzeSingleEmail(Email $email): array
    {
        $bodyForAi = $email->body_text ?: ($email->body_html ?: (string) $email->snippet);

        $result = $this->aiSummaryService->summarize(
            sender: (string) ($email->sender_raw ?: $email->sender_email ?: 'Unknown'),
            subject: $email->subject,
            plainBody: $bodyForAi,
        );

        $email->forceFill([
            'ai_summary' => $result['summary'],
            'ai_score' => $result['score'],
            'priority' => $result['priority'],
            'ai_status' => $result['status'],
        ])->save();

        return [
            'summary' => $result['summary'],
            'score' => $result['score'],
            'priority' => $result['priority'],
            'status' => $result['status'],
        ];
    }

    /**
     * Ask AI to draft a reply (or polish the user's draft) for an opened email.
     *
     * @return array{reply: string, error: bool, message: string}
     */
    public function generateReplyForEmail(Email $email, ?string $draft = null): array
    {
        $bodyForAi = $email->body_text ?: ($email->body_html ?: (string) $email->snippet);

        return $this->aiSummaryService->generateReply(
            sender: (string) ($email->sender_raw ?: $email->sender_email ?: 'Unknown'),
            subject: $email->subject,
            plainBody: $bodyForAi,
            draft: $draft,
        );
    }

    /**
     * Summarize only the newest N emails created during this sync.
     * Stops calling the AI API immediately if a rate limit or key error happens.
     *
     * @param  array<int, Email>  $createdEmails
     * @return array{analyzed: int, fallback: int}
     */
    protected function summarizeNewestEmails(array $createdEmails): array
    {
        if ($createdEmails === []) {
            return ['analyzed' => 0, 'fallback' => 0];
        }

        // Sort newest-first by received_at timestamp.
        usort($createdEmails, static function (Email $a, Email $b): int {
            $timeA = $a->received_at?->getTimestamp() ?? 0;
            $timeB = $b->received_at?->getTimestamp() ?? 0;

            return $timeB <=> $timeA;
        });

        $limit = max(0, (int) config('mailmind.ai.max_emails_per_sync', 15));
        $targets = array_slice($createdEmails, 0, $limit);

        if ($targets === []) {
            return ['analyzed' => 0, 'fallback' => 0];
        }

        $batchInput = [];
        foreach ($targets as $email) {
            $batchInput[] = [
                'id' => $email->id,
                'sender' => (string) ($email->sender_raw ?: $email->sender_email ?: 'Unknown'),
                'subject' => $email->subject,
                'body' => $email->body_text ?: ($email->body_html ?: (string) $email->snippet),
            ];
        }

        // Send all target emails in ONE single AI request to stay under Free Tier RPM limits.
        $results = $this->aiSummaryService->summarizeBatch($batchInput);

        $analyzed = 0;
        $fallback = 0;

        foreach ($targets as $email) {
            $result = $results[$email->id] ?? null;

            if ($result === null) {
                $bodyForAi = $email->body_text ?: ($email->body_html ?: (string) $email->snippet);
                $fb = $this->aiSummaryService->fallbackResult($bodyForAi, status: 'fallback');
                $result = [
                    'summary' => $fb['summary'],
                    'score' => $fb['score'],
                    'priority' => $fb['priority'],
                    'status' => 'fallback',
                ];
            }

            $email->forceFill([
                'ai_summary' => $result['summary'],
                'ai_score' => $result['score'],
                'priority' => $result['priority'],
                'ai_status' => $result['status'],
            ])->save();

            if ($result['status'] === 'done') {
                $analyzed++;
            } else {
                $fallback++;
            }
        }

        return [
            'analyzed' => $analyzed,
            'fallback' => $fallback,
        ];
    }

    /**
     * Build the Gmail search query for a chosen date range.
     * Excludes already-trashed messages and drafts.
     */
    protected function buildGmailQuery(string $range): string
    {
        $parts = ['-in:trash', '-in:drafts'];

        if (in_array($range, ['1', '3', '6', '12'], true)) {
            $afterDate = now()->subMonths((int) $range)->format('Y/m/d');
            $parts[] = "after:{$afterDate}";
        }

        return implode(' ', $parts);
    }

    /**
     * Extract database fields from a full Gmail message JSON payload.
     *
     * @param  array<string, mixed>|null  $data
     * @return array<string, mixed>|null
     */
    protected function parseMessagePayload(?array $data): ?array
    {
        if (! is_array($data) || ! is_string($data['id'] ?? null)) {
            return null;
        }

        $labelIds = is_array($data['labelIds'] ?? null) ? array_values($data['labelIds']) : [];
        $payload = is_array($data['payload'] ?? null) ? $data['payload'] : [];
        $headers = $this->indexHeaders($payload['headers'] ?? []);

        $fromRaw = $this->decodeHeader($headers['from'] ?? '');
        $sender = $this->parseFromHeader($fromRaw);
        $subject = $this->decodeHeader($headers['subject'] ?? '');
        $subject = $subject !== '' ? mb_substr($subject, 0, 490, 'UTF-8') : '(No subject)';

        $bodies = ['text' => '', 'html' => ''];
        $this->extractBodies($payload, $bodies);

        $snippet = html_entity_decode((string) ($data['snippet'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $snippet = trim((string) preg_replace('/\s+/', ' ', $snippet));

        return [
            'gmail_message_id' => $data['id'],
            'gmail_thread_id' => is_string($data['threadId'] ?? null) ? $data['threadId'] : null,
            'internet_message_id' => ($msgId = $this->decodeHeader($headers['message-id'] ?? '')) !== ''
                ? mb_substr($msgId, 0, 490, 'UTF-8')
                : null,
            'sender_name' => $sender['name'],
            'sender_email' => $sender['email'],
            'sender_raw' => $fromRaw !== '' ? mb_substr($fromRaw, 0, 490, 'UTF-8') : null,
            'subject' => $subject,
            'snippet' => $snippet,
            'body_text' => $bodies['text'] !== '' ? $bodies['text'] : null,
            'body_html' => $bodies['html'] !== '' ? $bodies['html'] : null,
            'category' => $this->mapCategory($labelIds),
            'label_ids' => $labelIds,
            'is_replied' => false,
            'received_at' => $this->parseReceivedAt($data['internalDate'] ?? null, $headers['date'] ?? null),
        ];
    }

    /**
     * Convert Gmail header list into a lowercase key => value map.
     *
     * @return array<string, string>
     */
    protected function indexHeaders(mixed $headers): array
    {
        $map = [];

        if (! is_array($headers)) {
            return $map;
        }

        foreach ($headers as $header) {
            $name = strtolower((string) ($header['name'] ?? ''));
            $value = (string) ($header['value'] ?? '');

            if ($name !== '' && ! isset($map[$name])) {
                $map[$name] = $value;
            }
        }

        return $map;
    }

    /**
     * Recursively extract text/plain and text/html parts from a Gmail MIME payload.
     *
     * @param  array<string, mixed>  $part
     * @param  array{text: string, html: string}  $bodies
     */
    protected function extractBodies(array $part, array &$bodies): void
    {
        $mimeType = strtolower((string) ($part['mimeType'] ?? ''));
        $bodyData = $part['body']['data'] ?? null;

        if (is_string($bodyData) && $bodyData !== '') {
            $decoded = $this->decodeBase64Url($bodyData);

            if ($mimeType === 'text/plain' && $bodies['text'] === '') {
                $bodies['text'] = $decoded;
            } elseif ($mimeType === 'text/html' && $bodies['html'] === '') {
                $bodies['html'] = $decoded;
            }
        }

        $subParts = $part['parts'] ?? null;

        if (is_array($subParts)) {
            foreach ($subParts as $subPart) {
                if (is_array($subPart)) {
                    $this->extractBodies($subPart, $bodies);
                }
            }
        }
    }

    /**
     * Gmail returns body content encoded as URL-safe Base64.
     */
    protected function decodeBase64Url(string $data): string
    {
        $base64 = strtr($data, '-_', '+/');
        $padding = strlen($base64) % 4;

        if ($padding > 0) {
            $base64 .= str_repeat('=', 4 - $padding);
        }

        $decoded = base64_decode($base64, true);

        return $decoded !== false ? $decoded : '';
    }

    /**
     * Map Gmail labelIds into one clean MailMind category.
     *
     * @param  array<int, string>  $labelIds
     */
    protected function mapCategory(array $labelIds): string
    {
        if (in_array('SPAM', $labelIds, true)) {
            return 'spam';
        }

        if (in_array('CATEGORY_PROMOTIONS', $labelIds, true)) {
            return 'promotions';
        }

        if (in_array('CATEGORY_SOCIAL', $labelIds, true)) {
            return 'social';
        }

        if (in_array('CATEGORY_UPDATES', $labelIds, true)) {
            return 'updates';
        }

        if (in_array('CATEGORY_FORUMS', $labelIds, true)) {
            return 'forums';
        }

        return 'primary';
    }

    /**
     * Split a "From" header like 'Rahul Patel <rahul@example.com>' into name and email.
     *
     * @return array{name: ?string, email: ?string}
     */
    protected function parseFromHeader(string $from): array
    {
        $from = trim($from);

        if ($from === '') {
            return ['name' => null, 'email' => null];
        }

        if (preg_match('/^(.*)<([^>]+)>$/', $from, $matches) === 1) {
            $name = trim($matches[1], " \t\n\r\0\x0B\"'");
            $email = trim($matches[2]);

            return [
                'name' => $name !== '' ? mb_substr($name, 0, 200, 'UTF-8') : null,
                'email' => $email !== '' ? mb_substr($email, 0, 200, 'UTF-8') : null,
            ];
        }

        if (filter_var($from, FILTER_VALIDATE_EMAIL)) {
            return ['name' => null, 'email' => $from];
        }

        return ['name' => mb_substr($from, 0, 200, 'UTF-8'), 'email' => null];
    }

    /**
     * Decode RFC 2047 MIME-encoded email headers safely (e.g. UTF-8 subjects).
     */
    protected function decodeHeader(string $value): string
    {
        $trimmed = trim($value);

        if ($trimmed === '') {
            return '';
        }

        if (str_contains($trimmed, '=?') && function_exists('mb_decode_mimeheader')) {
            return trim(mb_decode_mimeheader($trimmed));
        }

        return $trimmed;
    }

    /**
     * Parse Gmail's internalDate (milliseconds since epoch) with fallback to Date header.
     */
    protected function parseReceivedAt(mixed $internalDate, ?string $dateHeader): Carbon
    {
        if (is_numeric($internalDate)) {
            $seconds = (int) floor(((float) $internalDate) / 1000);

            return Carbon::createFromTimestamp($seconds);
        }

        if ($dateHeader) {
            try {
                return Carbon::parse($dateHeader);
            } catch (\Throwable) {
                // Fall back to current time if header date is malformed.
            }
        }

        return now();
    }

    /**
     * Flag the account so the UI displays a "Reconnect Gmail" button.
     */
    protected function markNeedsReconnect(GmailAccount $account): void
    {
        $account->forceFill([
            'access_token' => null,
            'needs_reconnect' => true,
        ])->save();
    }
}
