<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/config/auth.php';
require_once __DIR__ . '/../app/services/AuditoriaService.php';

startAppSession();
requireRole(['administrador', 'encargado']);
$user = currentUser();
$pdo = require __DIR__ . '/../app/config/database.php';
$errorMessage = '';
$editObject = null;
// Asistencia IA: agent-host-session://copilotcli/e81861a7-e5fc-4c0d-b3ab-468aa0c93678
$isAjaxRequest = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
$sendJsonResponse = static function (int $status, array $payload): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $errorMessage = 'La solicitud expiró. Recarga la página e inténtalo nuevamente.';
        if ($isAjaxRequest) {
            $sendJsonResponse(400, ['success' => false, 'message' => $errorMessage]);
        }
    } else {
        $action = (string) ($_POST['action'] ?? '');
        $objectId = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);

        try {
            if ($action === 'update_price') {
                if (!$isAjaxRequest) {
                    throw new InvalidArgumentException('La actualización del precio debe enviarse mediante el formulario de la página.');
                }
                if ($user['role'] !== 'administrador') {
                    $sendJsonResponse(403, ['success' => false, 'message' => 'Solo el administrador puede actualizar precios.']);
                }
                if ($objectId === false || $objectId === null || $objectId < 1) {
                    throw new InvalidArgumentException('La herramienta seleccionada no es válida.');
                }

                $priceInput = trim((string) ($_POST['precio_diario'] ?? ''));
                $price = null;
                if ($priceInput !== '') {
                    if (!preg_match('/^\d{1,10}(?:[.,]\d{1,2})?$/D', $priceInput)) {
                        throw new InvalidArgumentException('El precio diario no es válido. Usa hasta dos decimales.');
                    }
                    $priceParts = preg_split('/[.,]/', $priceInput, 2);
                    $price = $priceParts[0] . '.' . str_pad($priceParts[1] ?? '', 2, '0');
                }

                $pdo->beginTransaction();
                $currentPriceStatement = $pdo->prepare(
                    'SELECT precio_diario
                     FROM objetos
                     WHERE id = :id AND deleted_at IS NULL
                     FOR UPDATE'
                );
                $currentPriceStatement->execute(['id' => $objectId]);
                $currentPrice = $currentPriceStatement->fetchColumn();
                if ($currentPrice === false) {
                    throw new InvalidArgumentException('No se encontró la herramienta que intentas actualizar.');
                }

                $normalizedCurrentPrice = $currentPrice === null
                    ? null
                    : number_format((float) $currentPrice, 2, '.', '');
                if ($normalizedCurrentPrice !== $price) {
                    $updatePriceStatement = $pdo->prepare(
                        'UPDATE objetos SET precio_diario = :precio WHERE id = :id'
                    );
                    $updatePriceStatement->execute([
                        'precio' => $price,
                        'id' => $objectId,
                    ]);
                    registrarAuditoria(
                        $pdo,
                        'objetos',
                        (int) $objectId,
                        $user['id'],
                        'actualizar_precio_diario',
                        'Precio diario actualizado desde el formulario de administración.'
                    );
                }
                $pdo->commit();
                $sendJsonResponse(200, [
                    'success' => true,
                    'message' => $normalizedCurrentPrice === $price
                        ? 'El precio ya estaba actualizado.'
                        : 'Precio diario actualizado correctamente.',
                    'price' => $price,
                    'objectId' => (int) $objectId,
                ]);
            }

            if ($action === 'save') {
                $code = trim((string) ($_POST['codigo'] ?? ''));
                $name = trim((string) ($_POST['nombre'] ?? ''));
                $description = trim((string) ($_POST['descripcion'] ?? ''));
                $categoryId = filter_var($_POST['id_categoria'] ?? null, FILTER_VALIDATE_INT);
                $location = trim((string) ($_POST['ubicacion'] ?? ''));
                $isAdministrator = $user['role'] === 'administrador';
                $priceInput = $isAdministrator ? trim((string) ($_POST['precio_diario'] ?? '')) : '';
                $total = filter_var($_POST['cantidad_total'] ?? null, FILTER_VALIDATE_INT);
                $status = (string) ($_POST['estado'] ?? '');
                $allowedStates = ['disponible', 'en_reparacion', 'dado_de_baja'];
                if ($objectId !== false && $objectId !== null) {
                    $allowedStates[] = 'prestado';
                }

                if ($code === '' || mb_strlen($code) > 50 || $name === '' || mb_strlen($name) > 150) {
                    throw new InvalidArgumentException('El código y el nombre son obligatorios y deben respetar su longitud máxima.');
                }
                if ($categoryId === false || $categoryId === null || $total === false || $total === null || $total < 1) {
                    throw new InvalidArgumentException('Selecciona una categoría y una cantidad total válida.');
                }
                $price = null;
                if ($priceInput !== '') {
                    if (!preg_match('/^\d{1,10}(?:[.,]\d{1,2})?$/D', $priceInput)) {
                        throw new InvalidArgumentException('El precio diario no es válido. Usa hasta dos decimales.');
                    }
                    $priceParts = preg_split('/[.,]/', $priceInput, 2);
                    $price = $priceParts[0] . '.' . str_pad($priceParts[1] ?? '', 2, '0');
                }
                if (!in_array($status, $allowedStates, true)) {
                    throw new InvalidArgumentException('El estado seleccionado no es válido.');
                }

                if ($objectId !== false && $objectId !== null) {
                    $categoryStatement = $pdo->prepare(
                        'SELECT c.id
                         FROM categorias c
                         WHERE c.id = :id
                           AND (
                               c.deleted_at IS NULL
                               OR c.id = (
                                   SELECT o.id_categoria
                                   FROM objetos o
                                   WHERE o.id = :object_id AND o.deleted_at IS NULL
                               )
                           )
                         LIMIT 1'
                    );
                    $categoryStatement->execute([
                        'id' => $categoryId,
                        'object_id' => $objectId,
                    ]);
                } else {
                    $categoryStatement = $pdo->prepare(
                        'SELECT id FROM categorias WHERE id = :id AND deleted_at IS NULL LIMIT 1'
                    );
                    $categoryStatement->execute(['id' => $categoryId]);
                }
                if ($categoryStatement->fetchColumn() === false) {
                    throw new InvalidArgumentException('Selecciona una categoría activa o conserva la categoría actual del objeto.');
                }

                $pdo->beginTransaction();
                if ($objectId !== false && $objectId !== null) {
                    $currentStatement = $pdo->prepare(
                        'SELECT cantidad_total, cantidad_disponible, precio_diario
                         FROM objetos WHERE id = :id AND deleted_at IS NULL
                         FOR UPDATE'
                    );
                    $currentStatement->execute(['id' => $objectId]);
                    $current = $currentStatement->fetch();
                    if (!$current) {
                        throw new InvalidArgumentException('No se encontró el objeto que intentas editar.');
                    }
                    $price = $current['precio_diario'];

                    $borrowed = (int) $current['cantidad_total'] - (int) $current['cantidad_disponible'];
                    if ($total < $borrowed) {
                        throw new InvalidArgumentException(
                            'La cantidad total no puede ser menor a las unidades que están prestadas (' . $borrowed . ').'
                        );
                    }

                    $reservationStatement = $pdo->prepare(
                        "SELECT COUNT(*)
                         FROM detalle_prestamos d
                         INNER JOIN prestamos p ON p.id = d.id_prestamo
                         WHERE d.id_objeto = :id
                           AND d.estado_item = 'reservado'
                           AND d.deleted_at IS NULL
                           AND p.estado = 'reservado'
                           AND p.deleted_at IS NULL"
                    );
                    $reservationStatement->execute(['id' => $objectId]);
                    if (
                        (int) $reservationStatement->fetchColumn() > 0
                        && ($total < (int) $current['cantidad_total'] || $status === 'dado_de_baja')
                    ) {
                        throw new InvalidArgumentException(
                            'Cancela las reservas futuras antes de reducir el inventario o dar de baja esta herramienta.'
                        );
                    }

                    $newAvailable = $total - $borrowed;
                    $newStatus = in_array($status, ['disponible', 'prestado'], true)
                        ? ($newAvailable === 0 ? 'prestado' : 'disponible')
                        : $status;
                    $statement = $pdo->prepare(
                        'UPDATE objetos
                         SET codigo = :codigo, nombre = :nombre, descripcion = :descripcion,
                             id_categoria = :id_categoria, ubicacion = :ubicacion,
                             precio_diario = :precio_diario,
                             cantidad_total = :cantidad_total, cantidad_disponible = :cantidad_disponible,
                             estado = :estado
                         WHERE id = :id'
                    );
                    $statement->execute([
                        'codigo' => $code,
                        'nombre' => $name,
                        'descripcion' => $description !== '' ? $description : null,
                        'id_categoria' => $categoryId,
                        'ubicacion' => $location !== '' ? $location : null,
                        'precio_diario' => $price,
                        'cantidad_total' => $total,
                        'cantidad_disponible' => $newAvailable,
                        'estado' => $newStatus,
                        'id' => $objectId,
                    ]);
                    $targetId = (int) $objectId;
                    $auditAction = 'actualizar';
                } else {
                    $statement = $pdo->prepare(
                        'INSERT INTO objetos
                            (codigo, nombre, descripcion, id_categoria, ubicacion,
                             precio_diario, cantidad_total, cantidad_disponible, estado)
                         VALUES
                            (:codigo, :nombre, :descripcion, :id_categoria, :ubicacion,
                             :precio_diario, :cantidad_total, :cantidad_disponible, :estado)'
                    );
                    $statement->execute([
                        'codigo' => $code,
                        'nombre' => $name,
                        'descripcion' => $description !== '' ? $description : null,
                        'id_categoria' => $categoryId,
                        'ubicacion' => $location !== '' ? $location : null,
                        'precio_diario' => $price,
                        'cantidad_total' => $total,
                        'cantidad_disponible' => $total,
                        'estado' => $status,
                    ]);
                    $targetId = (int) $pdo->lastInsertId();
                    $auditAction = 'crear';
                }

                registrarAuditoria($pdo, 'objetos', $targetId, $user['id'], $auditAction, 'Objeto: ' . $code . ' - ' . $name);
                $pdo->commit();
                if ($isAjaxRequest) {
                    $sendJsonResponse(200, [
                        'success' => true,
                        'message' => $objectId ? 'Objeto actualizado.' : 'Objeto creado.',
                    ]);
                }
                setFlashMessage('success', $objectId ? 'Objeto actualizado.' : 'Objeto creado.');
                header('Location: objetos.php');
                exit;
            }

            if (in_array($action, ['archive', 'restore'], true) && $objectId !== false && $objectId !== null) {
                $pdo->beginTransaction();
                if ($action === 'archive') {
                    $objectLock = $pdo->prepare(
                        'SELECT id FROM objetos WHERE id = :id AND deleted_at IS NULL FOR UPDATE'
                    );
                    $objectLock->execute(['id' => $objectId]);
                    if ($objectLock->fetchColumn() === false) {
                        throw new InvalidArgumentException('No se encontró la herramienta que intentas archivar.');
                    }

                    $loanStatement = $pdo->prepare(
                        "SELECT COUNT(*)
                         FROM detalle_prestamos d
                         INNER JOIN prestamos p ON p.id = d.id_prestamo
                         WHERE d.id_objeto = :id
                           AND d.deleted_at IS NULL
                           AND d.estado_item IN ('prestado', 'vencido', 'reservado')
                           AND p.deleted_at IS NULL
                           AND p.estado IN ('activo', 'vencido', 'reservado')"
                    );
                    $loanStatement->execute(['id' => $objectId]);
                    if ((int) $loanStatement->fetchColumn() > 0) {
                        throw new InvalidArgumentException('No se puede archivar una herramienta con alquileres activos o reservas pendientes.');
                    }
                    $deletedAt = date('Y-m-d H:i:s');
                } else {
                    $deletedAt = null;
                }

                $statement = $pdo->prepare('UPDATE objetos SET deleted_at = :deleted_at WHERE id = :id');
                $statement->execute(['deleted_at' => $deletedAt, 'id' => $objectId]);
                if ($statement->rowCount() === 0) {
                    throw new RuntimeException('No se encontró el objeto o no había cambios que guardar.');
                }
                registrarAuditoria(
                    $pdo,
                    'objetos',
                    (int) $objectId,
                    $user['id'],
                    $action === 'archive' ? 'baja_logica' : 'restaurar',
                    'Objeto ' . ($action === 'archive' ? 'archivado' : 'restaurado')
                );
                $pdo->commit();
                if ($isAjaxRequest) {
                    $sendJsonResponse(200, [
                        'success' => true,
                        'message' => $action === 'archive' ? 'Objeto archivado.' : 'Objeto restaurado.',
                    ]);
                }
                setFlashMessage('success', $action === 'archive' ? 'Objeto archivado.' : 'Objeto restaurado.');
                header('Location: objetos.php');
                exit;
            }

            throw new InvalidArgumentException('La acción solicitada no es válida.');
        } catch (InvalidArgumentException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($isAjaxRequest) {
                $sendJsonResponse(422, ['success' => false, 'message' => $exception->getMessage()]);
            }
            $errorMessage = $exception->getMessage();
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('GestionPrestamos objetos: ' . $exception->getMessage());
            $errorMessage = $exception->getCode() === '23000'
                ? 'Ya existe un objeto con ese código o la categoría seleccionada dejó de estar disponible.'
                : 'No se pudo guardar el objeto. Revisa los datos e inténtalo otra vez.';
            if ($isAjaxRequest) {
                $sendJsonResponse($exception->getCode() === '23000' ? 409 : 500, [
                    'success' => false,
                    'message' => $errorMessage,
                ]);
            }
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('GestionPrestamos objetos: ' . $exception->getMessage());
            if ($isAjaxRequest) {
                $sendJsonResponse(500, [
                    'success' => false,
                    'message' => 'No se pudo completar la actualización. Inténtalo nuevamente.',
                ]);
            }
            $errorMessage = 'No se pudo completar la operación.';
        }
    }
}

if (isset($_GET['edit'])) {
    $editId = filter_var($_GET['edit'], FILTER_VALIDATE_INT);
    if ($editId !== false && $editId !== null) {
        $statement = $pdo->prepare(
            'SELECT id, codigo, nombre, descripcion, id_categoria, ubicacion,
                    precio_diario, cantidad_total, estado
             FROM objetos WHERE id = :id AND deleted_at IS NULL LIMIT 1'
        );
        $statement->execute(['id' => $editId]);
        $editObject = $statement->fetch() ?: null;
    }
}

$categories = $pdo->query(
    'SELECT id, nombre, deleted_at FROM categorias ORDER BY nombre'
)->fetchAll();
$objects = $pdo->query(
    'SELECT o.id, o.codigo, o.nombre, o.ubicacion, o.cantidad_total,
            o.cantidad_disponible, o.precio_diario, o.estado, o.deleted_at, c.nombre AS categoria
     FROM objetos o
     INNER JOIN categorias c ON c.id = o.id_categoria
     ORDER BY o.deleted_at IS NOT NULL, o.nombre'
)->fetchAll();
$flashMessage = takeFlashMessage();
$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');

?><!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Herramientas | La Obra</title>
    <link rel="stylesheet" href="assets/css/app.css?v=<?= filemtime(__DIR__ . '/assets/css/app.css') ?>">
</head>
<body>
    <main class="page-card page-wide">
        <header class="page-header">
            <div>
                <p class="eyebrow">La Obra · Alquiler de herramientas</p>
                <h1>Objetos</h1>
                <p class="muted">Registra unidades y administra su disponibilidad.</p>
            </div>
            <nav class="page-actions">
                <?php if ($user['role'] === 'administrador'): ?>
                    <a class="button-link button-secondary" href="categorias.php">Categorías</a>
                <?php endif; ?>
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
            <h2><?= $editObject ? 'Editar objeto' : 'Nuevo objeto' ?></h2>
            <form method="post" action="objetos.php<?= $editObject ? '?edit=' . (int) $editObject['id'] : '' ?>" class="form-grid form-grid-two">
                <input type="hidden" name="csrf_token" value="<?= $escape(csrfToken()) ?>">
                <input type="hidden" name="action" value="save">
                <?php if ($editObject): ?>
                    <input type="hidden" name="id" value="<?= (int) $editObject['id'] ?>">
                <?php endif; ?>
                <label for="codigo">Código</label>
                <input id="codigo" name="codigo" maxlength="50" required value="<?= $escape($editObject['codigo'] ?? '') ?>">
                <label for="nombre">Nombre</label>
                <input id="nombre" name="nombre" maxlength="150" required value="<?= $escape($editObject['nombre'] ?? '') ?>">
                <label for="id_categoria">Categoría</label>
                <select id="id_categoria" name="id_categoria" required>
                    <option value="">Selecciona una categoría</option>
                    <?php foreach ($categories as $category): ?>
                        <?php if ($category['deleted_at'] === null || (int) ($editObject['id_categoria'] ?? 0) === (int) $category['id']): ?>
                            <option value="<?= (int) $category['id'] ?>" <?= (int) ($editObject['id_categoria'] ?? 0) === (int) $category['id'] ? 'selected' : '' ?>>
                                <?= $escape($category['nombre']) ?><?= $category['deleted_at'] !== null ? ' (archivada)' : '' ?>
                            </option>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </select>
                <label for="ubicacion">Ubicación</label>
                <input id="ubicacion" name="ubicacion" maxlength="150" value="<?= $escape($editObject['ubicacion'] ?? '') ?>">
                <?php if ($user['role'] === 'administrador' && !$editObject): ?>
                    <label for="precio_diario">Precio diario (ARS)</label>
                    <input id="precio_diario" name="precio_diario" type="text" inputmode="decimal" maxlength="13" placeholder="1500,00" value="<?= $editObject && $editObject['precio_diario'] !== null ? $escape(number_format((float) $editObject['precio_diario'], 2, ',', '')) : '' ?>">
                <?php endif; ?>
                <label for="cantidad_total">Cantidad total</label>
                <input id="cantidad_total" name="cantidad_total" type="number" min="1" required value="<?= (int) ($editObject['cantidad_total'] ?? 1) ?>">
                <label for="estado">Estado</label>
                <select id="estado" name="estado" required>
                    <?php foreach (['disponible' => 'Disponible', 'prestado' => 'Prestado (automático)', 'en_reparacion' => 'En reparación', 'dado_de_baja' => 'Dado de baja'] as $value => $label): ?>
                        <?php if ($value !== 'prestado' || ($editObject && $editObject['estado'] === 'prestado')): ?>
                            <option value="<?= $escape($value) ?>" <?= ($editObject['estado'] ?? 'disponible') === $value ? 'selected' : '' ?>><?= $escape($label) ?></option>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </select>
                <label for="descripcion">Descripción</label>
                <textarea id="descripcion" name="descripcion" rows="3" class="full-width"><?= $escape($editObject['descripcion'] ?? '') ?></textarea>
                <div class="form-buttons full-width">
                    <button type="submit"><?= $editObject ? 'Guardar cambios' : 'Crear objeto' ?></button>
                    <?php if ($editObject): ?>
                        <a class="button-link button-secondary" href="objetos.php">Cancelar edición</a>
                    <?php endif; ?>
                </div>
            </form>
            <?php if ($user['role'] === 'administrador' && $editObject): ?>
                <h3>Actualizar precio diario</h3>
                <p class="muted">El precio se actualizará sin recargar la página. Déjalo vacío para quitar el precio.</p>
                <form id="price-update-form" method="post" action="objetos.php" class="form-grid form-grid-two" data-no-ajax>
                    <input type="hidden" name="csrf_token" value="<?= $escape(csrfToken()) ?>">
                    <input type="hidden" name="action" value="update_price">
                    <input type="hidden" name="id" value="<?= (int) $editObject['id'] ?>">
                    <label for="precio_diario">Precio diario (ARS)</label>
                    <input id="precio_diario" name="precio_diario" type="text" inputmode="decimal" maxlength="13" placeholder="1500,00" value="<?= $editObject['precio_diario'] !== null ? $escape(number_format((float) $editObject['precio_diario'], 2, ',', '')) : '' ?>">
                    <p id="price-update-message" class="message full-width" role="status" aria-live="polite" hidden></p>
                    <div class="form-buttons full-width">
                        <button type="submit">Actualizar precio</button>
                    </div>
                </form>
            <?php endif; ?>
        </section>

        <section class="table-section">
            <h2>Objetos registrados</h2>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr><th>Código</th><th>Nombre</th><th>Categoría</th><th>Ubicación</th><th>Precio diario</th><th>Disponibles</th><th>Estado</th><th>Acciones</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($objects as $object): ?>
                            <tr data-object-id="<?= (int) $object['id'] ?>">
                                <td><?= $escape($object['codigo']) ?></td>
                                <td><?= $escape($object['nombre']) ?></td>
                                <td><?= $escape($object['categoria']) ?></td>
                                <td><?= $escape($object['ubicacion'] ?? '') ?></td>
                                <td data-price-cell><?= $object['precio_diario'] === null ? 'Sin precio' : $escape(number_format((float) $object['precio_diario'], 2, ',', '.')) ?></td>
                                <td><?= (int) $object['cantidad_disponible'] ?> / <?= (int) $object['cantidad_total'] ?></td>
                                <td><?= $object['deleted_at'] === null ? $escape($object['estado']) : 'Archivado' ?></td>
                                <td class="row-actions">
                                    <?php if ($object['deleted_at'] === null): ?>
                                        <a href="objetos.php?edit=<?= (int) $object['id'] ?>">Editar</a>
                                    <?php endif; ?>
                                    <form method="post" action="objetos.php">
                                        <input type="hidden" name="csrf_token" value="<?= $escape(csrfToken()) ?>">
                                        <input type="hidden" name="id" value="<?= (int) $object['id'] ?>">
                                        <input type="hidden" name="action" value="<?= $object['deleted_at'] === null ? 'archive' : 'restore' ?>">
                                        <button class="text-button" type="submit"><?= $object['deleted_at'] === null ? 'Archivar' : 'Restaurar' ?></button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$objects): ?>
                            <tr><td colspan="8">Todavía no hay objetos registrados.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </main>
    <?php if ($user['role'] === 'administrador' && $editObject): ?>
        <script>
            const priceUpdateForm = document.getElementById('price-update-form');
            const priceUpdateMessage = document.getElementById('price-update-message');

            priceUpdateForm.addEventListener('submit', async (event) => {
                event.preventDefault();
                const submitButton = priceUpdateForm.querySelector('button[type="submit"]');
                submitButton.disabled = true;
                priceUpdateMessage.hidden = false;
                priceUpdateMessage.className = 'message full-width';
                priceUpdateMessage.textContent = 'Guardando precio...';

                try {
                    const response = await fetch(priceUpdateForm.action, {
                        method: 'POST',
                        body: new FormData(priceUpdateForm),
                        headers: {
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        credentials: 'same-origin',
                    });
                    let result;
                    try {
                        result = await response.json();
                    } catch {
                        throw new Error('El servidor devolvió una respuesta que no se pudo interpretar.');
                    }
                    if (!response.ok || !result.success) {
                        throw new Error(result.message || 'No se pudo actualizar el precio.');
                    }

                    priceUpdateMessage.classList.add('success');
                    priceUpdateMessage.textContent = result.message;
                    priceUpdateForm.elements.precio_diario.value = result.price === null
                        ? ''
                        : result.price.replace('.', ',');

                    const priceCell = document.querySelector(
                        `tr[data-object-id="${result.objectId}"] [data-price-cell]`
                    );
                    if (priceCell) {
                        priceCell.textContent = result.price === null
                            ? 'Sin precio'
                            : new Intl.NumberFormat('es-AR', {
                                minimumFractionDigits: 2,
                                maximumFractionDigits: 2,
                            }).format(Number(result.price));
                    }
                } catch (error) {
                    priceUpdateMessage.classList.add('error');
                    priceUpdateMessage.textContent = error instanceof Error
                        ? error.message
                        : 'Ocurrió un error inesperado al actualizar el precio.';
                } finally {
                    submitButton.disabled = false;
                }
            });
        </script>
    <?php endif; ?>
    <script src="assets/js/ajax-forms.js"></script>
</body>
</html>
