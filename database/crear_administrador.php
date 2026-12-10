<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function readHiddenPassword(string $prompt): string
{
    fwrite(STDOUT, $prompt);
    exec('stty -echo 2>/dev/null', $output, $status);

    if ($status !== 0) {
        fwrite(STDOUT, PHP_EOL);
        throw new RuntimeException('Ejecuta este script desde una terminal interactiva para proteger la contraseña.');
    }

    try {
        $password = fgets(STDIN);
    } finally {
        exec('stty echo 2>/dev/null');
        fwrite(STDOUT, PHP_EOL);
    }

    return trim((string) $password);
}

try {
    $pdo = require __DIR__ . '/../app/config/database.php';

    $name = trim((string) readline('Nombre: '));
    $surname = trim((string) readline('Apellido: '));
    $email = strtolower(trim((string) readline('Email: ')));

    if ($name === '' || $surname === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Ingresa nombre, apellido y un email válido.');
    }

    $password = readHiddenPassword('Contraseña (mínimo 12 caracteres): ');
    if (strlen($password) < 12) {
        throw new InvalidArgumentException('La contraseña debe tener al menos 12 caracteres.');
    }

    $roleStatement = $pdo->prepare(
        'SELECT id FROM roles WHERE nombre = :nombre AND deleted_at IS NULL LIMIT 1'
    );
    $roleStatement->execute(['nombre' => 'administrador']);
    $roleId = $roleStatement->fetchColumn();

    if ($roleId === false) {
        throw new RuntimeException('No se encontró el rol administrador. Ejecuta primero database/esquema_db.sql.');
    }

    $insert = $pdo->prepare(
        'INSERT INTO usuarios (nombre, apellido, email, password_hash, id_rol, estado)
         VALUES (:nombre, :apellido, :email, :password_hash, :id_rol, :estado)'
    );
    $insert->execute([
        'nombre' => $name,
        'apellido' => $surname,
        'email' => $email,
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        'id_rol' => $roleId,
        'estado' => 'activo',
    ]);

    fwrite(STDOUT, "Administrador creado. Ya puedes iniciar sesión en http://localhost/GestionPrestamos/.\n");
} catch (Throwable $exception) {
    fwrite(STDERR, 'No se pudo crear el administrador: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
