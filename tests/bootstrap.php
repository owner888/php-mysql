<?php

declare(strict_types=1);

$root = dirname(__DIR__);
if (is_file($root . '/vendor/autoload.php')) {
    require_once $root . '/vendor/autoload.php';
}

spl_autoload_register(static function (string $class) use ($root): void {
    foreach (['Owner888\\Mysql\\Test\\' => '/tests/', 'Owner888\\Mysql\\' => '/src/'] as $prefix => $directory) {
        if (!str_starts_with($class, $prefix)) {
            continue;
        }
        $file = $root . $directory . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
        return;
    }
});

if (!interface_exists(\Owner888\Async\Scheduler::class)) {
    throw new RuntimeException('Install owner888/php-async through Composer before running php-mysql tests.');
}
