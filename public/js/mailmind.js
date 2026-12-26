/**
 * MailMind inbox interactions (plain vanilla JS, no build step required).
 * - Loads full email body ONLY when a user clicks a row.
 * - Renders HTML inside a strictly sandboxed iframe (sandbox="").
 * - Handles select-all checkboxes and bulk delete via DELETE /emails/bulk.
 */
(function () {
    const app = document.getElementById('mailmind-app');
    if (!app) {
        return;
    }

    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const bulkDeleteUrl = app.dataset.bulkDeleteUrl || '';

    const inboxGrid = document.getElementById('inbox-grid');
    const selectAllCheckbox = document.getElementById('select-all');
    const selectionInfo = document.getElementById('selection-info');
    const deleteSelectedBtn = document.getElementById('delete-selected-btn');
    const dynamicAlert = document.getElementById('dynamic-alert');

    const detailPane = document.getElementById('detail-pane');
    const detailLoading = document.getElementById('detail-loading');
    const detailError = document.getElementById('detail-error');
    const detailContent = document.getElementById('detail-content');
    const detailSubject = document.getElementById('detail-subject');
    const detailSender = document.getElementById('detail-sender');
    const detailDate = document.getElementById('detail-date');
    const detailCategory = document.getElementById('detail-category');
    const detailPriority = document.getElementById('detail-priority');
    const detailSummary = document.getElementById('detail-summary');
    const detailAiStatus = document.getElementById('detail-ai-status');
    const detailAnalyzeNote = document.getElementById('detail-analyze-note');
    const analyzeEmailBtn = document.getElementById('analyze-email-btn');
    const detailReplied = document.getElementById('detail-replied');
    const detailIframe = document.getElementById('detail-iframe');
    const detailPlainText = document.getElementById('detail-plain-text');
    const viewHtmlBtn = document.getElementById('view-html-btn');
    const viewTextBtn = document.getElementById('view-text-btn');
    const closeDetailBtn = document.getElementById('close-detail-btn');
    const replyHistory = document.getElementById('reply-history');
    const replyHistoryList = document.getElementById('reply-history-list');
    const replyToLabel = document.getElementById('reply-to-label');
    const replyBodyInput = document.getElementById('reply-body');
    const aiReplyBtn = document.getElementById('ai-reply-btn');
    const sendReplyBtn = document.getElementById('send-reply-btn');
    const replyStatus = document.getElementById('reply-status');

    let currentOpenId = null;
    let currentAnalyzeUrl = null;
    let currentReplyDraftUrl = null;
    let currentReplySendUrl = null;

    function getRowCheckboxes() {
        return Array.from(document.querySelectorAll('.mail-checkbox'));
    }

    function getSelectedIds() {
        return getRowCheckboxes()
            .filter((box) => box.checked)
            .map((box) => Number(box.value));
    }

    function showBanner(type, message, showReconnect) {
        if (!dynamicAlert) {
            return;
        }

        dynamicAlert.className = 'alert ' + (type === 'error' ? 'alert-error' : 'alert-success');
        dynamicAlert.innerHTML = '';

        const textSpan = document.createElement('span');
        textSpan.textContent = message;
        dynamicAlert.appendChild(textSpan);

        if (showReconnect && app.dataset.connectUrl) {
            const link = document.createElement('a');
            link.href = app.dataset.connectUrl;
            link.className = 'btn btn-sm btn-primary';
            link.textContent = 'Reconnect Gmail';
            dynamicAlert.appendChild(link);
        }

        dynamicAlert.classList.remove('hidden');
    }

    function updateSelectionUi() {
        const checkboxes = getRowCheckboxes();
        const selected = checkboxes.filter((box) => box.checked);

        if (selectionInfo) {
            selectionInfo.textContent = selected.length > 0
                ? selected.length + ' selected'
                : 'Select emails to delete';
        }

        if (deleteSelectedBtn) {
            deleteSelectedBtn.disabled = selected.length === 0;
        }

        if (selectAllCheckbox) {
            selectAllCheckbox.disabled = checkboxes.length === 0;
            selectAllCheckbox.checked = checkboxes.length > 0 && selected.length === checkboxes.length;
            selectAllCheckbox.indeterminate = selected.length > 0 && selected.length < checkboxes.length;
        }
    }

    function setPriorityBadge(element, priority, score) {
        const safePriority = ['high', 'medium', 'low'].includes(priority) ? priority : 'medium';
        element.className = 'badge badge-' + safePriority;
        const label = safePriority.charAt(0).toUpperCase() + safePriority.slice(1);
        element.textContent = label + ' (' + score + ')';
    }

    function renderIframeHtml(htmlDocument) {
        // Recreate srcdoc on a visible iframe so Chromium always paints immediately on first open.
        detailIframe.removeAttribute('srcdoc');
        detailIframe.classList.remove('hidden');
        detailPlainText.classList.add('hidden');
        void detailIframe.offsetHeight;
        detailIframe.setAttribute('srcdoc', htmlDocument);
    }

    function updateTabCountAfterDelete(deletedCount) {
        if (deletedCount <= 0) {
            return;
        }

        const allTabCount = document.querySelector('.tabs .tab:first-child .tab-count');
        const activeTabCount = document.querySelector('.tabs .tab.active .tab-count');

        if (allTabCount) {
            const currentAll = Math.max(0, Number(allTabCount.textContent) || 0);
            allTabCount.textContent = String(Math.max(0, currentAll - deletedCount));
        }

        if (activeTabCount && activeTabCount !== allTabCount) {
            const currentActive = Math.max(0, Number(activeTabCount.textContent) || 0);
            activeTabCount.textContent = String(Math.max(0, currentActive - deletedCount));
        }
    }

    function switchBodyMode(mode) {
        if (mode === 'html' && detailIframe.getAttribute('srcdoc')) {
            detailIframe.classList.remove('hidden');
            detailPlainText.classList.add('hidden');
            viewHtmlBtn.classList.add('btn-primary');
            viewTextBtn.classList.remove('btn-primary');
        } else {
            detailIframe.classList.add('hidden');
            detailPlainText.classList.remove('hidden');
            viewTextBtn.classList.add('btn-primary');
            viewHtmlBtn.classList.remove('btn-primary');
        }
    }

    function closeDetail() {
        currentOpenId = null;
        inboxGrid.classList.remove('has-open-mail');
        document.querySelectorAll('.mail-row.active').forEach((row) => row.classList.remove('active'));
        detailIframe.removeAttribute('srcdoc');
    }

    async function openEmail(row) {
        const emailId = Number(row.dataset.emailId);
        const detailUrl = row.dataset.detailUrl;

        if (!detailUrl) {
            return;
        }

        currentOpenId = emailId;
        currentAnalyzeUrl = row.dataset.analyzeUrl || null;
        currentReplyDraftUrl = row.dataset.replyDraftUrl || null;
        currentReplySendUrl = row.dataset.replySendUrl || null;
        document.querySelectorAll('.mail-row.active').forEach((item) => item.classList.remove('active'));
        row.classList.add('active');
        inboxGrid.classList.add('has-open-mail');

        detailLoading.classList.remove('hidden');
        detailError.classList.add('hidden');
        detailContent.classList.add('hidden');
        if (detailAnalyzeNote) {
            detailAnalyzeNote.classList.add('hidden');
            detailAnalyzeNote.textContent = '';
        }
        if (replyBodyInput) {
            replyBodyInput.value = '';
            updateAiReplyButtonLabel();
        }
        if (replyStatus) {
            replyStatus.classList.add('hidden');
            replyStatus.textContent = '';
        }
        if (replyHistory && replyHistoryList) {
            replyHistory.classList.add('hidden');
            replyHistoryList.innerHTML = '';
        }

        try {
            const response = await fetch(detailUrl, {
                headers: { Accept: 'application/json' },
            });

            if (!response.ok) {
                throw new Error('Could not load email details (HTTP ' + response.status + ').');
            }

            const data = await response.json();

            // Ignore stale response if user clicked another row quickly.
            if (currentOpenId !== emailId) {
                return;
            }

            detailSubject.textContent = data.subject || '(No subject)';
            detailSender.textContent = data.sender_raw || data.sender_email || 'Unknown sender';
            detailDate.textContent = data.received_at || '';
            detailCategory.textContent = data.category || '';
            setPriorityBadge(detailPriority, data.priority, data.ai_score ?? 50);
            detailSummary.textContent = data.ai_summary || 'Summary unavailable.';

            if (data.ai_status === 'fallback') {
                detailAiStatus.textContent = 'Fallback';
                if (analyzeEmailBtn) {
                    analyzeEmailBtn.textContent = 'Analyze email';
                }
            } else if (data.ai_status === 'skipped') {
                detailAiStatus.textContent = 'Preview';
                if (analyzeEmailBtn) {
                    analyzeEmailBtn.textContent = 'Analyze email';
                }
            } else {
                detailAiStatus.textContent = 'AI';
                if (analyzeEmailBtn) {
                    analyzeEmailBtn.textContent = 'Re-analyze';
                }
            }

            if (data.is_replied) {
                detailReplied.classList.remove('hidden');
            } else {
                detailReplied.classList.add('hidden');
            }

            detailPlainText.textContent = data.body_text || '';
            if (replyToLabel) {
                replyToLabel.textContent = data.sender_email ? 'to ' + data.sender_email : '';
            }
            renderReplyHistory(data.replies || []);

            // Reveal detailContent FIRST before setting iframe srcdoc (fixes blank iframe on first open).
            detailLoading.classList.add('hidden');
            detailContent.classList.remove('hidden');

            if (data.has_html && data.body_html_document) {
                viewHtmlBtn.disabled = false;
                viewHtmlBtn.classList.add('btn-primary');
                viewTextBtn.classList.remove('btn-primary');
                renderIframeHtml(data.body_html_document);
            } else {
                detailIframe.removeAttribute('srcdoc');
                viewHtmlBtn.disabled = true;
                switchBodyMode('text');
            }

            detailPane.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        } catch (err) {
            detailLoading.classList.add('hidden');
            detailError.textContent = err instanceof Error ? err.message : 'Failed to load email.';
            detailError.classList.remove('hidden');
        }
    }

    function updateAiReplyButtonLabel() {
        if (!aiReplyBtn || !replyBodyInput) {
            return;
        }
        aiReplyBtn.textContent = replyBodyInput.value.trim() !== ''
            ? 'Improve draft with AI'
            : 'Auto-generate reply';
    }

    function renderReplyHistory(replies) {
        if (!replyHistory || !replyHistoryList) {
            return;
        }

        replyHistoryList.innerHTML = '';
        if (!Array.isArray(replies) || replies.length === 0) {
            replyHistory.classList.add('hidden');
            return;
        }

        replies.forEach((reply) => {
            const card = document.createElement('div');
            card.className = 'reply-card';

            const meta = document.createElement('div');
            meta.className = 'reply-card-meta';
            meta.textContent = 'Sent to ' + (reply.to_email || '') + (reply.sent_at ? ' · ' + reply.sent_at : '');

            const body = document.createElement('div');
            body.className = 'reply-card-body';
            body.textContent = reply.body || '';

            card.appendChild(meta);
            card.appendChild(body);
            replyHistoryList.appendChild(card);
        });

        replyHistory.classList.remove('hidden');
    }

    function markRowAsReplied(emailId) {
        const row = document.querySelector('.mail-row[data-email-id="' + emailId + '"]');
        if (!row) {
            return;
        }

        const badges = row.querySelector('.mail-badges');
        if (badges && !badges.querySelector('.replied-icon')) {
            const icon = document.createElement('span');
            icon.className = 'replied-icon';
            icon.title = 'Replied';
            icon.setAttribute('aria-label', 'Replied');
            icon.innerHTML = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 17 4 12 9 7"></polyline><path d="M20 18v-2a4 4 0 0 0-4-4H4"></path></svg>';
            badges.prepend(icon);

            const repliedTabCount = document.querySelector('.tabs .tab:last-child .tab-count');
            if (repliedTabCount) {
                repliedTabCount.textContent = String((Number(repliedTabCount.textContent) || 0) + 1);
            }
        }
    }

    async function handleGenerateReply() {
        if (!currentOpenId || !currentReplyDraftUrl || !aiReplyBtn || !replyBodyInput) {
            return;
        }

        const targetId = currentOpenId;
        aiReplyBtn.disabled = true;
        aiReplyBtn.textContent = 'Generating...';

        if (replyStatus) {
            replyStatus.classList.remove('hidden');
            replyStatus.style.color = '#64748b';
            replyStatus.textContent = 'Asking AI to write your reply...';
        }

        try {
            const response = await fetch(currentReplyDraftUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: JSON.stringify({ draft: replyBodyInput.value }),
            });

            if (!response.ok) {
                throw new Error('Could not generate reply (HTTP ' + response.status + ').');
            }

            const data = await response.json();
            if (currentOpenId !== targetId) {
                return;
            }

            if (!data.error && data.reply) {
                replyBodyInput.value = data.reply;
            }

            if (replyStatus) {
                replyStatus.classList.remove('hidden');
                replyStatus.style.color = data.error ? '#991b1b' : '#065f46';
                replyStatus.textContent = data.message || '';
            }
        } catch (err) {
            if (replyStatus) {
                replyStatus.classList.remove('hidden');
                replyStatus.style.color = '#991b1b';
                replyStatus.textContent = err instanceof Error ? err.message : 'Failed to generate reply.';
            }
        } finally {
            aiReplyBtn.disabled = false;
            updateAiReplyButtonLabel();
        }
    }

    async function handleSendReply() {
        if (!currentOpenId || !currentReplySendUrl || !sendReplyBtn || !replyBodyInput) {
            return;
        }

        const body = replyBodyInput.value.trim();
        if (body === '') {
            if (replyStatus) {
                replyStatus.classList.remove('hidden');
                replyStatus.style.color = '#991b1b';
                replyStatus.textContent = 'Please type a reply or click "Auto-generate reply" first.';
            }
            return;
        }

        const targetId = currentOpenId;
        sendReplyBtn.disabled = true;
        sendReplyBtn.textContent = 'Sending...';

        if (replyStatus) {
            replyStatus.classList.remove('hidden');
            replyStatus.style.color = '#64748b';
            replyStatus.textContent = 'Sending reply via Gmail...';
        }

        try {
            const response = await fetch(currentReplySendUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: JSON.stringify({ body }),
            });

            const data = await response.json();
            if (currentOpenId !== targetId) {
                return;
            }

            if (!response.ok) {
                if (data.reconnect_required) {
                    showBanner('error', data.message || 'Please reconnect Gmail.', true);
                }
                throw new Error(data.message || 'Could not send reply (HTTP ' + response.status + ').');
            }

            replyBodyInput.value = '';
            updateAiReplyButtonLabel();
            detailReplied.classList.remove('hidden');
            markRowAsReplied(targetId);

            if (data.reply && replyHistoryList) {
                const card = document.createElement('div');
                card.className = 'reply-card';
                const meta = document.createElement('div');
                meta.className = 'reply-card-meta';
                meta.textContent = 'Sent to ' + (data.reply.to_email || '') + (data.reply.sent_at ? ' · ' + data.reply.sent_at : '');
                const bodyEl = document.createElement('div');
                bodyEl.className = 'reply-card-body';
                bodyEl.textContent = data.reply.body || '';
                card.appendChild(meta);
                card.appendChild(bodyEl);
                replyHistoryList.appendChild(card);
                replyHistory.classList.remove('hidden');
            }

            if (replyStatus) {
                replyStatus.classList.remove('hidden');
                replyStatus.style.color = '#065f46';
                replyStatus.textContent = data.message || 'Reply sent.';
            }
        } catch (err) {
            if (replyStatus) {
                replyStatus.classList.remove('hidden');
                replyStatus.style.color = '#991b1b';
                replyStatus.textContent = err instanceof Error ? err.message : 'Failed to send reply.';
            }
        } finally {
            sendReplyBtn.disabled = false;
            sendReplyBtn.textContent = 'Send reply';
        }
    }

    async function handleAnalyzeOne() {
        if (!currentOpenId || !currentAnalyzeUrl || !analyzeEmailBtn) {
            return;
        }

        const targetId = currentOpenId;
        analyzeEmailBtn.disabled = true;
        analyzeEmailBtn.textContent = 'Analyzing...';

        if (detailAnalyzeNote) {
            detailAnalyzeNote.classList.remove('hidden');
            detailAnalyzeNote.style.color = '#64748b';
            detailAnalyzeNote.textContent = 'Asking AI to summarize and score this email...';
        }

        try {
            const response = await fetch(currentAnalyzeUrl, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
            });

            if (!response.ok) {
                throw new Error('Could not analyze email (HTTP ' + response.status + ').');
            }

            const data = await response.json();

            if (currentOpenId !== targetId) {
                return;
            }

            detailSummary.textContent = data.ai_summary || 'Summary unavailable.';
            setPriorityBadge(detailPriority, data.priority, data.ai_score ?? 50);
            detailAiStatus.textContent = data.ai_status === 'done' ? 'AI' : 'Fallback';
            analyzeEmailBtn.textContent = data.ai_status === 'done' ? 'Re-analyze' : 'Analyze email';

            if (detailAnalyzeNote) {
                detailAnalyzeNote.classList.remove('hidden');
                detailAnalyzeNote.style.color = data.ai_status === 'done' ? '#065f46' : '#991b1b';
                detailAnalyzeNote.textContent = data.message || '';
            }

            // Keep the matching inbox row in sync without reloading the page.
            const row = document.querySelector('.mail-row[data-email-id="' + targetId + '"]');
            if (row) {
                const rowSummary = row.querySelector('.mail-summary');
                if (rowSummary) {
                    rowSummary.textContent = data.ai_summary || '';
                }

                const rowBadge = row.querySelector('.mail-badges .badge');
                if (rowBadge) {
                    const safePriority = ['high', 'medium', 'low'].includes(data.priority) ? data.priority : 'medium';
                    rowBadge.className = 'badge badge-' + safePriority;
                    const label = safePriority.charAt(0).toUpperCase() + safePriority.slice(1);
                    rowBadge.textContent = label + ' · ' + (data.ai_score ?? 50);
                    rowBadge.title = 'Priority score: ' + (data.ai_score ?? 50) + '/100';
                }
            }
        } catch (err) {
            analyzeEmailBtn.textContent = 'Analyze email';
            if (detailAnalyzeNote) {
                detailAnalyzeNote.classList.remove('hidden');
                detailAnalyzeNote.style.color = '#991b1b';
                detailAnalyzeNote.textContent = err instanceof Error ? err.message : 'AI analysis failed.';
            }
        } finally {
            analyzeEmailBtn.disabled = false;
        }
    }

    async function handleBulkDelete() {
        const ids = getSelectedIds();

        if (ids.length === 0) {
            return;
        }

        if (ids.length > 200) {
            showBanner('error', 'You can delete at most 200 emails per request.', false);
            return;
        }

        const confirmed = window.confirm(
            'Move ' + ids.length + ' selected email(s) to Gmail Trash and remove them from MailMind?'
        );

        if (!confirmed) {
            return;
        }

        deleteSelectedBtn.disabled = true;
        deleteSelectedBtn.textContent = 'Deleting...';

        try {
            const response = await fetch(bulkDeleteUrl, {
                method: 'DELETE',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: JSON.stringify({ ids }),
            });

            const payload = await response.json();

            if (Array.isArray(payload.deleted_ids) && payload.deleted_ids.length > 0) {
                payload.deleted_ids.forEach((id) => {
                    const row = document.querySelector('.mail-row[data-email-id="' + id + '"]');
                    if (row) {
                        row.remove();
                    }

                    if (currentOpenId === Number(id)) {
                        closeDetail();
                    }
                });
                updateTabCountAfterDelete(payload.deleted_ids.length);
            }

            if (!response.ok || payload.reconnect_required) {
                showBanner('error', payload.message || 'Could not delete emails.', Boolean(payload.reconnect_required));
            } else if (Array.isArray(payload.failed) && payload.failed.length > 0) {
                showBanner('error', payload.message || 'Some emails could not be deleted.', false);
            } else {
                showBanner('success', payload.message || 'Selected emails deleted.', false);
            }
        } catch (_err) {
            showBanner('error', 'Network error while deleting emails. Please try again.', false);
        } finally {
            deleteSelectedBtn.textContent = 'Delete';
            updateSelectionUi();
        }
    }

    // Attach listeners
    if (selectAllCheckbox) {
        selectAllCheckbox.addEventListener('change', function () {
            const checked = selectAllCheckbox.checked;
            getRowCheckboxes().forEach((box) => {
                box.checked = checked;
            });
            updateSelectionUi();
        });
    }

    document.addEventListener('change', function (event) {
        if (event.target instanceof HTMLInputElement && event.target.classList.contains('mail-checkbox')) {
            updateSelectionUi();
        }
    });

    document.querySelectorAll('.mail-row').forEach((row) => {
        row.addEventListener('click', function (event) {
            if (event.target instanceof HTMLElement && event.target.closest('.mail-checkbox-cell')) {
                return;
            }
            openEmail(row);
        });
    });

    if (deleteSelectedBtn) {
        deleteSelectedBtn.addEventListener('click', handleBulkDelete);
    }

    if (analyzeEmailBtn) {
        analyzeEmailBtn.addEventListener('click', handleAnalyzeOne);
    }

    if (replyBodyInput) {
        replyBodyInput.addEventListener('input', updateAiReplyButtonLabel);
    }

    if (aiReplyBtn) {
        aiReplyBtn.addEventListener('click', handleGenerateReply);
    }

    if (sendReplyBtn) {
        sendReplyBtn.addEventListener('click', handleSendReply);
    }

    if (viewHtmlBtn) {
        viewHtmlBtn.addEventListener('click', () => switchBodyMode('html'));
    }

    if (viewTextBtn) {
        viewTextBtn.addEventListener('click', () => switchBodyMode('text'));
    }

    if (closeDetailBtn) {
        closeDetailBtn.addEventListener('click', closeDetail);
    }

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && currentOpenId !== null) {
            closeDetail();
        }
    });

    const syncForm = document.getElementById('sync-form');
    if (syncForm) {
        const loadMoreInput = document.getElementById('load-more-input');
        const submitButtons = syncForm.querySelectorAll('button[type="submit"]');

        submitButtons.forEach((btn) => {
            btn.addEventListener('click', function () {
                if (loadMoreInput) {
                    loadMoreInput.value = btn.dataset.loadMore || '0';
                }
            });
        });

        syncForm.addEventListener('submit', function () {
            const activeBtn = document.activeElement;
            window.setTimeout(function () {
                submitButtons.forEach((btn) => {
                    btn.disabled = true;
                });
                if (activeBtn instanceof HTMLButtonElement) {
                    activeBtn.textContent = 'Syncing...';
                }
            }, 0);
        });
    }

    updateSelectionUi();
})();
