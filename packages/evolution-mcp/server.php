<?php

/** STDIO only. The process owner/SSH identity is the authentication boundary. */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}
$options = getopt('', ['user:','scopes:','roots:']);
if (!isset($options['user']) || !ctype_digit((string)$options['user']) || (int)$options['user'] < 1) {
    fwrite(STDERR, "Required: --user=MANAGER_ID [--scopes=read,edit,publish,trash,restore] [--roots=10,20]\n");
    exit(1);
}
$core = dirname(__DIR__, 3);
if (!is_file($core.'/bootstrap.php')) {
    fwrite(STDERR, "Install in core/custom/packages/evolution-mcp first.\n");
    exit(1);
}
error_reporting(E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR);
ini_set('display_errors', '0');
ini_set('log_errors', '0');
define('EVO_CLI_USER', (int)$options['user']);
define('MODX_API_MODE', true);
define('IN_MANAGER_MODE', true);
define('IN_INSTALL_MODE', false);
$level = ob_get_level();
ob_start();
try {
    require $core.'/bootstrap.php';
    require __DIR__.'/bootstrap.php';
    evo();
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }$_SESSION = [];
    $roots = isset($options['roots']) ? explode(',', $options['roots']) : [];
    foreach ($roots as $root) {
        if (!ctype_digit($root) || (int)$root < 1) {
            throw new InvalidArgumentException('Invalid root IDs');
        }
    }
    $principal = new EvolutionCMS\Mcp\Principal((int)$options['user'], explode(',', $options['scopes'] ?? 'read'), array_map('intval', $roots));
    $principal->run(static fn () => null);
    while (ob_get_level() > $level) {
        ob_end_clean();
    }
    (new EvolutionCMS\Mcp\Protocol($principal, new EvolutionCMS\Mcp\Content($principal)))->run();
} catch (Throwable $e) {
    while (ob_get_level() > $level) {
        ob_end_clean();
    }fwrite(STDERR, "MCP cannot start. Check installation, CLI user, scopes, roots and database access.\n");
    exit(1);
}
