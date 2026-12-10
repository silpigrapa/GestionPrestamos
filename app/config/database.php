<?php

declare(strict_types=1);

$localConfigPath = __DIR__ . '/database.local.php';

if (!is_file($localConfigPath)) {
    throw new RuntimeException(
        
    );
}

$config = require $localConfigPath;



foreach (['host', 'database', 'username', 'password'] as $key) {
    if (!isset($config[$key]) || !is_string($config[$key]) || $config[$key] === '') {
        throw new RuntimeException("Falta configurar '{$key}' en database.local.php.");
    }
}

$dsn = sprintf(
    'mysql:host=%s;dbname=%s;charset=utf8mb4',
    $config['host'],
    $config['database']
);

return new PDO($dsn, $config['username'], $config['password'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
