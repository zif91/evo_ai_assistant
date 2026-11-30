<?php
// Loaded by an Extras module descriptor, never as a public installation endpoint.
if (!defined('IN_MANAGER_MODE') || !IN_MANAGER_MODE || empty($_SESSION['mgrValidated']) || (int) ($_SESSION['mgrRole'] ?? 0) !== 1) {
    http_response_code(403); exit('Administrator access required');
}
// $packageName and $installerClass come only from the shipped module descriptor.
$root = MODX_BASE_PATH . 'core/custom/packages/' . $packageName;
require_once $root . '/bootstrap.php';
$_SESSION['evo_package_install_csrf'] ??= bin2hex(random_bytes(32));
$message = ''; $error = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['install_package'])) {
    if (!is_string($_POST['package_token'] ?? null) || !hash_equals($_SESSION['evo_package_install_csrf'], $_POST['package_token'])) {
        $error = 'CSRF: обновите страницу установщика.';
    } else {
        try { (new $installerClass())->install(); $message = 'Пакет установлен. Перезагрузите менеджер Evolution.'; }
        catch (Throwable $e) { $error = 'Не удалось установить пакет. Проверьте права на файлы, совместимость и журнал PHP.'; }
    }
}
$e = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<!doctype html><html lang="ru"><head><meta charset="utf-8"><title><?= $e($packageTitle) ?></title><style>body{font:16px system-ui;margin:40px;max-width:760px;line-height:1.6}button{padding:12px 20px;cursor:pointer}.error{color:#a00}.success{color:#17652a}</style></head><body>
<h1><?= $e($packageTitle) ?></h1><p>Evolution CE 3.1.31, PHP 8.1–8.4. Перед установкой сохраните резервную копию файлов сайта и базы данных.</p>
<?php if ($message): ?><p class="success"><?= $e($message) ?></p><?php endif ?><?php if ($error): ?><p class="error"><?= $e($error) ?></p><?php endif ?>
<p>Установщик создаст таблицы и зарегистрирует дополнение. Существующие настройки и история сохраняются. Composer и SSH для этого шага не нужны.</p>
<form method="post"><?= csrf_field() ?><input type="hidden" name="package_token" value="<?= $e($_SESSION['evo_package_install_csrf']) ?>"><button name="install_package" value="1">Установить / обновить пакет</button></form>
<p><?= $e($packageName === 'ai-assistant' ? 'После установки откройте Модули → AI Assistant Settings и настройте провайдера.' : 'После установки откройте существующий ресурс: вкладка «История версий». История начнёт собираться с последующих сохранений.') ?></p></body></html>
