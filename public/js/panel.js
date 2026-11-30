/**
 * AI Assistant Panel JavaScript
 */
(function() {
    'use strict';

    const config = window.AiAssistantConfig || {};
    const translations = window.AiAssistantTranslations || {};

    // DOM Elements
    const messagesContainer = document.getElementById('ai-messages');
    const inputField = document.getElementById('ai-input');
    const sendButton = document.getElementById('ai-btn-send');
    const clearButton = document.getElementById('ai-btn-clear');
    const historyButton = document.getElementById('ai-btn-history');
    const typingIndicator = document.getElementById('ai-typing');
    const checkpointsPanel = document.getElementById('ai-checkpoints-panel');
    const checkpointsList = document.getElementById('ai-checkpoints-list');
    const closeCheckpointsBtn = document.getElementById('ai-close-checkpoints');

    // State
    let isLoading = false;
    let activeJob = null;
    let pendingSubmission = null;
    let documents = [];
    const selectedDocuments = new Set();
    const knownJobDocuments = new Set();
    let uploadingDocument = false;
    let loadingDocuments = false;
    const documentStatus = document.getElementById('ai-document-status');
    let polling = false;
    let failedJobId = null;
    const jobStatus = document.getElementById('ai-job-status');
    const jobTitle = document.getElementById('ai-job-title');
    const retryButton = document.getElementById('ai-job-retry');
    const stopButton = document.getElementById('ai-job-stop');
    const progress = document.getElementById('ai-job-progress');

    function syncJobStatus() {
        jobStatus.hidden = !progress.textContent && retryButton.hidden && stopButton.hidden && typingIndicator.style.display === 'none';
    }

    function setProgress(text) {
        progress.textContent = text;
        syncJobStatus();
    }

    retryButton.addEventListener('click', async function () {
        if (!failedJobId || isLoading) return;
        try {
            const data = await api('/jobs/' + failedJobId + '/retry', 'POST');
            showJob(data.job); pollJob();
        } catch (error) { jobTitle.textContent = 'Не удалось выполнить запрос'; setProgress(error.message); }
    });
    stopButton.addEventListener('click', async function () {
        if (!activeJob) return;
        try {
            const data = await api('/jobs/' + activeJob.id + '/cancel', 'POST');
            showJob(data.job);
        } catch (error) { jobTitle.textContent = 'Не удалось выполнить запрос'; setProgress(error.message); }
    });

    /**
     * Initialize the panel
     */
    async function init() {
        isLoading = true;
        setupEventListeners();
        autoResizeInput();
        setupDocuments();
        await loadDocuments();
        await loadHistory();
        try {
            const data = await api('/jobs/active');
            if (data.job) {
                addMessage(data.job.prompt, 'user');
                showJob(data.job);
                pollJob();
            } else { isLoading = false; }
        } catch (error) { isLoading = false; jobTitle.textContent = 'Не удалось выполнить запрос'; setProgress(error.message); }
    }

    async function loadHistory() {
        try {
            const response = await fetch(config.apiUrl + '/history', {credentials: 'same-origin'});
            const data = await response.json();
            if (data.success && data.data.length) {
                messagesContainer.innerHTML = '';
                data.data.forEach(item => addMessage(item.content, item.role, item.actions));
                const last = data.data[data.data.length - 1];
                if (last.retryable) { failedJobId = last.job_id; retryButton.hidden = false; jobTitle.textContent = 'Задание можно продолжить'; syncJobStatus(); }
            }
        } catch (error) {
            console.error('Failed to load chat history');
        }
    }

    /**
     * Setup event listeners
     */
    function setupEventListeners() {
        // Send message
        sendButton.addEventListener('click', sendMessage);

        // Enter to send (Shift+Enter for new line)
        inputField.addEventListener('keydown', function(e) {
            if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
                e.preventDefault();
                sendMessage();
            }
        });

        window.addEventListener('resize', () => {
            if (isLoading || document.activeElement === inputField) scrollToBottom();
        });

        // Auto-resize input
        inputField.addEventListener('input', autoResizeInput);

        // Clear history
        clearButton.addEventListener('click', clearHistory);

        // Show checkpoints
        historyButton.addEventListener('click', showCheckpoints);

        // Close checkpoints
        closeCheckpointsBtn.addEventListener('click', function() {
            checkpointsPanel.style.display = 'none';
        });

        // Suggestion clicks
        document.addEventListener('click', function(e) {
            const suggestion = e.target.closest('.ai-suggestions-list [data-prompt]');
            if (suggestion) {
                const prompt = suggestion.dataset.prompt;
                if (prompt) {
                    inputField.value = prompt;
                    sendMessage();
                }
            }
        });
    }

    /**
     * Auto-resize input field
     */
    function autoResizeInput() {
        inputField.style.height = 'auto';
        inputField.style.height = Math.min(inputField.scrollHeight, 120) + 'px';
    }

    /**
     * Send message to AI
     */
    async function api(path, method = 'GET', body) {
        const response = await fetch(config.apiUrl + path, {
            method, credentials: 'same-origin',
            headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-AI-CSRF-Token': config.csrfToken},
            body: body === undefined ? undefined : JSON.stringify(body)
        });
        let data;
        try { data = await response.json(); }
        catch (error) { throw new Error('Запрос прерван. Прогресс сохранён; проверяем состояние задания…'); }
        if (!response.ok || !data.success) throw new Error(data.error || translations.error);
        return data;
    }

    async function sendMessage() {
        const message = inputField.value.trim();
        if ((!message && !pendingSubmission) || isLoading || uploadingDocument || !config.isConfigured) return;
        if (!pendingSubmission) {
            pendingSubmission = {message, context: getPageContext(), document_ids: Array.from(selectedDocuments),
                request_id: Array.from(crypto.getRandomValues(new Uint8Array(24)), n => n.toString(16).padStart(2, '0')).join('')};
            const names = documents.filter(d=>selectedDocuments.has(d.id)).map(d=>d.name);
            addMessage(message + (names.length ? '\n\nДокументы: ' + names.join(', ') : ''), 'user');
            inputField.value = '';
            autoResizeInput();
        }
        isLoading = true;
        documentMessage('');
        jobTitle.textContent = 'Отправляю задание';
        setProgress('');
        showTyping(true);
        try {
            // Keep request_id on a network retry: enqueue cannot create a duplicate.
            const data = await api('/chat', 'POST', pendingSubmission);
            pendingSubmission = null;
            showJob(data.job);
            pollJob();
        } catch (error) {
            isLoading = false;
            showTyping(false);
            jobTitle.textContent = 'Проверьте отправку';
            setProgress(error.message + '\nНажмите «Отправить» для повторной проверки отправки.');
        }
    }

    function showJob(job) {
        if (!activeJob || activeJob.id !== job.id) knownJobDocuments.clear();
        activeJob = job;
        let documentsChanged = false;
        (job.document_ids || []).forEach(id=>{
            if (!knownJobDocuments.has(id)) { selectedDocuments.add(id); knownJobDocuments.add(id); documentsChanged = true; }
        });
        if ((job.document_ids || []).some(id=>!documents.some(d=>d.id===id))) loadDocuments();
        if (documentsChanged) renderDocuments();
        retryButton.hidden = true;
        if (job.done) {
            addMessage(job.error || job.message || 'Готово', 'assistant', job.actions, !job.success);
            activeJob = null;
            isLoading = false;
            stopButton.hidden = true;
            showTyping(false);
            setProgress('');
            failedJobId = job.retryable ? job.id : null;
            retryButton.hidden = !job.retryable;
            jobTitle.textContent = job.retryable ? 'Задание можно продолжить' : '';
            syncJobStatus();
            return;
        }
        isLoading = true;
        showTyping(true);
        stopButton.hidden = false;
        const last = job.actions[job.actions.length - 1];
        const label = last ? '\nПоследнее: ' + actionLabel(last.name) + (last.id ? ' · #' + last.id : '') + (last.success === false ? ' · ошибка' : '') : '';
        jobTitle.textContent = job.mode === 'worker' ? 'Выполняется в фоне' : 'Выполняется в браузере';
        setProgress('Ответов модели: ' + job.iterations + ' · действий: ' + job.actions.length + label);
        if (job.mode === 'worker' && !job.worker.available) {
            setProgress(progress.textContent + '\nВоркер давно не подавал сигнал. Проверьте cron. Задание сохранено и ждёт воркера.');
        }
    }

    async function pollJob() {
        if (polling || !activeJob) return;
        polling = true;
        const id = activeJob.id;
        try {
            const path = '/jobs/' + id;
            // Status is always a short GET. Only browser jobs execute work over HTTP.
            let data = await api(path);
            if (!data.job.done && data.job.mode === 'browser') data = await api(path + '/step', 'POST');
            if (activeJob && activeJob.id === id) showJob(data.job);
        } catch (error) {
            if (activeJob) setProgress(error.message + '\nВыполненные действия не запускаются повторно.');
        } finally {
            polling = false;
            if (activeJob) setTimeout(pollJob, 2000);
        }
    }

    function documentMessage(text) {
        if (documentStatus) documentStatus.textContent = text;
    }

    async function loadDocuments() {
        if (!config.documentsEnabled || loadingDocuments) return;
        loadingDocuments = true;
        try {
            const data = await api('/documents'); documents = data.documents;
            for (const id of selectedDocuments) if (!documents.some(d=>d.id===id)) selectedDocuments.delete(id);
            renderDocuments();
        } catch (error) { documentMessage(error.message); }
        finally { loadingDocuments = false; }
    }

    function renderDocuments() {
        const library = document.getElementById('ai-document-library');
        const chips = document.getElementById('ai-document-selected');
        if (!library || !chips) return;
        library.replaceChildren(); chips.replaceChildren();
        document.getElementById('ai-document-count').textContent = documents.length ? String(documents.length) : '';
        for (const doc of documents) {
            const row = document.createElement('div'); row.className = 'ai-document-row';
            const label = document.createElement('label');
            const checkbox = document.createElement('input'); checkbox.type = 'checkbox';
            checkbox.checked = selectedDocuments.has(doc.id);
            checkbox.addEventListener('change', () => {
                if (checkbox.checked && selectedDocuments.size >= 8) { checkbox.checked = false; documentMessage('Можно прикрепить до 8 документов.'); return; }
                if (checkbox.checked) selectedDocuments.add(doc.id); else selectedDocuments.delete(doc.id);
                renderDocuments();
            });
            label.append(checkbox, document.createTextNode(' ' + doc.name + ' · ' + doc.characters + ' симв.'));
            const remove = document.createElement('button'); remove.type = 'button'; remove.textContent = 'Удалить';
            remove.addEventListener('click', async () => {
                try { await api('/documents/' + doc.id, 'DELETE'); selectedDocuments.delete(doc.id); await loadDocuments(); }
                catch (error) { documentMessage(error.message); }
            });
            row.append(label,remove); library.append(row);
            if (selectedDocuments.has(doc.id)) {
                const chip = document.createElement('button'); chip.type = 'button';
                const name = document.createElement('span'); name.className = 'ai-document-chip-name'; name.textContent = doc.name;
                const removeIcon = document.createElement('span'); removeIcon.className = 'ai-document-chip-remove'; removeIcon.textContent = '×'; removeIcon.setAttribute('aria-hidden','true');
                chip.append(name, removeIcon);
                chip.setAttribute('aria-label', 'Убрать из запроса: ' + doc.name);
                chip.title = doc.name + ' — убрать из следующего запроса';
                chip.addEventListener('click',()=>{selectedDocuments.delete(doc.id);renderDocuments();}); chips.append(chip);
            }
        }
        if (!documents.length) library.textContent = 'Загрузите файл или добавьте Google Docs.';
    }

    function setupDocuments() {
        if (!config.documentsEnabled) return;
        const fileInput = document.getElementById('ai-file-input');
        document.getElementById('ai-attach').addEventListener('click',()=>fileInput.click());
        fileInput.addEventListener('change',async()=>{
            if (uploadingDocument) return;
            uploadingDocument = true;
            try {
                for (const file of fileInput.files) {
                    if (selectedDocuments.size>=8) throw new Error('Можно прикрепить до 8 документов.');
                    if (file.size>5*1024*1024) throw new Error('Максимальный размер файла — 5 МБ.');
                    documentMessage('Читаю ' + file.name + '…');
                    const body = new FormData(); body.append('file',file);
                    const response = await fetch(config.apiUrl + '/documents', {method:'POST',credentials:'same-origin',
                        headers:{'Accept':'application/json','X-AI-CSRF-Token':config.csrfToken},body});
                    let data;
                    try { data = await response.json(); }
                    catch (error) { throw new Error('Файл не принят сервером. Проверьте ограничения размера загрузки на хостинге.'); }
                    if (!response.ok || !data.success) throw new Error(data.error || translations.error);
                    selectedDocuments.add(data.document.id); await loadDocuments();
                }
                documentMessage('Документы готовы. Опишите, что с ними сделать.');
            } catch (error) { documentMessage(error.message); }
            finally { uploadingDocument = false; fileInput.value = ''; }
        });
        document.getElementById('ai-import-google').addEventListener('click',async()=>{
            if (uploadingDocument) return;
            if (selectedDocuments.size>=8) { documentMessage('Можно прикрепить до 8 документов.'); return; }
            const input = document.getElementById('ai-google-url');
            uploadingDocument = true; documentMessage('Импортирую Google Docs…');
            try {
                const data = await api('/documents/import','POST',{url:input.value.trim()});
                selectedDocuments.add(data.document.id); input.value=''; await loadDocuments();
                documentMessage('Документ готов. Опишите, что с ним сделать.');
            } catch (error) { documentMessage(error.message); }
            finally { uploadingDocument = false; }
        });
    }

    /**
     * Get current page context
     */
    function getPageContext() {
        // Try to get context from parent frame
        try {
            const parentWindow = window.parent;
            if (parentWindow && parentWindow.modx) {
                return {
                    currentResourceId: parentWindow.modx.currentResourceId || null,
                    // Add more context as needed
                };
            }
        } catch (e) {
            // Cross-origin access denied
        }
        return {};
    }

    /**
     * Add message to UI
     */
    function addMessage(content, role, actions, isError) {
        const messageDiv = document.createElement('div');
        messageDiv.className = `ai-message ai-message-${role}`;

        const avatarHtml = role === 'user'
            ? `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
                <circle cx="12" cy="7" r="4"/>
               </svg>`
            : `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M12 2a10 10 0 0 1 10 10 10 10 0 0 1-10 10A10 10 0 0 1 2 12 10 10 0 0 1 12 2z"/>
                <circle cx="12" cy="10" r="3"/>
               </svg>`;

        let contentHtml = formatContent(content);

        // Add action results if any
        if (actions && actions.length > 0) {
            contentHtml += renderActions(actions);
        }

        if (isError) {
            messageDiv.classList.add('ai-message-error');
        }

        messageDiv.innerHTML = `
            <div class="ai-message-avatar">${avatarHtml}</div>
            <div class="ai-message-content">${contentHtml}</div>
        `;

        messagesContainer.appendChild(messageDiv);
        scrollToBottom();
    }

    /**
     * Format content with markdown-like syntax
     */
    function formatContent(content) {
        if (!content) return '';

        // Escape HTML
        content = content
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;');

        // Code blocks
        content = content.replace(/```(\w*)\n?([\s\S]*?)```/g, '<pre><code>$2</code></pre>');

        // Inline code
        content = content.replace(/`([^`]+)`/g, '<code>$1</code>');

        // Bold
        content = content.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');

        // Italic
        content = content.replace(/\*([^*]+)\*/g, '<em>$1</em>');

        // Line breaks
        content = content.replace(/\n/g, '<br>');

        // Wrap in paragraphs
        content = `<p>${content}</p>`;

        return content;
    }

    /**
     * Render action results
     */
    function actionLabel(name) {
        const labels = {
            read_document: 'Чтение документа', search_document: 'Поиск в документе', list_documents: 'Список документов',
            import_google_document: 'Импорт Google Docs', search_resources: 'Поиск страниц', get_resource: 'Просмотр страницы',
            create_resource: 'Создание страницы', update_resource: 'Обновление страницы', publish_resource: 'Публикация страницы',
            unpublish_resource: 'Снятие с публикации', update_tv: 'Обновление TV', create_tv: 'Создание TV',
            get_resource_tv: 'Значения TV', list_tv: 'Список TV', bind_tv_to_templates: 'Привязка TV к шаблонам',
            list_templates: 'Список шаблонов', get_template: 'Просмотр шаблона', update_template: 'Обновление шаблона',
            create_template: 'Создание шаблона', update_blade_template: 'Обновление Blade-шаблона', analyze_seo: 'Анализ SEO',
            optimize_seo: 'Оптимизация SEO', list_checkpoints: 'Точки восстановления', rollback_checkpoint: 'Восстановление изменений'
        };
        return labels[name] || name || 'Действие';
    }

    function renderActions(actions) {
        let html = '';

        actions.forEach(action => {
            const isSuccess = action.success !== false;
            const statusClass = isSuccess ? 'ai-action-result-success' : 'ai-action-result-error';

            html += `
                <div class="ai-action-result">
                    <div class="ai-action-result-header ${statusClass}">
                        ${isSuccess ? '✓' : '✗'} ${escapeHtml(actionLabel(action.action || action.name))}
                    </div>
                    ${renderActionData(action)}
                </div>
            `;
        });

        return html;
    }

    /**
     * Render action data based on type
     */
    function renderActionData(action) {
        if (action.error) {
            return `<p style="color: #dc2626;">${escapeHtml(action.error)}</p>`;
        }

        if (!action.data) return '';

        // Resource list
        if (Array.isArray(action.data) && action.data.length > 0 && action.data[0].pagetitle) {
            return action.data.map(resource => `
                <div class="ai-resource-card">
                    <div class="ai-resource-card-header">
                        <span class="ai-resource-card-title">${escapeHtml(resource.pagetitle)}</span>
                        <span class="ai-resource-card-id">#${resource.id}</span>
                    </div>
                    <div class="ai-resource-card-meta">
                        <span class="ai-resource-card-status ${resource.published ? 'published' : 'unpublished'}">
                            ${resource.published ? '● Опубликовано' : '○ Черновик'}
                        </span>
                    </div>
                </div>
            `).join('');
        }

        // SEO analysis
        if (action.data.score !== undefined && action.data.grade) {
            return `
                <div class="ai-seo-score">
                    <div class="ai-seo-score-circle grade-${action.data.grade.toLowerCase()}">${action.data.grade}</div>
                    <div class="ai-seo-score-info">
                        <h4>SEO Score: ${action.data.score}/100</h4>
                        <p>${escapeHtml(action.data.summary || '')}</p>
                    </div>
                </div>
            `;
        }

        // Generic data
        if (typeof action.data === 'object') {
            return `<details><summary>Данные результата</summary><pre><code>${escapeHtml(JSON.stringify(action.data, null, 2))}</code></pre></details>`;
        }

        return `<p>${escapeHtml(String(action.data))}</p>`;
    }

    /**
     * Escape HTML
     */
    function escapeHtml(str) {
        if (!str) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    /**
     * Show/hide typing indicator
     */
    function showTyping(show) {
        typingIndicator.style.display = show ? 'flex' : 'none';
        syncJobStatus();
        if (show) scrollToBottom();
    }

    /**
     * Scroll to bottom of messages
     */
    function scrollToBottom() {
        messagesContainer.scrollTop = messagesContainer.scrollHeight;
    }

    /**
     * Clear chat history
     */
    async function clearHistory() {
        try {
            const response = await fetch(config.apiUrl + '/history', {
                method: 'DELETE',
                headers: { 'X-AI-CSRF-Token': config.csrfToken },
                credentials: 'same-origin'
            });

            if (!response.ok) throw new Error('Failed to clear history');
            failedJobId = null; retryButton.hidden = true; syncJobStatus();
            // Clear UI except welcome message
            const messages = messagesContainer.querySelectorAll('.ai-message');
            messages.forEach((msg, index) => {
                msg.remove();
            });
        } catch (error) {
            console.error('Failed to clear history:', error);
        }
    }

    /**
     * Show checkpoints panel
     */
    async function showCheckpoints() {
        checkpointsPanel.style.display = 'flex';

        try {
            const response = await fetch(config.apiUrl + '/checkpoints', {
                credentials: 'same-origin'
            });
            const data = await response.json();

            if (data.success && data.data.length > 0) {
                checkpointsList.innerHTML = data.data.map(cp => `
                    <div class="ai-checkpoint-item" data-id="${cp.id}">
                        <div class="ai-checkpoint-info">
                            <div class="ai-checkpoint-desc">${escapeHtml(cp.description)}</div>
                            <div class="ai-checkpoint-time">${cp.created_at}</div>
                        </div>
                        <button class="ai-checkpoint-btn" onclick="window.AiAssistant.rollback(${cp.id})">
                            ${translations.rollback}
                        </button>
                    </div>
                `).join('');
            } else {
                checkpointsList.innerHTML = `
                    <div class="ai-checkpoints-empty">
                        No checkpoints available
                    </div>
                `;
            }
        } catch (error) {
            console.error('Failed to load checkpoints:', error);
            checkpointsList.innerHTML = `
                <div class="ai-checkpoints-empty">
                    Failed to load checkpoints
                </div>
            `;
        }
    }

    /**
     * Rollback to checkpoint
     */
    async function rollback(checkpointId) {
        if (!confirm(translations.confirm_rollback)) return;

        try {
            const response = await fetch(config.apiUrl + '/checkpoints/' + checkpointId + '/rollback', {
                method: 'POST',
                headers: { 'X-AI-CSRF-Token': config.csrfToken },
                credentials: 'same-origin'
            });
            const data = await response.json();

            if (data.success) {
                addMessage('Checkpoint restored successfully!', 'assistant');
                checkpointsPanel.style.display = 'none';
            } else {
                addMessage('Failed to restore checkpoint: ' + (data.error || 'Unknown error'), 'assistant', null, true);
            }
        } catch (error) {
            console.error('Failed to rollback:', error);
            addMessage('Failed to restore checkpoint', 'assistant', null, true);
        }
    }

    /**
     * Execute action directly
     */
    async function executeAction(action, params) {
        showTyping(true);
        isLoading = true;

        try {
            const response = await fetch(config.apiUrl + '/execute', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-AI-CSRF-Token': config.csrfToken,
                },
                body: JSON.stringify({ action, params }),
                credentials: 'same-origin'
            });
            const data = await response.json();

            showTyping(false);
            isLoading = false;

            return data;
        } catch (error) {
            showTyping(false);
            isLoading = false;
            throw error;
        }
    }

    // Expose API
    window.AiAssistant = {
        sendMessage: function(msg) {
            inputField.value = msg;
            sendMessage();
        },
        rollback: rollback,
        executeAction: executeAction,
        showCheckpoints: showCheckpoints
    };

    // Initialize when DOM is ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
