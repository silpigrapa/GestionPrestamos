<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/config/auth.php';
require_once __DIR__ . '/../app/config/http.php';
require_once __DIR__ . '/../app/services/AuditoriaService.php';

startAppSession();
requireRole(['administrador']);
$admin = currentUser();
$pdo = require __DIR__ . '/../app/config/database.php';
$errorMessage = '';
$editUser = null;
$roleLabels = [
    'usuario' => 'Cliente',
    'encargado' => 'Encargado',
];

// Asistencia IA: agent-host-session://copilotcli/e81861a7-e5fc-4c0d-b3ab-468aa0c93678
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $errorMessage = 'La solicitud expiró. Recarga la página e inténtalo nuevamente.';
        respondToAjaxError($errorMessage, 400);
    } else {
        $action = (string) ($_POST['action'] ?? '');
        $userId = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);

        try {
            if ($action === 'save') {
                $name = trim((string) ($_POST['nombre'] ?? ''));
                $surname = trim((string) ($_POST['apellido'] ?? ''));
                $document = trim((string) ($_POST['documento'] ?? ''));
                $email = strtolower(trim((string) ($_POST['email'] ?? '')));
                $password = (string) ($_POST['password'] ?? '');
                $role = (string) ($_POST['rol'] ?? '');
                $status = (string) ($_POST['estado'] ?? 'activo');

                if (
                    $name === '' || mb_strlen($name) > 100
                    || $surname === '' || mb_strlen($surname) > 100
                ) {
                    throw new InvalidArgumentException('Nombre y apellido son obligatorios (máximo 100 caracteres cada uno).');
                }
                if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 150) {
                    throw new InvalidArgumentException('Ingresa un email válido de hasta 150 caracteres.');
                }
                if (mb_strlen($document) > 50) {
                    throw new InvalidArgumentException('El documento no puede superar 50 caracteres.');
                }
                if (!array_key_exists($role, $roleLabels)) {
                    throw new InvalidArgumentException('Selecciona el rol Cliente o Encargado.');
                }
                if (!in_array($status, ['activo', 'suspendido'], true)) {
                    throw new InvalidArgumentException('El estado seleccionado no es válido.');
                }
                if ($userId === false || $userId === null) {
                    if (strlen($password) < 12) {
                        throw new InvalidArgumentException('La contraseña inicial debe tener al menos 12 caracteres.');
                    }
                } elseif ($password !== '' && strlen($password) < 12) {
                    throw new InvalidArgumentException('La nueva contraseña debe tener al menos 12 caracteres.');
                }

                $pdo->beginTransaction();
                $roleStatement = $pdo->prepare(
                    'SELECT id FROM roles WHERE nombre = :nombre AND deleted_at IS NULL LIMIT 1'
                );
                $roleStatement->execute(['nombre' => $role]);
                $roleId = $roleStatement->fetchColumn();
                if ($roleId === false) {
                    throw new RuntimeException('No se encontró el rol solicitado en la base de datos.');
                }

                if ($userId !== false && $userId !== null) {
                    if ((int) $userId === $admin['id']) {
                        throw new InvalidArgumentException('No puedes modificar tu propia cuenta desde esta pantalla.');
                    }

                    $currentStatement = $pdo->prepare(
                        'SELECT u.id, u.estado, r.nombre AS rol
                         FROM usuarios u
                         INNER JOIN roles r ON r.id = u.id_rol
                         WHERE u.id = :id AND u.deleted_at IS NULL
                         FOR UPDATE'
                    );
                    $currentStatement->execute(['id' => $userId]);
                    $current = $currentStatement->fetch();
                    if (!$current || !array_key_exists($current['rol'], $roleLabels)) {
                        throw new InvalidArgumentException('No se encontró la cuenta de cliente o encargado.');
                    }

                    if ($password !== '') {
                        $statement = $pdo->prepare(
                            'UPDATE usuarios
                             SET nombre = :nombre, apellido = :apellido, documento = :documento,
                                 email = :email, password_hash = :password_hash,
                                 id_rol = :id_rol, estado = :estado
                             WHERE id = :id'
                        );
                        $statement->execute([
                            'nombre' => $name,
                            'apellido' => $surname,
                            'documento' => $document !== '' ? $document : null,
                            'email' => $email,
                            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                            'id_rol' => $roleId,
                            'estado' => $status,
                            'id' => $userId,
                        ]);
                    } else {
                        $statement = $pdo->prepare(
                            'UPDATE usuarios
                             SET nombre = :nombre, apellido = :apellido, documento = :documento,
                                 email = :email, id_rol = :id_rol, estado = :estado
                             WHERE id = :id'
                        );
                        $statement->execute([
                            'nombre' => $name,
                            'apellido' => $surname,
                            'documento' => $document !== '' ? $document : null,
                            'email' => $email,
                            'id_rol' => $roleId,
                            'estado' => $status,
                            'id' => $userId,
                        ]);
                    }

                    $auditAction = $current['estado'] !== $status
                        ? ($status === 'activo' ? 'reactivar' : 'suspender')
                        : 'actualizar';
                    $auditDetail = 'Cuenta de ' . $roleLabels[$role] . ' actualizada.';
                    $targetId = (int) $userId;
                } else {
                    $statement = $pdo->prepare(
                        'INSERT INTO usuarios
                            (nombre, apellido, documento, email, password_hash, id_rol, estado)
                         VALUES
                            (:nombre, :apellido, :documento, :email, :password_hash, :id_rol, :estado)'
                    );
                    $statement->execute([
                        'nombre' => $name,
                        'apellido' => $surname,
                        'documento' => $document !== '' ? $document : null,
                        'email' => $email,
                        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                        'id_rol' => $roleId,
                        'estado' => $status,
                    ]);
                    $targetId = (int) $pdo->lastInsertId();
                    $auditAction = 'crear';
                    $auditDetail = 'Cuenta de ' . $roleLabels[$role] . ' creada.';
                }

                registrarAuditoria($pdo, 'usuarios', $targetId, $admin['id'], $auditAction, $auditDetail);
                $pdo->commit();
                respondToAjaxSuccess($userId ? 'La cuenta se actualizó correctamente.' : 'La cuenta se creó correctamente.');
                setFlashMessage('success', $userId ? 'La cuenta se actualizó correctamente.' : 'La cuenta se creó correctamente.');
                header('Location: usuarios.php');
                exit;
            }

            if (in_array($action, ['suspend', 'activate'], true) && $userId !== false && $userId !== null) {
                if ((int) $userId === $admin['id']) {
                    throw new InvalidArgumentException('No puedes cambiar el estado de tu propia cuenta desde esta pantalla.');
                }

                $pdo->beginTransaction();
                $targetStatement = $pdo->prepare(
                    'SELECT u.estado, r.nombre AS rol
                     FROM usuarios u
                     INNER JOIN roles r ON r.id = u.id_rol
                     WHERE u.id = :id AND u.deleted_at IS NULL
                     FOR UPDATE'
                );
                $targetStatement->execute(['id' => $userId]);
                $target = $targetStatement->fetch();
                if (!$target || !array_key_exists($target['rol'], $roleLabels)) {
                    throw new InvalidArgumentException('No se encontró la cuenta de cliente o encargado.');
                }

                $newStatus = $action === 'suspend' ? 'suspendido' : 'activo';
                $statusStatement = $pdo->prepare(
                    'UPDATE usuarios SET estado = :estado WHERE id = :id'
                );
                $statusStatement->execute(['estado' => $newStatus, 'id' => $userId]);
                registrarAuditoria(
                    $pdo,
                    'usuarios',
                    (int) $userId,
                    $admin['id'],
                    $action === 'suspend' ? 'suspender' : 'reactivar',
                    'Cuenta de ' . $roleLabels[$target['rol']] . ($action === 'suspend' ? ' suspendida.' : ' reactivada.')
                );
                $pdo->commit();
                respondToAjaxSuccess($action === 'suspend' ? 'La cuenta fue suspendida.' : 'La cuenta fue reactivada.');
                setFlashMessage('success', $action === 'suspend' ? 'La cuenta fue suspendida.' : 'La cuenta fue reactivada.');
                header('Location: usuarios.php');
                exit;
            }

            throw new InvalidArgumentException('La acción solicitada no es válida.');
        } catch (InvalidArgumentException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            respondToAjaxError($exception->getMessage(), 422);
            $errorMessage = $exception->getMessage();
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('GestionPrestamos usuarios: ' . $exception->getMessage());
            $errorMessage = $exception->getCode() === '23000'
                ? 'Ya existe una cuenta con ese email o documento.'
                : 'No se pudo guardar la cuenta. Inténtalo nuevamente.';
            respondToAjaxError($errorMessage, $exception->getCode() === '23000' ? 409 : 500);
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('GestionPrestamos usuarios: ' . $exception->getMessage());
            $errorMessage = 'No se pudo completar la operación.';
            respondToAjaxError($errorMessage, 500);
        }
    }
}

if (isset($_GET['edit'])) {
    $editId = filter_var($_GET['edit'], FILTER_VALIDATE_INT);
    if ($editId !== false && $editId !== null && (int) $editId !== $admin['id']) {
        $statement = $pdo->prepare(
            "SELECT u.id, u.nombre, u.apellido, u.documento, u.email, u.estado,
                    r.nombre AS rol
             FROM usuarios u
             INNER JOIN roles r ON r.id = u.id_rol
             WHERE u.id = :id
               AND u.deleted_at IS NULL
               AND r.nombre IN ('usuario', 'encargado')
             LIMIT 1"
        );
        $statement->execute(['id' => $editId]);
        $editUser = $statement->fetch() ?: null;
    }
}

$users = $pdo->query(
    "SELECT u.id, u.nombre, u.apellido, u.documento, u.email, u.estado,
            u.fecha_creacion, r.nombre AS rol
     FROM usuarios u
     INNER JOIN roles r ON r.id = u.id_rol
     WHERE u.deleted_at IS NULL
       AND r.nombre IN ('usuario', 'encargado')
     ORDER BY u.apellido, u.nombre"
)->fetchAll();
$flashMessage = takeFlashMessage();
$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');

?><!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Gestionar usuarios | La Obra</title>
    <link rel="stylesheet" href="assets/css/app.css?v=<?= filemtime(__DIR__ . '/assets/css/app.css') ?>">
</head>
<body>
    <main class="page-card page-wide">
        <header class="page-header">
            <div>
                <p class="eyebrow">La Obra · Administración</p>
                <h1>Gestionar usuarios</h1>
                <p class="muted">Crea cuentas de clientes y encargados. Las cuentas suspendidas no pueden iniciar sesión.</p>
            </div>
            <nav class="page-actions">
                <a class="button-link button-secondary" href="dashboard.php">Volver al panel</a>
            </nav>
        </header>

        <?php if ($flashMessage): ?>
            <p class="message <?= $escape($flashMessage['type']) ?>" role="status"><?= $escape($flashMessage['message']) ?></p>
        <?php endif; ?>
        <?php if ($errorMessage !== ''): ?>
            <p class="message error" role="alert"><?= $escape($errorMessage) ?></p>
        <?php endif; ?>

        <section class="form-section">
            <h2><?= $editUser ? 'Editar cuenta' : 'Crear cuenta' ?></h2>
            <form method="post" action="usuarios.php<?= $editUser ? '?edit=' . (int) $editUser['id'] : '' ?>" class="form-grid form-grid-two">
                <input type="hidden" name="csrf_token" value="<?= $escape(csrfToken()) ?>">
                <input type="hidden" name="action" value="save">
                <?php if ($editUser): ?>
                    <input type="hidden" name="id" value="<?= (int) $editUser['id'] ?>">
                <?php endif; ?>

                <label for="nombre">Nombre</label>
                <input id="nombre" name="nombre" maxlength="100" required value="<?= $escape($editUser['nombre'] ?? '') ?>">
                <label for="apellido">Apellido</label>
                <input id="apellido" name="apellido" maxlength="100" required value="<?= $escape($editUser['apellido'] ?? '') ?>">
                <label for="documento">Documento o legajo (opcional)</label>
                <input id="documento" name="documento" maxlength="50" value="<?= $escape($editUser['documento'] ?? '') ?>">
                <label for="email">Email</label>
                <input id="email" name="email" type="email" maxlength="150" autocomplete="off" required value="<?= $escape($editUser['email'] ?? '') ?>">
                <label for="rol">Tipo de cuenta</label>
                <select id="rol" name="rol" required>
                    <?php foreach ($roleLabels as $roleName => $label): ?>
                        <option value="<?= $escape($roleName) ?>" <?= ($editUser['rol'] ?? 'usuario') === $roleName ? 'selected' : '' ?>><?= $escape($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <label for="estado">Estado de la cuenta</label>
                <select id="estado" name="estado" required>
                    <option value="activo" <?= ($editUser['estado'] ?? 'activo') === 'activo' ? 'selected' : '' ?>>Activa</option>
                    <option value="suspendido" <?= ($editUser['estado'] ?? 'activo') === 'suspendido' ? 'selected' : '' ?>>Suspendida</option>
                </select>
                <label for="password"><?= $editUser ? 'Nueva contraseña (dejar vacía para conservarla)' : 'Contraseña inicial' ?></label>
                <input
                    id="password"
                    name="password"
                    type="password"
                    minlength="12"
                    autocomplete="new-password"
                    <?= $editUser ? '' : 'required' ?>
                >
                <div class="form-buttons full-width">
                    <button type="submit"><?= $editUser ? 'Guardar cambios' : 'Crear cuenta' ?></button>
                    <?php if ($editUser): ?>
                        <a class="button-link button-secondary" href="usuarios.php">Cancelar edición</a>
                    <?php endif; ?>
                </div>
            </form>
            <p class="muted form-help">La contraseña debe tener al menos 12 caracteres. Nunca se muestra al editar una cuenta.</p>
        </section>

        <section class="table-section">
            <h2>Cuentas de clientes y encargados</h2>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr><th>Nombre</th><th>Email</th><th>Documento / legajo</th><th>Tipo</th><th>Estado</th><th>Acciones</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($users as $account): ?>
                            <tr>
                                <td><?= $escape($account['apellido'] . ', ' . $account['nombre']) ?></td>
                                <td><?= $escape($account['email']) ?></td>
                                <td><?= $escape($account['documento'] ?? '') ?></td>
                                <td><?= $escape($roleLabels[$account['rol']]) ?></td>
                                <td><?= $account['estado'] === 'activo' ? 'Activa' : 'Suspendida' ?></td>
                                <td class="row-actions">
                                    <a href="usuarios.php?edit=<?= (int) $account['id'] ?>">Editar</a>
                                    <form method="post" action="usuarios.php">
                                        <input type="hidden" name="csrf_token" value="<?= $escape(csrfToken()) ?>">
                                        <input type="hidden" name="id" value="<?= (int) $account['id'] ?>">
                                        <input type="hidden" name="action" value="<?= $account['estado'] === 'activo' ? 'suspend' : 'activate' ?>">
                                        <button class="text-button" type="submit"><?= $account['estado'] === 'activo' ? 'Suspender' : 'Reactivar' ?></button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$users): ?>
                            <tr><td colspan="6">Todavía no hay cuentas de clientes o encargados.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </main>
    <script src="assets/js/ajax-forms.js"></script>
</body>
</html>
