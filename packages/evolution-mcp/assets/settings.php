<?php

use EvolutionCMS\Mcp\Installer;
use EvolutionCMS\Mcp\Protocol;
use EvolutionCMS\Mcp\ToolError;
use EvolutionCMS\Mcp\WebConfig;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

if (!defined('IN_MANAGER_MODE') || !IN_MANAGER_MODE) {
    http_response_code(403);
    return;
}
if (PHP_VERSION_ID < 80100 || !extension_loaded('mbstring')) {
    echo 'Для Evolution MCP нужны PHP 8.1 или новее и расширение mbstring. Версию PHP можно выбрать в панели хостинга.';
    return;
}
require_once dirname(__DIR__).'/bootstrap.php';
$userId = WebConfig::manager();
if (!$userId || (int) DB::table('user_attributes')->where('internalKey', $userId)->value('role') !== 1) {
    http_response_code(403);
    echo 'Для настройки MCP войдите в Evolution как администратор.';
    return;
}

$escape = [WebConfig::class, 'escape'];
$installed = DB::table('system_settings')->where('setting_name', 'mcp_installed_version')->value('setting_value') === Protocol::VERSION;
$config = WebConfig::get();
$address = $config['url'] ?: WebConfig::suggestedUrl(MODX_SITE_URL);
$selectedScopes = $config['scopes'];
$sections = implode(', ', array_filter($config['roots'], 'is_int'));
$error = '';
$success = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    try {
        if (!WebConfig::validCsrf($_POST['_mcp_token'] ?? null)) {
            throw new ToolError('invalid_request', 'Обновите страницу и повторите действие.');
        }
        $action = $_POST['mcp_action'] ?? '';
        if ($action === 'save') {
            $address = is_string($_POST['public_url'] ?? null) ? rtrim(trim($_POST['public_url']), '/') : '';
            $selectedScopes = $_POST['scopes'] ?? [];
            $sections = is_string($_POST['roots'] ?? null) ? $_POST['roots'] : '';
            $roots = WebConfig::parseRoots($_POST['roots'] ?? null);
            if (!$installed) {
                (new Installer())->install();
                $installed = true;
            }
            WebConfig::save($address, $selectedScopes, $roots);
            $success = 'Настройки сохранены.';
        } elseif ($action === 'disable') {
            WebConfig::disable();
            $success = 'Подключение выключено. Выданные разрешения отозваны.';
        } elseif ($action === 'revoke' && is_string($_POST['grant'] ?? null)) {
            DB::table('mcp_oauth_grants')->where('id', $_POST['grant'])->update(['revoked_at' => time()]);
            $success = 'Доступ приложения отозван.';
        }
    } catch (ToolError $exception) {
        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        error_log('Evolution MCP: unable to update manager settings ('.get_class($exception).').');
        $error = 'Не удалось сохранить настройки. Проверьте права CMS на запись в core/custom/config/app/providers и создание таблиц в базе сайта. Затем повторите действие.';
    }
    $config = WebConfig::get();
}
$grants = Schema::hasTable('mcp_oauth_grants')
    ? DB::table('mcp_oauth_grants as g')->leftJoin('mcp_oauth_clients as c', 'c.id', '=', 'g.client_id')
        ->whereNull('g.revoked_at')->orderByDesc('g.created_at')->limit(100)->get(['g.id','g.user_id','g.scopes','c.name'])
    : [];
$labels = ['read' => 'Читать страницы и историю','edit' => 'Создавать и редактировать страницы','publish' => 'Публиковать и снимать с публикации','trash' => 'Перемещать в корзину и возвращать','restore' => 'Восстанавливать версии (требует редактирования)'];
$tokenFields = csrf_field()->toHtml().'<input type="hidden" name="_mcp_token" value="'.$escape(WebConfig::csrf()).'">';
?>
<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Evolution MCP</title>
<style>
*{box-sizing:border-box}body{font:16px/1.5 system-ui,sans-serif;color:#233447;background:#f5f7fa;margin:0;padding:clamp(12px,4vw,36px)}main{max-width:700px;margin:auto;background:#fff;border:1px solid #d4dce4;border-radius:12px;padding:clamp(16px,4vw,32px)}h1,h2,p{margin:0 0 .7em}h2{font-size:1.16rem}section{margin:1.6em 0 0}button,summary{cursor:pointer}label,summary{display:block;margin:.65em 0}summary{display:list-item;font-weight:600}input[type=url],input[type=text]{font:inherit;width:100%;padding:.5em;border:1px solid #8797a4;border-radius:5px}button{font:inherit;border:1px solid #8e9caa;border-radius:6px;background:white;padding:.45em .85em;color:inherit}.primary{background:#174d72;border-color:#174d72;color:white}small{display:block;color:#515e69}details{border-top:1px solid #d6dde3;margin:1em 0;padding-top:.4em}.ok{color:#17683c}.error{color:#a32929}.actions{display:flex;flex-wrap:wrap;gap:.55em;margin-top:.7em}ul{padding-left:1.25em}li{margin:.55em 0}a{color:#16557d}output{display:block;margin-top:.5em}
</style></head>
<body><main>
<h1>Evolution MCP</h1>
<?php if ($error): ?><p role="alert" class="error"><?= $escape($error) ?></p><?php endif ?>
<?php if ($success): ?><p role="status" class="ok"><?= $escape($success) ?></p><?php endif ?>
<?php if ($config['enabled']): ?>
<section aria-labelledby="connect"><h2 id="connect">Подключить приложение</h2>
<p>Вставьте этот адрес в настройки MCP-клиента, выберите OAuth и подтвердите доступ под своим обычным логином Evolution.</p>
<label>URL для ChatGPT, Codex или Claude<input id="endpoint" type="url" readonly value="<?= $escape($config['resource']) ?>"></label>
<div class="actions"><button type="button" id="copy" hidden>Скопировать URL</button><button type="button" id="check" hidden data-resource="<?= $escape($config['resource_metadata']) ?>" data-server="<?= $escape($config['authorization_metadata']) ?>" data-issuer="<?= $escape($config['issuer']) ?>">Проверить подключение</button></div>
<output id="result" aria-live="polite"></output></section>
<?php else: ?>
<p>Подключите ChatGPT, Codex или Claude к страницам сайта через HTTPS. Для входа подойдёт ваш обычный логин Evolution.</p>
<?php endif ?>
<section><h2><?= $config['enabled'] ? 'Настройки доступа' : 'Включить подключение' ?></h2>
<form method="post"><?= $tokenFields ?>
<label>Публичный адрес сайта для MCP<input type="url" name="public_url" value="<?= $escape($address) ?>" placeholder="https://example.ru/evolution-mcp" required></label>
<?php if (!$config['enabled']): ?><small>Проверьте домен. По умолчанию приложению доступно только чтение страниц, видимых пользователю в менеджере.</small><?php endif ?>
<details <?= $error ? 'open' : '' ?>><summary>Права и разделы сайта</summary>
<?php foreach ($labels as $scope => $label): ?>
<label><input type="checkbox" name="scopes[]" value="<?= $scope ?>" <?= is_array($selectedScopes) && in_array($scope, $selectedScopes, true) ? 'checked' : '' ?>> <?= $escape($label) ?></label>
<?php endforeach ?>
<small>Правка опубликованной страницы сразу меняет текст на сайте. При подключении пользователь подтвердит выбранные права.</small>
<label>Ограничить разделами (ID через запятую)<input type="text" name="roots" value="<?= $escape($sections) ?>" placeholder="15, 28"></label><small>Пустое поле разрешает работать со всеми разделами в пределах прав пользователя.</small>
</details>
<button class="primary" name="mcp_action" value="save"><?= $config['enabled'] ? 'Сохранить настройки' : 'Включить MCP' ?></button>
</form></section>
<?php if (count($grants)): ?>
<section><h2>Приложения с доступом</h2><ul>
<?php foreach ($grants as $grant): ?>
<li><form method="post"><?= $tokenFields ?><strong><?= $escape($grant->name) ?></strong> · пользователь №<?= (int)$grant->user_id ?>
<small><?= $escape(implode(', ', array_map(static fn ($key) => $labels[$key] ?? $key, json_decode($grant->scopes, true)))) ?></small>
<input type="hidden" name="grant" value="<?= $escape($grant->id) ?>"><button name="mcp_action" value="revoke">Отозвать доступ</button></form></li>
<?php endforeach ?>
</ul></section><?php endif ?>
<?php if ($config['enabled']): ?><details><summary>Выключить MCP</summary><p>Все подключённые по HTTPS приложения потеряют доступ. Для повторного подключения потребуется новое согласие.</p>
<form method="post"><?= $tokenFields ?><button name="mcp_action" value="disable">Выключить и отозвать доступ</button></form></details><?php endif ?>
<p><a href="https://github.com/zif91/evo_ai_assistant/tree/main/packages/evolution-mcp">Инструкция по подключению</a></p>
</main>
<?php if ($config['enabled']): ?><script>
const endpoint = document.querySelector('#endpoint'), copy = document.querySelector('#copy'), check = document.querySelector('#check'), result = document.querySelector('#result');
copy.hidden = false;
copy.onclick = async () => {
    try { await navigator.clipboard.writeText(endpoint.value); result.textContent = 'URL скопирован.'; }
    catch { endpoint.select(); result.textContent = 'Адрес выделен. Скопируйте его сочетанием клавиш.'; }
};
check.hidden = false;
check.onclick = async () => {
    check.disabled = true;
    const controller = new AbortController(), timer = setTimeout(() => controller.abort(), 8000);
    const options = {credentials: 'omit', redirect: 'error', cache: 'no-store', signal: controller.signal};
    try {
        if (new URL(endpoint.value).origin !== location.origin) throw Error('Проверку нужно запускать из менеджера на том же публичном адресе, что и MCP.');
        result.textContent = 'Проверяем ответ сайта…';
        const response = await fetch(endpoint.value, options);
        if (response.status !== 401 || !(response.headers.get('WWW-Authenticate') || '').includes('resource_metadata="' + check.dataset.resource + '"')) throw Error('Маршрут MCP не вернул ожидаемый запрос авторизации. Проверьте адрес и маршрутизацию сайта.');
        const metadata = async (url) => {
            const response = await fetch(url, options);
            if (!response.ok || !(response.headers.get('Content-Type') || '').includes('application/json')) throw Error('Метаданные OAuth недоступны. Проверьте обработку /.well-known/ по инструкции.');
            return await response.json();
        };
        const resource = await metadata(check.dataset.resource), server = await metadata(check.dataset.server);
        if (resource.resource !== endpoint.value || !resource.authorization_servers?.includes(check.dataset.issuer) || server.issuer !== check.dataset.issuer || !server.code_challenge_methods_supported?.includes('S256')) throw Error('Адреса в метаданных OAuth не совпадают с настройкой сайта.');
        result.textContent = 'Сайт ответил. Маршрут MCP и оба адреса OAuth доступны из вашего браузера.';
    } catch (error) { result.textContent = error.name === 'AbortError' ? 'Сайт не ответил за 8 секунд.' : error.message; }
    finally { clearTimeout(timer); check.disabled = false; }
};
</script><?php endif ?>
</body></html>
