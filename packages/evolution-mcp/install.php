<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}
$core = dirname(__DIR__, 3);
if (!is_file($core.'/bootstrap.php')) {
    fwrite(STDERR, "Place in core/custom/packages/evolution-mcp first.\n");
    exit(1);
}
define('MODX_API_MODE', true);
define('IN_MANAGER_MODE', true);
define('IN_INSTALL_MODE', false);
require $core.'/bootstrap.php';
require __DIR__.'/bootstrap.php';
try {
    evo();
    (new EvolutionCMS\Mcp\Installer())->install();
    echo "Evolution MCP installed. Open Modules > Evolution MCP Settings to connect a client.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "MCP installation failed. Check database permissions.\n");
    exit(1);
}
