<?php

declare(strict_types=1);

function startAppSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    session_set_cookie_params([
        'httponly' => true,
        'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Lax',
        'path' => '/GestionPrestamos/',
    ]);

    if (!session_start()) {
        throw new RuntimeException('No se pudo iniciar la sesión.');
    }
}

function csrfToken(): string
{
    startAppSession();

    if (!isset($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function isAuthenticated(): bool
{
    startAppSession();

    return isset($_SESSION['user_id'], $_SESSION['user_role']);
}

function requireAuthentication(): void
{
    if (!isAuthenticated()) {
        // Asistencia IA: agent-host-session://copilotcli/e81861a7-e5fc-4c0d-b3ab-468aa0c93678
        if (
            strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
            && str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json')
        ) {
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => 'Tu sesión expiró. Inicia sesión nuevamente.']);
            exit;
        }
        header('Location: login.php');
        exit;
    }

    static $pdo = null;
    if (!$pdo instanceof PDO) {
        $pdo = require __DIR__ . '/database.php';
    }

    $statement = $pdo->prepare(
        "SELECT u.nombre, u.apellido, u.estado, r.nombre AS rol
         FROM usuarios u
         INNER JOIN roles r ON r.id = u.id_rol
         WHERE u.id = :id
           AND u.deleted_at IS NULL
           AND r.deleted_at IS NULL
         LIMIT 1"
    );
    $statement->execute(['id' => (int) $_SESSION['user_id']]);
    $user = $statement->fetch();

    if (!$user || $user['estado'] !== 'activo') {
        $_SESSION = [];
        session_destroy();
        header('Location: login.php');
        exit;
    }

    $_SESSION['user_name'] = $user['nombre'] . ' ' . $user['apellido'];
    $_SESSION['user_role'] = $user['rol'];
}

function requireRole(array $allowedRoles): void
{
    requireAuthentication();

    if (!in_array((string) $_SESSION['user_role'], $allowedRoles, true)) {
        http_response_code(403);
        if (
            strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
            && str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json')
        ) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => 'No tienes permiso para realizar esta operación.']);
            exit;
        }
        exit('No tienes permiso para acceder a esta sección.');
    }
}

function currentUser(): array
{
    requireAuthentication();

    return [
        'id' => (int) $_SESSION['user_id'],
        'name' => (string) $_SESSION['user_name'],
        'role' => (string) $_SESSION['user_role'],
    ];
}

function verifyCsrfToken(?string $token): bool
{
    startAppSession();

    return is_string($token)
        && isset($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
}

function setFlashMessage(string $type, string $message): void
{
    startAppSession();
    $_SESSION['flash_message'] = ['type' => $type, 'message' => $message];
}

function takeFlashMessage(): ?array
{
    startAppSession();
    $message = $_SESSION['flash_message'] ?? null;
    unset($_SESSION['flash_message']);

    return is_array($message) ? $message : null;
}
