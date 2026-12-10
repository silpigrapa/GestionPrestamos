<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/config/auth.php';
require_once __DIR__ . '/../app/config/http.php';

startAppSession();

if (isAuthenticated()) {
    header('Location: dashboard.php');
    exit;
}

$errorMessage = '';
$email = '';

// Asistencia IA: agent-host-session://copilotcli/e81861a7-e5fc-4c0d-b3ab-468aa0c93678
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim((string) ($_POST['email'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $errorMessage = 'La solicitud expiró. Recarga la página e inténtalo nuevamente.';
        respondToAjaxError($errorMessage, 400);
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
        $errorMessage = 'Email o contraseña incorrectos.';
        respondToAjaxError($errorMessage, 422);
    } else {
        try {
            $pdo = require __DIR__ . '/../app/config/database.php';
            $statement = $pdo->prepare(
                'SELECT u.id, u.nombre, u.apellido, u.password_hash, r.nombre AS rol
                 FROM usuarios u
                 INNER JOIN roles r ON r.id = u.id_rol
                 WHERE u.email = :email
                   AND u.estado = :estado
                   AND u.deleted_at IS NULL
                   AND r.deleted_at IS NULL
                 LIMIT 1'
            );
            $statement->execute([
                'email' => $email,
                'estado' => 'activo',
            ]);
            $user = $statement->fetch();

            if ($user && password_verify($password, $user['password_hash'])) {
                session_regenerate_id(true);
                $_SESSION['user_id'] = (int) $user['id'];
                $_SESSION['user_name'] = $user['nombre'] . ' ' . $user['apellido'];
                $_SESSION['user_role'] = $user['rol'];
                unset($_SESSION['csrf_token']);

                respondToAjaxSuccess('Sesión iniciada correctamente.');
                header('Location: dashboard.php');
                exit;
            }

            $errorMessage = 'Email o contraseña incorrectos.';
            respondToAjaxError($errorMessage, 401);
        } catch (PDOException $exception) {
            error_log('GestionPrestamos login: ' . $exception->getMessage());
            $errorMessage = 'No se pudo completar el inicio de sesión. Inténtalo más tarde.';
            respondToAjaxError($errorMessage, 500);
        }
    }
}

?><!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>La Obra | Alquiler de herramientas</title>
    <link rel="stylesheet" href="assets/css/app.css?v=<?= filemtime(__DIR__ . '/assets/css/app.css') ?>">
</head>
<body>
    <main class="login-layout">
        <header class="brand-header">
            <div class="brand-mark" aria-hidden="true">
                <svg viewBox="0 0 48 48" role="img">
                    <path d="M29.8 7.5a12.2 12.2 0 0 0-14.2 15.1L6.2 32a5.2 5.2 0 0 0 7.4 7.4l9.4-9.4A12.2 12.2 0 0 0 38 15.8l-7.5 7.5-5.8-1-1-5.8 7.5-7.5a12 12 0 0 0-1.4-.5Z"/>
                </svg>
            </div>
            <p class="eyebrow">Alquiler de herramientas para la construcción</p>
            <h1 class="brand-title">La Obra</h1>
            <p class="brand-slogan">Alquilamos todas las herramientas que necesitás para tu construcción.</p>
        </header>

        <section class="auth-card" aria-labelledby="login-title">
            <h2 class="login-heading" id="login-title">Iniciar sesión</h2>
            <p class="muted">Ingresa con tu cuenta para continuar.</p>

            <?php if ($errorMessage !== ''): ?>
                <p class="message error" role="alert"><?= htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>

            <form method="post" action="login.php">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                <label for="email">Email</label>
                <input
                    id="email"
                    name="email"
                    type="email"
                    autocomplete="username"
                    maxlength="150"
                    value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>"
                    required
                >

                <label for="password">Contraseña</label>
                <input
                    id="password"
                    name="password"
                    type="password"
                    autocomplete="current-password"
                    required
                >

                <button type="submit">Ingresar</button>
            </form>
        </section>
    </main>
    <script src="assets/js/ajax-forms.js"></script>
</body>
</html>
