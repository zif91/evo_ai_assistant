<?php
spl_autoload_register(static function (string $class): void {
    $prefix = 'EvolutionCMS\\ResourceVersions\\';
    if (str_starts_with($class, $prefix)) {
        $path = __DIR__ . '/src/' . substr($class, strlen($prefix)) . '.php';
        if (is_file($path)) require_once $path;
    }
});
