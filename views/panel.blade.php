<!DOCTYPE html>
<html lang="{{ config('global.manager_language', 'en') }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $translations['title'] }}</title>
    <link rel="stylesheet" href="{{ $config['assetUrl'] . '/css/panel.css?v=' . $config['assetVersion'] }}">
</head>
<body>
    <div id="ai-assistant-panel" class="ai-panel" data-config='@json($config)'>
        <!-- Header -->
        <header class="ai-panel-header">
            <div class="ai-panel-title">
                <svg class="ai-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M12 2a10 10 0 0 1 10 10 10 10 0 0 1-10 10A10 10 0 0 1 2 12 10 10 0 0 1 12 2z"/>
                    <circle cx="12" cy="10" r="3"/>
                    <path d="M7 20.662V19a2 2 0 0 1 2-2h6a2 2 0 0 1 2 2v1.662"/>
                </svg>
                <div><span>{{ $translations['title'] }}</span><small class="ai-panel-subtitle">Evolution CMS</small></div>
            </div>
            <div class="ai-panel-actions">
                <button type="button" class="ai-btn-icon" id="ai-btn-history" title="{{ $translations['checkpoints'] }}" aria-label="{{ $translations['checkpoints'] }}">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <polyline points="1 4 1 10 7 10"/>
                        <path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"/>
                    </svg>
                </button>
                <button type="button" class="ai-btn-icon" id="ai-btn-clear" title="{{ $translations['clear'] }}" aria-label="{{ $translations['clear'] }}">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M3 6h18M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>
                    </svg>
                </button>
            </div>
        </header>

        @if(!$config['isConfigured'])
        <!-- Not Configured Warning -->
        <div class="ai-not-configured">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <circle cx="12" cy="12" r="10"/>
                <line x1="12" y1="8" x2="12" y2="12"/>
                <line x1="12" y1="16" x2="12.01" y2="16"/>
            </svg>
            <p>{{ $translations['not_configured'] }}</p>
        </div>
        @endif

        <!-- Messages Container -->
        <main class="ai-messages" id="ai-messages" aria-label="Переписка с ассистентом" tabindex="0">
            <!-- Welcome message -->
            <div class="ai-message ai-message-assistant ai-welcome">
                <div class="ai-message-avatar">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M12 2a10 10 0 0 1 10 10 10 10 0 0 1-10 10A10 10 0 0 1 2 12 10 10 0 0 1 12 2z"/>
                        <circle cx="12" cy="10" r="3"/>
                    </svg>
                </div>
                <div class="ai-message-content">
                    <h1>Чем помочь с сайтом?</h1><p>Найду страницу, проверю SEO или подготовлю статью из документа.</p>
                    <p class="ai-message-hint">Начните с задачи или выберите пример</p>
                    <ul class="ai-suggestions-list">
                        <li><button type="button" data-prompt="Найди все опубликованные страницы">Поиск страниц</button></li>
                        <li><button type="button" data-prompt="Проанализируй SEO страницы #1">SEO анализ</button></li>
                        <li><button type="button" data-prompt="Покажи все TV переменные">Просмотр TV</button></li>
                        <li><button type="button" data-prompt="Покажи список шаблонов">Список шаблонов</button></li>
                    </ul>
                </div>
            </div>
        </main>

        <!-- Checkpoints Panel -->
        <div class="ai-checkpoints-panel" id="ai-checkpoints-panel" style="display: none;">
            <div class="ai-checkpoints-header">
                <h3>{{ $translations['checkpoints'] }}</h3>
                <button type="button" class="ai-btn-icon" id="ai-close-checkpoints" aria-label="Закрыть точки восстановления">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <line x1="18" y1="6" x2="6" y2="18"/>
                        <line x1="6" y1="6" x2="18" y2="18"/>
                    </svg>
                </button>
            </div>
            <div class="ai-checkpoints-list" id="ai-checkpoints-list">
                <!-- Checkpoints will be loaded here -->
            </div>
        </div>

        <footer class="ai-compose">
            <div class="ai-compose-inner">
                <section class="ai-job-status" id="ai-job-status" aria-label="Состояние задания" hidden>
                    <div class="ai-job-body">
                        <div class="ai-typing" id="ai-typing" style="display: none;" aria-hidden="true"><div class="ai-typing-dots"><span></span><span></span><span></span></div></div>
                        <div class="ai-job-copy"><strong id="ai-job-title">Выполняю задание</strong><div class="ai-job-progress" id="ai-job-progress" role="status" aria-live="polite"></div></div>
                    </div>
                    <div class="ai-job-actions">
                        <button type="button" class="ai-btn-secondary" id="ai-job-stop" hidden>Остановить</button>
                        <button type="button" class="ai-btn-secondary" id="ai-job-retry" hidden>Повторить AI-шаг</button>
                    </div>
                </section>
                <div class="ai-composer-box">
                    <div class="ai-documents" id="ai-documents" @if(!$config['documentsEnabled']) hidden @endif>
                        <div class="ai-document-toolbar">
                            <button type="button" id="ai-attach" class="ai-attachment-btn"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m21 11-8.5 8.5a6 6 0 0 1-8.5-8.5L13 2.5a4 4 0 0 1 5.7 5.7l-8.5 8.5a2 2 0 0 1-2.9-2.9L15 6.2"/></svg>Файлы</button>
                            <input type="file" id="ai-file-input" accept=".docx,.txt,.md,.csv,.json,.html,.htm" multiple hidden>
                            <details class="ai-google-details"><summary>Google Docs</summary><div class="ai-google-import">
                                <input id="ai-google-url" type="url" aria-label="Ссылка Google Docs" placeholder="https://docs.google.com/document/d/…">
                                <button type="button" id="ai-import-google">Добавить</button>
                            </div></details>
                            <details class="ai-library-details"><summary>Библиотека <span id="ai-document-count"></span></summary><div id="ai-document-library"></div></details>
                        <details class="ai-document-help"><summary aria-label="Форматы и конфиденциальность" title="Форматы и конфиденциальность">?</summary><small>DOCX, TXT, MD, CSV, JSON, HTML. До 5 МБ на файл, до 8 документов в запросе. При отправке выбранный AI-провайдер сможет читать прикреплённые документы.</small></details>
                        </div>
                        <div id="ai-document-selected" class="ai-document-selected" aria-live="polite"></div>
                        <div id="ai-document-status" role="status"></div>
                    </div>

                    <!-- Input Area -->
                    <div class="ai-input-area">
                        <div class="ai-input-wrapper">
                            <textarea
                                id="ai-input"
                                placeholder="{{ $translations['placeholder'] }}"
                                rows="1"
                                aria-label="{{ $translations['placeholder'] }}"
                                @if(!$config['isConfigured']) disabled @endif
                            ></textarea>
                            <button
                                type="button"
                                class="ai-btn-send"
                                id="ai-btn-send"
                                aria-label="{{ $translations['send'] }}"
                                title="{{ $translations['send'] }}"
                                @if(!$config['isConfigured']) disabled @endif
                            >
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <line x1="22" y1="2" x2="11" y2="13"/>
                                    <polygon points="22 2 15 22 11 13 2 9 22 2"/>
                                </svg>
                            </button>
                        </div>
                    </div>
                </div>
                <p class="ai-compose-hint">Enter — отправить<span> · Shift + Enter — новая строка</span></p>
            </div>
        </footer>
    </div>

    <script>
        window.AiAssistantConfig = @json($config);
        window.AiAssistantTranslations = @json($translations);
    </script>
    <script src="{{ $config['assetUrl'] . '/js/panel.js?v=' . $config['assetVersion'] }}"></script>
</body>
</html>
