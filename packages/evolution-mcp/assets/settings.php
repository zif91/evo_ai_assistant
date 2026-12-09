<?php
use EvolutionCMS\Mcp\WebConfig;
use EvolutionCMS\Mcp\Principal;
use Illuminate\Support\Facades\DB;

if (!defined('IN_MANAGER_MODE') || !IN_MANAGER_MODE || !WebConfig::manager() || (int)DB::table('user_attributes')->where('internalKey', $_SESSION['mgrInternalKey'])->value('role') !== 1) {
    http_response_code(403);
    exit('Administrator access required');
}
$escape = [WebConfig::class,'escape'];
$error = '';
$success = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!WebConfig::validCsrf($_POST['_mcp_token'] ?? null)) {
        $error = 'Обновите страницу: проверка CSRF не пройдена.';
    } elseif (isset($_POST['revoke']) && is_string($_POST['revoke'])) {
        DB::table('mcp_oauth_grants')->where('id', $_POST['revoke'])->update(['revoked_at' => time()]);
        $success = 'Доступ приложения отозван.';
    } elseif (isset($_POST['save'])) {
        $url = is_string($_POST['public_url'] ?? null) ? rtrim(trim($_POST['public_url']), '/') : '';
        $p = parse_url($url);
        $valid = $p && filter_var($url, FILTER_VALIDATE_URL) && !isset($p['user']) && !isset($p['pass']) && !isset($p['query']) && !isset($p['fragment']) && str_ends_with($p['path'] ?? '', '/evolution-mcp') && (($p['scheme'] ?? '') === 'https' || (($p['scheme'] ?? '') === 'http' && in_array($p['host'] ?? '', ['localhost','127.0.0.1','[::1]'], true)));
        $scopes = $_POST['scopes'] ?? [];
        $rootsText = $_POST['roots'] ?? '';
        $roots = [];
        if (!is_array($scopes) || !$scopes || array_diff($scopes, Principal::SCOPES)) {
            $error = 'Выберите доступные права.';
        } elseif (in_array('restore', $scopes, true) && !in_array('edit', $scopes, true)) {
            $error = 'Для восстановления версий включите также редактирование.';
        } elseif (!$valid) {
            $error = 'Укажите HTTPS-адрес вида https://example.com/evolution-mcp. HTTP разрешён только для локального теста.';
        } elseif (!is_string($rootsText) || strlen($rootsText) > 500) {
            $error = 'Некорректный список ID разделов.';
        } else {
            foreach (array_filter(array_map('trim', explode(',', $rootsText))) as $root) {
                if (!ctype_digit($root) || (int)$root < 1 || !DB::table('site_content')->where('id', (int)$root)->where('deleted', 0)->exists()) {
                    $error = 'Корневые ресурсы должны существовать и не быть удалены.';
                    break;
                }$roots[] = (int)$root;
            }
            if (!$error) {
                DB::transaction(function () use ($url, $scopes, $roots) {
                    foreach (['mcp_public_url' => $url,'mcp_http_enabled' => isset($_POST['enabled']) ? '1' : '0','mcp_allowed_scopes' => json_encode(array_values(array_unique($scopes))),'mcp_roots' => json_encode(array_values(array_unique($roots)))] as $name => $value) {
                        DB::table('system_settings')->where('setting_name', $name)->update(['setting_value' => $value]);
                    }
                });
                evo()->clearCache('full');
                $success = 'Настройки сохранены.';
            }
        }
    }
}
$c = WebConfig::get();
$grants = DB::table('mcp_oauth_grants as g')->leftJoin('mcp_oauth_clients as c', 'c.id', '=', 'g.client_id')->orderByDesc('g.created_at')->limit(100)->get(['g.id','g.user_id','g.scopes','g.roots','g.created_at','g.revoked_at','c.name']);
?>
<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Evolution MCP</title><style>body{font:15px/1.6 system-ui;background:#f6f7f9;color:#252b38;margin:24px}main{max-width:850px;margin:auto;background:#fff;border:1px solid #e2e5ec;border-radius:12px;padding:28px}h1{margin-top:0}label{display:block;margin:12px 0}input:not([type=checkbox]){display:block;box-sizing:border-box;width:100%;padding:10px;border:1px solid #ccd1da;border-radius:6px}button{padding:8px 14px;border:1px solid #7137d5;border-radius:7px;background:#7137d5;color:#fff;cursor:pointer}.error{color:#a32134}.success{color:#176f46}small{color:#626a7b}code{overflow-wrap:anywhere}table{border-collapse:collapse;width:100%;font-size:13px}td,th{text-align:left;border-bottom:1px solid #e2e5ec;padding:9px;overflow-wrap:anywhere}.table-wrap{overflow:auto}</style></head><body><main>
<h1>Evolution MCP</h1><p>Подключение AI-клиента к страницам и TV сайта. STDIO/SSH работает независимо от этих настроек. Здесь включается HTTPS-доступ через OAuth.</p>
<?php if ($error):?><p class="error"><?=$escape($error)?></p><?php endif?>
<?php if ($success):?><p class="success"><?=$escape($success)?></p><?php endif?>
<form method="post"><?=csrf_field()->toHtml()?><input type="hidden" name="_mcp_token" value="<?=$escape(WebConfig::csrf())?>">
<label><input type="checkbox" name="enabled" value="1" <?=$c['enabled'] ? 'checked' : ''?>> Включить HTTPS MCP</label>
<label>Публичный адрес<input type="url" name="public_url" required value="<?=$escape($c['url'])?>" placeholder="https://example.com/evolution-mcp"></label><small>Фиксированный адрес вашего сайта. Он используется для OAuth; не подставляйте адрес прокси или другой установки.</small>
<h2>Доступные права</h2><p>Это верхний предел для приложений. При подключении пользователь отдельно подтверждает права, а обычные ограничения его роли продолжают действовать.</p>
<?php foreach (['read' => 'Чтение страниц и истории','edit' => 'Создание и редактирование','publish' => 'Публикация и снятие','trash' => 'Корзина и возврат','restore' => 'Восстановление версий'] as $scope => $label):?>
<label><input type="checkbox" name="scopes[]" value="<?=$scope?>" <?=in_array($scope, $c['scopes'], true) ? 'checked' : ''?>> <?=$escape($label)?></label>
<?php endforeach?>
<label>Разделы сайта: ID корневых страниц через запятую<input name="roots" value="<?=$escape(implode(',', $c['roots']))?>"></label><small>Пустое поле — все ресурсы, к которым у пользователя есть доступ в менеджере. Можно дополнительно сузить разделы при подключении приложения.</small><p><button name="save" value="1">Сохранить</button></p>
</form>
<h2>URL для ChatGPT и других MCP-клиентов</h2><p><code><?=$escape($c['resource'])?></code></p><p>Выберите авторизацию OAuth. Клиент выполнит регистрацию и предложит подтвердить доступ в менеджере Evolution. <a href="https://github.com/zif91/evo_ai_assistant/tree/main/packages/evolution-mcp" target="_blank" rel="noopener noreferrer">Инструкция</a>.</p>
<h2>Подключённые приложения</h2><p>Последние 100 разрешений. Отзыв немедленно блокирует access- и refresh-токены этого подключения.</p><div class="table-wrap"><table><thead><tr><th>Приложение</th><th>Пользователь</th><th>Права / разделы</th><th>Доступ</th></tr></thead><tbody>
<?php foreach ($grants as $grant):?><tr><td><?=$escape($grant->name)?><br><small><?=$escape(gmdate('Y-m-d H:i', (int)$grant->created_at))?> UTC</small></td><td>#<?=$escape($grant->user_id)?></td><td><?=$escape(implode(', ', json_decode($grant->scopes, true)))?><br><small><?=$escape($grant->roots)?></small></td><td><?php if ($grant->revoked_at !== null):?>Отозван<?php else:?><form method="post"><?=csrf_field()->toHtml()?><input type="hidden" name="_mcp_token" value="<?=$escape(WebConfig::csrf())?>"><button name="revoke" value="<?=$escape($grant->id)?>">Отозвать</button></form><?php endif?></td></tr><?php endforeach?>
</tbody></table></div></main></body></html>
