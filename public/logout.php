<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/config/auth.php';
require_once __DIR__ . '/../app/config/http.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Método no permitido.');
}

// Asistencia IA: agent-host-session://copilotcli/e81861a7-e5fc-4c0d-b3ab-468aa0c93678
if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    respondToAjaxError('La solicitud no es válida. Recarga la página e inténtalo nuevamente.', 400);
    exit('La solicitud no es válida. Recarga la página e inténtalo nuevamente.');
}

startAppSession();
$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $cookie = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires' => time() - 42000,
        'path' => $cookie['path'],
        'domain' => $cookie['domain'],
        'secure' => $cookie['secure'],
        'httponly' => $cookie['httponly'],
        'samesite' => $cookie['samesite'] ?? 'Lax',
    ]);
}

session_destroy();
respondToAjaxSuccess('Sesión cerrada correctamente.');
header('Location: login.php');
exit;
