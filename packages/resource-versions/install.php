<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
$core = dirname(__DIR__, 3);
if (!is_file($core . '/bootstrap.php')) { fwrite(STDERR, "Place the package in core/custom/packages/resource-versions.\n"); exit(1); }
define('MODX_API_MODE', true); define('IN_MANAGER_MODE', true); define('IN_INSTALL_MODE', false);
require $core . '/bootstrap.php'; require __DIR__ . '/bootstrap.php';
try {
    evo(); (new \EvolutionCMS\ResourceVersions\Installer())->install();
    echo "Resource Versions installed. Reload the resource editor.\n";
} catch (Throwable $e) { fwrite(STDERR, $e->getMessage() . "\n"); exit(1); }
