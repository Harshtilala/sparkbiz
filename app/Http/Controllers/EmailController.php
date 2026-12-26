<?php

namespace App\Http\Controllers;

use App\Exceptions\GmailReconnectException;
use App\Models\Email;
use App\Services\GmailService;
use App\Services\HtmlSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

class EmailController extends Controller
{
    /**
     * Allowed pagination sizes for the inbox list.
     *
     * @var array<int, int>
     */
    public const PER_PAGE_OPTIONS = [25, 50, 100, 200];

    public function __construct(
        public GmailService $gmailService,
        public HtmlSanitizer $htmlSanitizer,
    ) {}

    /**
     * Show the email dashboard list.
     * Notice body_text and body_html are NOT selected here — full bodies load only when opened.
     */
    public function index(Request $request): View
    {
        $user = $request->user();
        $tab = (string) $request->query('tab', 'all');
        $sort = (string) $request->query('sort', 'newest');
        $search = trim((string) $request->query('q', ''));
        $perPage = (int) $request->query('per_page', 25);

        if (! array_key_exists($tab, Email::TABS)) {
            $tab = 'all';
        }

        if (! in_array($sort, ['newest', 'priority'], true)) {
            $sort = 'newest';
        }

        if (! in_array($perPage, self::PER_PAGE_OPTIONS, true)) {
            $perPage = 25;
        }

        $query = $user->emails()
            ->select([
                'id',
                'user_id',
                'gmail_message_id',
                'gmail_thread_id',
                'sender_name',
                'sender_email',
                'subject',
                'category',
                'is_replied',
                'received_at',
                'ai_summary',
                'ai_score',
                'priority',
                'ai_status',
            ]);

        if ($tab === 'replied') {
            $query->where('is_replied', true);
        } elseif ($tab !== 'all') {
            $query->where('category', $tab);
        }

        // Security: wrap orWhere clauses inside a nested closure so user_id scoping is never bypassed.
        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(function ($subQuery) use ($like): void {
                $subQuery->where('subject', 'like', $like)
                    ->orWhere('sender_name', 'like', $like)
                    ->orWhere('sender_email', 'like', $like)
                    ->orWhere('ai_summary', 'like', $like);
            });
        }

        if ($sort === 'priority') {
            $query->orderByDesc('ai_score')->orderByDesc('received_at')->orderByDesc('id');
        } else {
            $query->orderByDesc('received_at')->orderByDesc('id');
        }

        $emails = $query->paginate($perPage)->withQueryString();

        // Tab counts scoped strictly to this user.
        $categoryCounts = $user->emails()
            ->selectRaw('category, COUNT(*) as total')
            ->groupBy('category')
            ->pluck('total', 'category');

        $tabCounts = [
            'all' => (int) $categoryCounts->sum(),
            'primary' => (int) ($categoryCounts['primary'] ?? 0),
            'promotions' => (int) ($categoryCounts['promotions'] ?? 0),
            'social' => (int) ($categoryCounts['social'] ?? 0),
            'updates' => (int) ($categoryCounts['updates'] ?? 0),
            'forums' => (int) ($categoryCounts['forums'] ?? 0),
            'spam' => (int) ($categoryCounts['spam'] ?? 0),
            'replied' => $user->emails()->where('is_replied', true)->count(),
        ];

        $gmailAccount = $user->gmailAccount;
        $googleConfigured = config('mailmind.google.client_id') !== ''
            && config('mailmind.google.client_secret') !== '';
        $aiProvider = (string) config('mailmind.ai.provider', 'gemini');
        $aiConfigured = $aiProvider === 'groq'
            ? config('mailmind.ai.groq.api_key') !== ''
            : config('mailmind.ai.gemini.api_key') !== '';

        return view('emails.index', [
            'emails' => $emails,
            'tabs' => Email::TABS,
            'tabCounts' => $tabCounts,
            'activeTab' => $tab,
            'sort' => $sort,
            'search' => $search,
            'perPage' => $perPage,
            'perPageOptions' => self::PER_PAGE_OPTIONS,
            'gmailAccount' => $gmailAccount,
            'googleConfigured' => $googleConfigured,
            'aiConfigured' => $aiConfigured,
            'aiProvider' => strtoupper($aiProvider),
        ]);
    }

    /**
     * Analyze a single opened email via AJAX and return the AI answer JSON.
     * Strictly scoped to the authenticated user.
     */
    public function analyzeOne(Request $request, int $id): JsonResponse
    {
        $email = $request->user()->emails()->findOrFail($id);
        $result = $this->gmailService->analyzeSingleEmail($email);

        $priorityLabel = ucfirst($result['priority']);
        $message = $result['status'] === 'done'
            ? "AI analysis complete — marked {$priorityLabel} ({$result['score']}/100)."
            : 'AI could not respond right now. Showing fallback preview.';

        return response()->json([
            'id' => $email->id,
            'ai_summary' => $result['summary'],
            'ai_score' => $result['score'],
            'priority' => $result['priority'],
            'ai_status' => $result['status'],
            'message' => $message,
        ]);
    }

    /**
     * Load the full body of a single email ONLY when the user opens it.
     * Ownership is strictly enforced via $request->user()->emails()->findOrFail($id).
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $email = $request->user()->emails()->with('replies')->findOrFail($id);

        $safeHtmlDocument = $this->htmlSanitizer->wrapForIframe($email->body_html);
        $plainText = trim((string) $email->body_text);

        // For HTML-only emails, convert sanitized HTML into readable plain text instead of a short snippet.
        if ($plainText === '' && $email->body_html) {
            $cleanHtml = $this->htmlSanitizer->sanitize($email->body_html);
            $withBreaks = (string) preg_replace('/<(br|\/p|\/div|\/tr|\/li|\/h[1-6])\b[^>]*>/i', "\n", $cleanHtml);
            $decoded = html_entity_decode(strip_tags($withBreaks), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $plainText = trim((string) preg_replace("/\n{3,}/", "\n\n", $decoded));
        }

        return response()->json([
            'id' => $email->id,
            'sender_name' => $email->sender_name,
            'sender_email' => $email->sender_email,
            'sender_raw' => $email->sender_raw,
            'subject' => $email->subject,
            'category' => ucfirst($email->category),
            'is_replied' => $email->is_replied,
            'received_at' => $email->received_at?->format('M j, Y g:i A'),
            'ai_summary' => $email->ai_summary,
            'ai_score' => $email->ai_score,
            'priority' => $email->priority,
            'ai_status' => $email->ai_status,
            'has_html' => $safeHtmlDocument !== '',
            'body_html_document' => $safeHtmlDocument,
            'body_text' => $plainText !== '' ? $plainText : (string) ($email->snippet ?? ''),
            'replies' => $email->replies->map(static fn ($reply): array => [
                'id' => $reply->id,
                'to_email' => $reply->to_email,
                'subject' => $reply->subject,
                'body' => $reply->body,
                'sent_at' => $reply->sent_at?->format('M j, Y g:i A'),
            ])->values()->all(),
        ]);
    }

    /**
     * Generate a reply with AI (or improve the user's draft) without sending yet.
     */
    public function draftReply(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'draft' => ['nullable', 'string', 'max:5000'],
        ]);

        $email = $request->user()->emails()->findOrFail($id);
        $result = $this->gmailService->generateReplyForEmail($email, $validated['draft'] ?? null);

        return response()->json([
            'reply' => $result['reply'],
            'error' => $result['error'],
            'message' => $result['message'],
        ]);
    }

    /**
     * Send a reply in the same Gmail thread, store it in replies table, and mark replied.
     */
    public function sendReply(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'body' => ['required', 'string', 'min:1', 'max:10000'],
        ]);

        $email = $request->user()->emails()->findOrFail($id);

        try {
            $reply = $this->gmailService->sendReply($request->user(), $email, trim($validated['body']));

            return response()->json([
                'message' => "Reply sent to {$reply->to_email}.",
                'is_replied' => true,
                'reply' => [
                    'id' => $reply->id,
                    'to_email' => $reply->to_email,
                    'subject' => $reply->subject,
                    'body' => $reply->body,
                    'sent_at' => $reply->sent_at?->format('M j, Y g:i A'),
                ],
            ]);
        } catch (GmailReconnectException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'reconnect_required' => true,
            ], 401);
        } catch (Throwable $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'reconnect_required' => false,
            ], 422);
        }
    }

    /**
     * Move up to 200 selected emails (owned by this user) to Gmail Trash and delete from DB.
     * Returns the exact list of deleted email IDs.
     */
    public function bulkDestroy(Request $request): JsonResponse
    {
        $maxDelete = (int) config('mailmind.bulk_delete_max', 200);

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', "max:{$maxDelete}"],
            'ids.*' => ['required', 'integer', 'distinct'],
        ]);

        $requestedIds = array_map('intval', $validated['ids']);
        $user = $request->user();
        $account = $user->gmailAccount;

        if (! $account) {
            return response()->json([
                'message' => 'Please connect Gmail before deleting emails.',
                'reconnect_required' => true,
                'deleted_ids' => [],
                'deleted_count' => 0,
                'failed' => [],
            ], 401);
        }

        // Security: only load emails belonging to the authenticated user.
        $emails = $user->emails()
            ->whereIn('id', $requestedIds)
            ->get(['id', 'user_id', 'gmail_message_id', 'subject']);

        $ignoredCount = count($requestedIds) - $emails->count();
        $deletedIds = [];
        $failed = [];
        $reconnectRequired = false;
        $reconnectMessage = null;

        foreach ($emails as $email) {
            try {
                // Always move to Gmail Trash first so DB and Gmail stay in sync.
                $this->gmailService->trashMessage($account, $email->gmail_message_id);
                $email->delete();
                $deletedIds[] = $email->id;
            } catch (GmailReconnectException $e) {
                $reconnectRequired = true;
                $reconnectMessage = $e->getMessage();
                $failed[] = [
                    'id' => $email->id,
                    'reason' => $e->getMessage(),
                ];

                break;
            } catch (Throwable $e) {
                $failed[] = [
                    'id' => $email->id,
                    'reason' => $e->getMessage(),
                ];
            }
        }

        if ($reconnectRequired && $deletedIds === []) {
            return response()->json([
                'message' => $reconnectMessage,
                'reconnect_required' => true,
                'deleted_ids' => [],
                'deleted_count' => 0,
                'ignored_count' => $ignoredCount,
                'failed' => $failed,
            ], 401);
        }

        $deletedCount = count($deletedIds);
        $message = "{$deletedCount} email(s) moved to Gmail Trash and removed.";

        if ($failed !== []) {
            $message .= ' '.count($failed).' email(s) could not be deleted.';
        }

        return response()->json([
            'message' => $message,
            'reconnect_required' => $reconnectRequired,
            'deleted_ids' => $deletedIds,
            'deleted_count' => $deletedCount,
            'ignored_count' => $ignoredCount,
            'failed' => $failed,
        ]);
    }
}
