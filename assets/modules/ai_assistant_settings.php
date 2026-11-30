<?php

use EvolutionCMS\AiAssistant\Services\ModelCatalog;
use EvolutionCMS\AiAssistant\Services\OpenCodeGo;
use EvolutionCMS\AiAssistant\Support\ManagerSecurity;
use Illuminate\Support\Facades\DB;

if (!defined('IN_MANAGER_MODE') || !IN_MANAGER_MODE || !ManagerSecurity::allowed()) {
    http_response_code(403);
    exit('Administrator access required');
}
$escape = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$error = '';
$success = false;
$names = ['provider', 'api_key', 'api_url', 'model', 'opencode_go_api_key'];
$values = [];
foreach ($names as $name) {
    $values[$name] = DB::table('system_settings')->where('setting_name', 'ai_assistant_' . $name)->value('setting_value') ?? '';
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!ManagerSecurity::validToken($_POST['_ai_token'] ?? null)) {
        $error = 'CSRF token mismatch. Reload settings.';
    } elseif (isset($_POST['save'])) {
        $provider = $_POST['provider'] ?? '';
        $url = $provider === 'opencode_go' ? OpenCodeGo::BASE_URL : rtrim(trim($_POST['api_url'] ?? ''), '/');
        $model = trim($_POST['model'] ?? '');
        $key = trim($_POST['api_key'] ?? '');
        if (!in_array($provider, ['openai', 'anthropic', 'opencode_go'], true) || !$model || strlen($model) > 200
            || !filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https'
            || parse_url($url, PHP_URL_USER) || parse_url($url, PHP_URL_QUERY) || parse_url($url, PHP_URL_FRAGMENT)) {
            $error = 'Choose a provider, enter a model ID and a valid HTTPS API base URL.';
        } else {
            $keyName = $provider === 'opencode_go' ? 'opencode_go_api_key' : 'api_key';
            if ($key !== '') $values[$keyName] = $key;
            $values['provider'] = $provider;
            $values['model'] = $model;
            // Keep the other connection's URL and credential when switching providers.
            if ($provider !== 'opencode_go') $values['api_url'] = $url;
            DB::transaction(function () use ($values) {
                foreach ($values as $name => $value) {
                    DB::table('system_settings')->updateOrInsert(['setting_name' => 'ai_assistant_' . $name], ['setting_value' => $value]);
                }
            });
            evo()->clearCache('full');
            $success = true;
        }
    }
}
$worker = \EvolutionCMS\AiAssistant\Services\JobService::workerStatus();
$catalogProvider = !$error && ManagerSecurity::validToken($_POST['_ai_token'] ?? null) ? ($_POST['provider'] ?? $values['provider']) : $values['provider'];
$isGo = $catalogProvider === 'opencode_go';
$catalog = (new ModelCatalog($catalogProvider))->get(isset($_POST['refresh']) && !$error);
$keySaved = ['openai' => (bool) $values['api_key'], 'anthropic' => (bool) $values['api_key'], 'opencode_go' => (bool) $values['opencode_go_api_key']];
?>
<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>AI Assistant Settings</title>
<style>body{font:15px system-ui;background:#f5f5f5;margin:24px;color:#222}.container{max-width:800px;margin:auto;background:white;padding:28px;border-radius:12px}label{display:block;margin-top:20px;font-weight:600}input,select{box-sizing:border-box;width:100%;padding:10px;margin:6px 0;border:1px solid #ccc;border-radius:6px}button{padding:10px 18px;background:#6366f1;color:white;border:0;border-radius:6px;cursor:pointer;margin-top:18px}small{color:#666}.error{color:#b91c1c}.success{color:#15803d}</style></head>
<body><main class="container"><h1>AI Assistant</h1>
<?php if ($error): ?><p class="error"><?= $escape($error) ?></p><?php endif ?>
<?php if ($success): ?><p class="success">Настройки сохранены, кеш CMS очищен.</p><?php endif ?>
<p>OpenRouter и другие API с форматом OpenAI Chat Completions; также прямой Anthropic Messages API и OpenCode Go. Доступ к ассистенту имеют администраторы CMS.</p>
<section style="padding:16px;border:1px solid <?= $worker['available'] ? '#86efac' : '#fbbf24' ?>;border-radius:8px;background:<?= $worker['available'] ? '#f0fdf4' : '#fffbeb' ?>">
<strong><?= $worker['available'] ? 'Cron-воркер доступен' : 'Cron-воркер не обнаружен' ?></strong>
<?php if ($worker['available']): ?>
<p>Новые задания выполняются в фоне. Панель показывает сохранённый прогресс; её можно закрыть.</p>
<?php else: ?>
<p>Без воркера большие задачи могут прерываться по таймауту хостинга. Используйте быстрые модели и дробите задачу на части. Выполнение идёт пошагово, пока открыта панель; после перезагрузки можно продолжить.</p>
<?php endif ?>
<p>Последний сигнал: <?= $worker['last_seen'] ? $escape(gmdate('Y-m-d H:i:s', $worker['last_seen'])) . ' UTC' : 'ещё не получен' ?>. Статус считается актуальным 7 минут; обновите страницу для проверки.</p>
<a href="<?= $escape($worker['instructions_url']) ?>" target="_blank" rel="noopener noreferrer">Инструкция по настройке cron-воркера</a>
</section>
<form method="post">
<?= csrf_field()->toHtml() ?>
<input type="hidden" name="_ai_token" value="<?= $escape(ManagerSecurity::token()) ?>">
<label for="provider">Протокол API</label><select name="provider" id="provider">
<option value="openai" <?= $catalogProvider === 'openai' ? 'selected' : '' ?>>OpenRouter / OpenAI-compatible</option>
<option value="anthropic" <?= $catalogProvider === 'anthropic' ? 'selected' : '' ?>>Anthropic (прямой API)</option>
<option value="opencode_go" <?= $isGo ? 'selected' : '' ?>>OpenCode Go</option></select>
<p id="go-help">OpenCode Go: войдите в <a href="https://opencode.ai/docs/console/harnesses/#get-an-api-key" target="_blank" rel="noopener noreferrer">OpenCode Console и создайте API-ключ</a> для рабочего пространства с подпиской Go. Введите его ниже. Go предназначен для coding-агентов; применимость контентных задач уточняйте у сервиса. Лимиты и Extra Usage управляются в Console.</p>
<label for="api_url">API Base URL</label><input type="url" id="api_url" name="api_url" required value="<?= $escape($values['api_url']) ?>">
<small>OpenRouter: https://openrouter.ai/api/v1 · OpenAI: https://api.openai.com/v1. Для прямого Anthropic используется фиксированный https://api.anthropic.com/v1/messages.</small>
<label for="api_key">API Key</label><input type="password" id="api_key" name="api_key" autocomplete="new-password" placeholder="<?= ($keySaved[$catalogProvider] ?? false) ? 'Ключ сохранён — оставьте пустым, чтобы не менять' : 'Введите ключ' ?>">
<label for="catalog">Каталог <?= $isGo ? 'OpenCode Go' : 'OpenRouter' ?>: модели с вызовом инструментов</label>
<select id="catalog"><option value="">Выберите модель или введите ID ниже</option>
<?php foreach ($catalog['models'] as $item): ?>
<option value="<?= $escape($item['id']) ?>"><?= $escape($isGo ? $item['name'] . ' · ' . $item['id'] : $item['name'] . ' · $' . $item['prompt_per_million'] . ' / $' . $item['completion_per_million'] . ' за 1M токенов') ?></option>
<?php endforeach ?></select>
<small><?= $isGo ? 'Доступ и квоты зависят от подписки и политик рабочего пространства Go.' : 'Цены: вход / выход.' ?> Снимок каталога: <?= $escape(gmdate('Y-m-d H:i', $catalog['fetched_at'])) ?> UTC. <?= $catalog['stale'] ? 'Каталог сейчас недоступен: показан сохранённый список.' : 'Каталог обновляется раз в сутки.' ?></small>
<label for="model">Model ID</label><input type="text" id="model" name="model" required value="<?= $escape(($catalogProvider === $values['provider'] ? $values['model'] : '')) ?>">
<small>Для прямых API укажите ID провайдера без префикса OpenRouter. Произвольный ID сохраняется, даже если его нет в каталоге.</small>
<button type="submit" name="save" value="1">Сохранить</button>
<button id="refresh" type="submit" name="refresh" value="1" formnovalidate>Обновить каталог</button>
</form></main>
<script>
const provider = document.getElementById('provider'), url = document.getElementById('api_url'), key = document.getElementById('api_key');
const saved = <?= json_encode($keySaved) ?>, goBase = <?= json_encode(OpenCodeGo::BASE_URL) ?>, otherBase = <?= json_encode($values['api_url'], JSON_HEX_TAG | JSON_HEX_AMP) ?>;
function connection() {
    const go = provider.value === 'opencode_go';
    url.value = go ? goBase : otherBase; url.readOnly = go;
    document.getElementById('go-help').hidden = !go;
    key.placeholder = saved[provider.value] ? 'Ключ сохранён — оставьте пустым, чтобы не менять' : 'Введите ключ';
}
connection();
provider.addEventListener('change', function() {
    key.value = ''; connection();
    // The refresh POST changes only the displayed catalog; it never saves settings.
    document.getElementById('refresh').click();
});
document.getElementById('catalog').addEventListener('change',function(){
    if(this.value){document.getElementById('model').value=this.value;
        if(provider.value !== 'opencode_go'){ provider.value='openai'; url.value='https://openrouter.ai/api/v1'; }
    }
});
</script>
</body></html>
