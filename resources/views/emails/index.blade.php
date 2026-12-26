@extends('layouts.app')

@section('title', 'Inbox')

@section('content')
<div
    class="container"
    id="mailmind-app"
    data-bulk-delete-url="{{ route('emails.bulk-destroy') }}"
    data-connect-url="{{ route('gmail.connect') }}"
>
    @if (session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif

    @if (session('error'))
        <div class="alert alert-error">
            <span>{{ session('error') }}</span>
            @if (session('reconnect_required') || $gmailAccount?->needs_reconnect)
                <a href="{{ route('gmail.connect') }}" class="btn btn-sm btn-primary">Reconnect Gmail</a>
            @endif
        </div>
    @endif

    <div id="dynamic-alert" class="alert hidden" role="status"></div>

    @if (! $googleConfigured)
        <div class="alert alert-warn">
            <span>Google OAuth is not configured yet. Add <code>GOOGLE_CLIENT_ID</code> and <code>GOOGLE_CLIENT_SECRET</code> in <code>.env</code> to connect Gmail.</span>
        </div>
    @endif

    @if (! $aiConfigured)
        <div class="alert alert-warn">
            <span>AI key is not set for <strong>{{ $aiProvider }}</strong>. Sync will still work and fall back to message previews until you add the API key in <code>.env</code>.</span>
        </div>
    @endif

    {{-- Gmail Connection & Sync Toolbar --}}
    <div class="card sync-bar">
        <div class="gmail-status">
            @if (! $gmailAccount)
                <span class="status-dot"></span>
                <span>Gmail not connected</span>
                <a href="{{ route('gmail.connect') }}" class="btn btn-primary">Connect Gmail</a>
            @elseif ($gmailAccount->needs_reconnect)
                <span class="status-dot expired"></span>
                <span>
                    Connection expired
                    @if ($gmailAccount->google_email)
                        ({{ $gmailAccount->google_email }})
                    @endif
                </span>
                <a href="{{ route('gmail.connect') }}" class="btn btn-primary">Reconnect Gmail</a>
            @else
                <span class="status-dot connected"></span>
                <span>
                    Connected: <strong>{{ $gmailAccount->google_email ?? 'Gmail account' }}</strong>
                    @if ($gmailAccount->last_synced_at)
                        <span class="text-muted">· Last synced {{ $gmailAccount->last_synced_at->diffForHumans() }}</span>
                    @endif
                </span>
                <form method="POST" action="{{ route('gmail.disconnect') }}" onsubmit="return confirm('Disconnect Gmail and remove stored tokens?');">
                    @csrf
                    <button type="submit" class="btn-link">Disconnect</button>
                </form>
            @endif
        </div>

        @if ($gmailAccount && ! $gmailAccount->needs_reconnect)
            <form method="POST" action="{{ route('gmail.sync') }}" id="sync-form" class="sync-controls">
                @csrf
                <input type="hidden" name="tab" value="{{ $activeTab }}">
                <input type="hidden" name="sort" value="{{ $sort }}">
                <input type="hidden" name="per_page" value="{{ $perPage }}">
                <input type="hidden" name="load_more" id="load-more-input" value="0">

                <select name="range" class="form-select" aria-label="Sync date range">
                    @php $selectedRange = $gmailAccount->last_sync_range ?? '1'; @endphp
                    <option value="1" {{ $selectedRange === '1' ? 'selected' : '' }}>Last 1 month</option>
                    <option value="3" {{ $selectedRange === '3' ? 'selected' : '' }}>Last 3 months</option>
                    <option value="6" {{ $selectedRange === '6' ? 'selected' : '' }}>Last 6 months</option>
                    <option value="12" {{ $selectedRange === '12' ? 'selected' : '' }}>Last 12 months</option>
                    <option value="all" {{ $selectedRange === 'all' ? 'selected' : '' }}>All time</option>
                </select>

                <button type="submit" data-load-more="0" class="btn btn-primary">Sync (up to 200)</button>

                @if ($gmailAccount->has_more_mails)
                    <button type="submit" data-load-more="1" class="btn" title="More emails remain in Gmail for this range">
                        Load next 200
                    </button>
                @endif
            </form>
        @endif
    </div>

    @if ($gmailAccount && $gmailAccount->has_more_mails && ! $gmailAccount->needs_reconnect)
        <div class="alert alert-warn" style="margin-top: -6px;">
            <span>More emails remain in Gmail for the last sync range ({{ $gmailAccount->last_sync_range === 'all' ? 'all time' : 'last '.$gmailAccount->last_sync_range.' month(s)' }}). Click <strong>Load next 200</strong> to pull the next batch.</span>
        </div>
    @endif

    {{-- Main Mail Card --}}
    <div class="card">
        {{-- Category Tabs --}}
        <nav class="tabs" aria-label="Email categories">
            @foreach ($tabs as $tabKey => $tabLabel)
                <a
                    href="{{ route('emails.index', array_filter(['tab' => $tabKey, 'sort' => $sort, 'q' => $search, 'per_page' => $perPage])) }}"
                    class="tab {{ $activeTab === $tabKey ? 'active' : '' }}"
                    data-tab="{{ $tabKey }}"
                >
                    <span class="tab-dot" aria-hidden="true"></span>
                    <span>{{ $tabLabel }}</span>
                    <span class="tab-count">{{ $tabCounts[$tabKey] ?? 0 }}</span>
                </a>
            @endforeach
        </nav>

        {{-- Bulk Delete, Search, Per-Page & Sort Toolbar --}}
        <div class="list-toolbar">
            <div class="toolbar-left">
                <label class="checkbox-row" style="color: var(--text);">
                    <input type="checkbox" id="select-all">
                    <span>Select all</span>
                </label>
                <span id="selection-info" class="selection-info">Select emails to delete</span>
                <button type="button" id="delete-selected-btn" class="btn btn-sm btn-danger" disabled>
                    Delete
                </button>
            </div>

            <div class="toolbar-right">
                <form method="GET" action="{{ route('emails.index') }}" class="search-form">
                    <input type="hidden" name="tab" value="{{ $activeTab }}">
                    <input type="hidden" name="sort" value="{{ $sort }}">
                    <input
                        type="search"
                        name="q"
                        value="{{ $search }}"
                        placeholder="Search sender, subject, summary..."
                        class="search-input"
                        aria-label="Search emails"
                    >
                    <select
                        name="per_page"
                        class="form-select"
                        aria-label="Emails per page"
                        onchange="this.form.submit()"
                    >
                        @foreach ($perPageOptions as $option)
                            <option value="{{ $option }}" {{ $perPage === $option ? 'selected' : '' }}>
                                {{ $option }} / page
                            </option>
                        @endforeach
                    </select>
                    <button type="submit" class="btn btn-sm">Search</button>
                    @if ($search !== '')
                        <a href="{{ route('emails.index', ['tab' => $activeTab, 'sort' => $sort, 'per_page' => $perPage]) }}" class="btn btn-sm">Clear</a>
                    @endif
                </form>

                <div class="sort-group">
                    <span class="text-muted" style="font-size: 12px;">Sort:</span>
                    <a
                        href="{{ route('emails.index', array_filter(['tab' => $activeTab, 'sort' => 'newest', 'q' => $search, 'per_page' => $perPage])) }}"
                        class="btn btn-sm {{ $sort === 'newest' ? 'btn-primary' : '' }}"
                    >
                        Newest first
                    </a>
                    <a
                        href="{{ route('emails.index', array_filter(['tab' => $activeTab, 'sort' => 'priority', 'q' => $search, 'per_page' => $perPage])) }}"
                        class="btn btn-sm {{ $sort === 'priority' ? 'btn-primary' : '' }}"
                    >
                        Highest priority first
                    </a>
                </div>
            </div>
        </div>

        {{-- List + On-Demand Reading Pane --}}
        <div class="inbox-grid" id="inbox-grid">
            <div class="mail-list">
                @forelse ($emails as $email)
                    <div
                        class="mail-row"
                        data-email-id="{{ $email->id }}"
                        data-detail-url="{{ route('emails.show', $email->id) }}"
                        data-analyze-url="{{ route('emails.analyze-one', $email->id) }}"
                        data-reply-draft-url="{{ route('emails.reply-draft', $email->id) }}"
                        data-reply-send-url="{{ route('emails.reply-send', $email->id) }}"
                    >
                        <div class="mail-checkbox-cell">
                            <input
                                type="checkbox"
                                class="mail-checkbox"
                                value="{{ $email->id }}"
                                aria-label="Select {{ $email->subject }}"
                            >
                        </div>

                        <div class="mail-sender mail-sender-col" title="{{ $email->sender_email }}">
                            {{ $email->sender_name ?: ($email->sender_email ?: 'Unknown') }}
                        </div>

                        <div class="mail-content">
                            <div class="mail-meta-mobile">
                                <strong>{{ $email->sender_name ?: ($email->sender_email ?: 'Unknown') }}</strong>
                                · {{ $email->received_at?->format('M j') }}
                            </div>
                            <div class="mail-subject-line">
                                <span class="mail-subject-text">{{ $email->subject }}</span>
                            </div>
                            <div class="mail-summary">
                                {{ $email->ai_summary ?: 'Open email to read.' }}
                            </div>
                        </div>

                        <div class="mail-badges">
                            @if ($email->is_replied)
                                <span class="replied-icon" title="Replied" aria-label="Replied">
                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <polyline points="9 17 4 12 9 7"></polyline>
                                        <path d="M20 18v-2a4 4 0 0 0-4-4H4"></path>
                                    </svg>
                                </span>
                            @endif

                            <span class="badge badge-{{ $email->priority }}" title="Priority score: {{ $email->ai_score }}/100">
                                {{ ucfirst($email->priority) }} · {{ $email->ai_score }}
                            </span>
                        </div>

                        <div class="mail-date" title="{{ $email->received_at?->format('M j, Y g:i A') }}">
                            @if ($email->received_at?->isToday())
                                {{ $email->received_at->format('g:i A') }}
                            @elseif ($email->received_at?->isCurrentYear())
                                {{ $email->received_at->format('M j') }}
                            @else
                                {{ $email->received_at?->format('M j, y') }}
                            @endif
                        </div>
                    </div>
                @empty
                    <div class="empty-state">
                        <h3>No emails in {{ $tabs[$activeTab] }}</h3>
                        <p>
                            @if (! $gmailAccount)
                                Connect your Gmail account and click Sync to pull your messages.
                            @else
                                Try syncing another date range or switch to a different tab.
                            @endif
                        </p>
                    </div>
                @endforelse

                @if ($emails->hasPages())
                    <div class="pagination-bar">
                        <span>Showing {{ $emails->firstItem() }}–{{ $emails->lastItem() }} of {{ $emails->total() }}</span>
                        <div class="pagination-links">
                            @if ($emails->previousPageUrl())
                                <a href="{{ $emails->previousPageUrl() }}" class="btn btn-sm">Previous</a>
                            @endif
                            @if ($emails->nextPageUrl())
                                <a href="{{ $emails->nextPageUrl() }}" class="btn btn-sm">Next</a>
                            @endif
                        </div>
                    </div>
                @endif
            </div>

            {{-- Reading Pane (loaded only when user opens a mail) --}}
            <aside class="detail-pane" id="detail-pane" aria-label="Email preview">
                <div id="detail-loading" class="detail-loading hidden">Loading email...</div>
                <div id="detail-error" class="detail-error hidden"></div>

                <div id="detail-content" class="hidden">
                    <div class="detail-header">
                        <div class="detail-top-row">
                            <h2 id="detail-subject" class="detail-subject"></h2>
                            <button type="button" id="close-detail-btn" class="btn btn-sm">Close</button>
                        </div>
                        <div class="detail-meta">
                            <span><strong>From:</strong> <span id="detail-sender"></span></span>
                            <span id="detail-date"></span>
                            <span id="detail-category" class="badge badge-neutral"></span>
                            <span id="detail-replied" class="badge badge-approved hidden">Replied</span>
                        </div>
                    </div>

                    <div class="detail-summary-box">
                        <div class="detail-summary-label" style="justify-content: space-between; width: 100%;">
                            <span style="display: inline-flex; align-items: center; gap: 8px;">
                                <span>AI Summary</span>
                                <span id="detail-priority" class="badge"></span>
                                <span id="detail-ai-status" class="text-muted" style="font-weight: 400; text-transform: none;"></span>
                            </span>
                            <button type="button" id="analyze-email-btn" class="btn btn-sm">Analyze email</button>
                        </div>
                        <div id="detail-summary"></div>
                        <div id="detail-analyze-note" class="text-muted hidden" style="margin-top: 6px; font-size: 12px;"></div>
                    </div>

                    <div class="detail-body-controls">
                        <span class="text-muted" style="font-size: 12px;">
                            HTML emails are sanitized and rendered inside a sandboxed frame.
                        </span>
                        <div style="display: flex; gap: 6px;">
                            <button type="button" id="view-html-btn" class="btn btn-sm">HTML</button>
                            <button type="button" id="view-text-btn" class="btn btn-sm">Plain text</button>
                        </div>
                    </div>

                    <div class="detail-body-wrap">
                        <iframe
                            id="detail-iframe"
                            class="mail-iframe"
                            sandbox=""
                            referrerpolicy="no-referrer"
                            title="Email content"
                        ></iframe>
                        <pre id="detail-plain-text" class="mail-plain-text hidden"></pre>
                    </div>

                    {{-- Sent Replies History --}}
                    <div id="reply-history" class="reply-history hidden">
                        <div class="reply-section-title">Sent Replies</div>
                        <div id="reply-history-list"></div>
                    </div>

                    {{-- AI Reply Box --}}
                    <div class="reply-box">
                        <div class="reply-box-header">
                            <span class="reply-section-title" style="margin: 0;">Reply <span id="reply-to-label" class="text-muted" style="font-weight: 400;"></span></span>
                        </div>
                        <textarea
                            id="reply-body"
                            class="reply-textarea"
                            rows="4"
                            placeholder="Write your draft and click 'Improve draft', or leave empty and click 'Auto-generate reply'..."
                        ></textarea>
                        <div class="reply-actions">
                            <button type="button" id="ai-reply-btn" class="btn btn-sm">Auto-generate reply</button>
                            <button type="button" id="send-reply-btn" class="btn btn-sm btn-primary">Send reply</button>
                        </div>
                        <div id="reply-status" class="text-muted hidden" style="margin-top: 6px; font-size: 12px;"></div>
                    </div>
                </div>
            </aside>
        </div>
    </div>
</div>
@endsection

@push('scripts')
    <script src="{{ asset('js/mailmind.js') }}?v={{ filemtime(public_path('js/mailmind.js')) }}"></script>
@endpush
