<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/config/auth.php';
require_once __DIR__ . '/../app/config/http.php';
require_once __DIR__ . '/../app/services/AuditoriaService.php';

startAppSession();
requireRole(['administrador']);
$user = currentUser();
$pdo = require __DIR__ . '/../app/config/database.php';
$errorMessage = '';
$editCategory = null;

// Asistencia IA: agent-host-session://copilotcli/e81861a7-e5fc-4c0d-b3ab-468aa0c93678
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $errorMessage = 'La solicitud expiró. Recarga la página e inténtalo nuevamente.';
        respondToAjaxError($errorMessage, 400);
    } else {
        $action = (string) ($_POST['action'] ?? '');
        $categoryId = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);

        try {
            if ($action === 'save') {
                $name = trim((string) ($_POST['nombre'] ?? ''));
                $description = trim((string) ($_POST['descripcion'] ?? ''));
                if ($name === '' || mb_strlen($name) > 100) {
                    throw new InvalidArgumentException('El nombre es obligatorio y no puede superar 100 caracteres.');
                }

                $pdo->beginTransaction();
                if ($categoryId !== false && $categoryId !== null) {
                    $statement = $pdo->prepare(
                        'UPDATE categorias
                         SET nombre = :nombre, descripcion = :descripcion
                         WHERE id = :id'
                    );
                    $statement->execute([
                        'nombre' => $name,
                        'descripcion' => $description !== '' ? $description : null,
                        'id' => $categoryId,
                    ]);
                    $targetId = (int) $categoryId;
                    $auditAction = 'actualizar';
                } else {
                    $statement = $pdo->prepare(
                        'INSERT INTO categorias (nombre, descripcion)
                         VALUES (:nombre, :descripcion)'
                    );
                    $statement->execute([
                        'nombre' => $name,
                        'descripcion' => $description !== '' ? $description : null,
                    ]);
                    $targetId = (int) $pdo->lastInsertId();
                    $auditAction = 'crear';
                }
                registrarAuditoria($pdo, 'categorias', $targetId, $user['id'], $auditAction, 'Categoría: ' . $name);
                $pdo->commit();
                respondToAjaxSuccess($categoryId ? 'Categoría actualizada.' : 'Categoría creada.');
                setFlashMessage('success', $categoryId ? 'Categoría actualizada.' : 'Categoría creada.');
                header('Location: categorias.php');
                exit;
            }

            if (in_array($action, ['archive', 'restore'], true) && $categoryId !== false && $categoryId !== null) {
                $pdo->beginTransaction();
                $newDeletedAt = $action === 'archive' ? date('Y-m-d H:i:s') : null;
                $statement = $pdo->prepare('UPDATE categorias SET deleted_at = :deleted_at WHERE id = :id');
                $statement->execute(['deleted_at' => $newDeletedAt, 'id' => $categoryId]);
                if ($statement->rowCount() === 0) {
                    throw new RuntimeException('No se encontró la categoría o no había cambios que guardar.');
                }
                registrarAuditoria(
                    $pdo,
                    'categorias',
                    (int) $categoryId,
                    $user['id'],
                    $action === 'archive' ? 'baja_logica' : 'restaurar',
                    'Categoría ' . ($action === 'archive' ? 'archivada' : 'restaurada')
                );
                $pdo->commit();
                respondToAjaxSuccess($action === 'archive' ? 'Categoría archivada.' : 'Categoría restaurada.');
                setFlashMessage('success', $action === 'archive' ? 'Categoría archivada.' : 'Categoría restaurada.');
                header('Location: categorias.php');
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
            error_log('GestionPrestamos categorias: ' . $exception->getMessage());
            $errorMessage = $exception->getCode() === '23000'
                ? 'Ya existe una categoría con ese nombre.'
                : 'No se pudo guardar la categoría. Revisa los datos e inténtalo otra vez.';
            respondToAjaxError($errorMessage, $exception->getCode() === '23000' ? 409 : 500);
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('GestionPrestamos categorias: ' . $exception->getMessage());
            $errorMessage = 'No se pudo completar la operación.';
            respondToAjaxError($errorMessage, 500);
        }
    }
}

if (isset($_GET['edit'])) {
    $editId = filter_var($_GET['edit'], FILTER_VALIDATE_INT);
    if ($editId !== false && $editId !== null) {
        $statement = $pdo->prepare(
            'SELECT id, nombre, descripcion FROM categorias WHERE id = :id LIMIT 1'
        );
        $statement->execute(['id' => $editId]);
        $editCategory = $statement->fetch() ?: null;
    }
}

$categories = $pdo->query(
    'SELECT c.id, c.nombre, c.descripcion, c.fecha_creacion, c.deleted_at,
            COUNT(o.id) AS objetos_asociados
     FROM categorias c
     LEFT JOIN objetos o ON o.id_categoria = c.id AND o.deleted_at IS NULL
     GROUP BY c.id, c.nombre, c.descripcion, c.fecha_creacion, c.deleted_at
     ORDER BY c.deleted_at IS NOT NULL, c.nombre'
)->fetchAll();
$flashMessage = takeFlashMessage();
$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');

?><!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Categorías | La Obra</title>
    <link rel="stylesheet" href="assets/css/app.css?v=<?= filemtime(__DIR__ . '/assets/css/app.css') ?>">
</head>
<body>
    <main class="page-card page-wide">
        <header class="page-header">
            <div>
                <p class="eyebrow">La Obra · Alquiler de herramientas</p>
                <h1>Categorías</h1>
                <p class="muted">Administra las categorías que organizan los objetos.</p>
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
            <h2><?= $editCategory ? 'Editar categoría' : 'Nueva categoría' ?></h2>
            <form method="post" action="categorias.php<?= $editCategory ? '?edit=' . (int) $editCategory['id'] : '' ?>" class="form-grid">
                <input type="hidden" name="csrf_token" value="<?= $escape(csrfToken()) ?>">
                <input type="hidden" name="action" value="save">
                <?php if ($editCategory): ?>
                    <input type="hidden" name="id" value="<?= (int) $editCategory['id'] ?>">
                <?php endif; ?>
                <label for="nombre">Nombre</label>
                <input id="nombre" name="nombre" maxlength="100" required value="<?= $escape($editCategory['nombre'] ?? '') ?>">
                <label for="descripcion">Descripción</label>
                <textarea id="descripcion" name="descripcion" rows="3"><?= $escape($editCategory['descripcion'] ?? '') ?></textarea>
                <div class="form-buttons">
                    <button type="submit"><?= $editCategory ? 'Guardar cambios' : 'Crear categoría' ?></button>
                    <?php if ($editCategory): ?>
                        <a class="button-link button-secondary" href="categorias.php">Cancelar edición</a>
                    <?php endif; ?>
                </div>
            </form>
        </section>

        <section class="table-section">
            <h2>Categorías registradas</h2>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr><th>Nombre</th><th>Descripción</th><th>Objetos</th><th>Estado</th><th>Acciones</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($categories as $category): ?>
                            <tr>
                                <td><?= $escape($category['nombre']) ?></td>
                                <td><?= $escape($category['descripcion'] ?? '') ?></td>
                                <td><?= (int) $category['objetos_asociados'] ?></td>
                                <td><?= $category['deleted_at'] === null ? 'Activa' : 'Archivada' ?></td>
                                <td class="row-actions">
                                    <a href="categorias.php?edit=<?= (int) $category['id'] ?>">Editar</a>
                                    <form method="post" action="categorias.php">
                                        <input type="hidden" name="csrf_token" value="<?= $escape(csrfToken()) ?>">
                                        <input type="hidden" name="id" value="<?= (int) $category['id'] ?>">
                                        <input type="hidden" name="action" value="<?= $category['deleted_at'] === null ? 'archive' : 'restore' ?>">
                                        <button class="text-button" type="submit"><?= $category['deleted_at'] === null ? 'Archivar' : 'Restaurar' ?></button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$categories): ?>
                            <tr><td colspan="5">Todavía no hay categorías registradas.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </main>
    <script src="assets/js/ajax-forms.js"></script>
</body>
</html>
