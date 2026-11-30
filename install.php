<?php
/** CLI-only installer. No public endpoint may change CMS configuration. */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Run php core/custom/packages/ai-assistant/install.php from the site directory.');
}
$corePath = dirname(__DIR__, 3);
if (!is_file($corePath . '/bootstrap.php')) {
    fwrite(STDERR, "Place this package in core/custom/packages/ai-assistant first.\n");
    exit(1);
}
define('MODX_API_MODE', true);
define('IN_MANAGER_MODE', true);
define('IN_INSTALL_MODE', false);
require $corePath . '/bootstrap.php';
require_once __DIR__ . '/bootstrap.php';
try {
    evo();
    (new EvolutionCMS\AiAssistant\Services\Installer())->install();
    echo "AI Assistant installed. Reload the manager and configure the API key.\n";
    echo "Configure your API key in Modules → AI Assistant Settings. Existing settings are preserved.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Installation failed: ' . $e->getMessage() . "\n");
    exit(1);
}
