<?php
// Native provider config can load the package before composer dump-autoload.
spl_autoload_register(static function (string $class): void {
    $prefix = 'EvolutionCMS\\AiAssistant\\';
    if (str_starts_with($class, $prefix)) {
        $path = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($path)) require_once $path;
    }
});
