<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/config/auth.php';
require_once __DIR__ . '/../app/config/http.php';
require_once __DIR__ . '/../app/services/AuditoriaService.php';

startAppSession();
requireRole(['usuario']);
$user = currentUser();
$pdo = require __DIR__ . '/../app/config/database.php';
$errorMessage = '';
$minimumDateTime = date('Y-m-d\TH:i', time() + 60);

// Asistencia IA: agent-host-session://copilotcli/e81861a7-e5fc-4c0d-b3ab-468aa0c93678
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $errorMessage = 'La solicitud expiró. Recarga la página e inténtalo nuevamente.';
        respondToAjaxError($errorMessage, 400);
    } else {
        try {
            $startInput = trim((string) ($_POST['fecha_inicio_prevista'] ?? ''));
            $dueInput = trim((string) ($_POST['fecha_prevista_devolucion'] ?? ''));
            $startDate = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $startInput);
            $startErrors = DateTimeImmutable::getLastErrors();
            $dueDate = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $dueInput);
            $dateErrors = DateTimeImmutable::getLastErrors();
            $rawItems = $_POST['items'] ?? [];
            $notes = trim((string) ($_POST['observaciones'] ?? ''));

            if (
                !$startDate
                || ($startErrors !== false && ($startErrors['warning_count'] > 0 || $startErrors['error_count'] > 0))
                || $startDate->format('Y-m-d\TH:i') !== $startInput
                || $startDate < new DateTimeImmutable()
            ) {
                throw new InvalidArgumentException('La fecha y hora de inicio debe ser ahora o futura.');
            }
            if (
                !$dueDate
                || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
                || $dueDate->format('Y-m-d\TH:i') !== $dueInput
                || $dueDate <= $startDate
            ) {
                throw new InvalidArgumentException('La devolución debe ser posterior a la fecha y hora de inicio.');
            }
            if (!is_array($rawItems)) {
                throw new InvalidArgumentException('La selección de herramientas no es válida.');
            }

            $items = [];
            foreach ($rawItems as $objectId => $rawQuantity) {
                if ($rawQuantity === '' || $rawQuantity === null || $rawQuantity === '0' || $rawQuantity === 0) {
                    continue;
                }
                $validatedObjectId = filter_var($objectId, FILTER_VALIDATE_INT);
                $quantity = filter_var($rawQuantity, FILTER_VALIDATE_INT);
                if (
                    $validatedObjectId === false || $validatedObjectId === null
                    || $quantity === false || $quantity === null || $quantity < 1
                ) {
                    throw new InvalidArgumentException('Cada cantidad debe ser un número entero mayor que cero.');
                }
                $items[(int) $validatedObjectId] = (int) $quantity;
            }
            if (!$items) {
                throw new InvalidArgumentException('Selecciona al menos una herramienta y su cantidad.');
            }
            if (mb_strlen($notes) > 2000) {
                throw new InvalidArgumentException('Las observaciones no pueden superar 2000 caracteres.');
            }

            $pdo->beginTransaction();
            $userStatement = $pdo->prepare(
                "SELECT id
                 FROM usuarios
                 WHERE id = :id AND estado = 'activo' AND deleted_at IS NULL
                 FOR UPDATE"
            );
            $userStatement->execute(['id' => $user['id']]);
            if ($userStatement->fetchColumn() === false) {
                throw new InvalidArgumentException('Tu cuenta no está activa y no puede enviar una solicitud.');
            }

            $overdueStatement = $pdo->prepare(
                "SELECT COUNT(*)
                 FROM prestamos
                 WHERE id_usuario = :id_usuario
                   AND deleted_at IS NULL
                   AND (
                       estado = 'vencido'
                       OR (estado = 'activo' AND fecha_prevista_devolucion < NOW())
                   )"
            );
            $overdueStatement->execute(['id_usuario' => $user['id']]);
            if ((int) $overdueStatement->fetchColumn() > 0) {
                throw new InvalidArgumentException('Tienes un alquiler vencido pendiente. Contacta al encargado antes de enviar otra solicitud.');
            }

            $objectStatement = $pdo->prepare(
                "SELECT id, codigo, nombre, cantidad_total, cantidad_disponible
                 FROM objetos
                 WHERE id = :id AND estado <> 'dado_de_baja' AND deleted_at IS NULL
                 FOR UPDATE"
            );
            $loanItems = [];
            foreach ($items as $objectId => $quantity) {
                $objectStatement->execute(['id' => $objectId]);
                $object = $objectStatement->fetch();
                if (!$object) {
                    throw new InvalidArgumentException('Una de las herramientas ya no se ofrece en el catálogo.');
                }
                if ($quantity > (int) $object['cantidad_total']) {
                    throw new InvalidArgumentException(
                        'La cantidad solicitada supera el inventario total de ' . $object['nombre'] . '.'
                    );
                }
                $loanItems[] = [
                    'id' => $objectId,
                    'cantidad' => $quantity,
                    'descripcion' => $object['codigo'] . ' × ' . $quantity,
                    'nombre' => $object['nombre'],
                ];
            }

            $loanStatement = $pdo->prepare(
                "INSERT INTO prestamos
                    (id_usuario, fecha_inicio_prevista, fecha_prevista_devolucion, estado, observaciones)
                 VALUES
                    (:id_usuario, :fecha_inicio, :fecha_prevista, 'pendiente', :observaciones)"
            );
            $loanStatement->execute([
                'id_usuario' => $user['id'],
                'fecha_inicio' => $startDate->format('Y-m-d H:i:s'),
                'fecha_prevista' => $dueDate->format('Y-m-d H:i:s'),
                'observaciones' => $notes !== '' ? $notes : null,
            ]);
            $loanId = (int) $pdo->lastInsertId();

            $detailStatement = $pdo->prepare(
                "INSERT INTO detalle_prestamos
                    (id_prestamo, id_objeto, cantidad, estado_item)
                 VALUES
                    (:id_prestamo, :id_objeto, :cantidad, 'solicitado')"
            );
            foreach ($loanItems as $item) {
                $detailStatement->execute([
                    'id_prestamo' => $loanId,
                    'id_objeto' => $item['id'],
                    'cantidad' => $item['cantidad'],
                ]);
            }

            registrarAuditoria(
                $pdo,
                'prestamos',
                $loanId,
                $user['id'],
                'solicitar',
                'Solicitud de alquiler del ' . $startDate->format('d/m/Y H:i')
                    . ' al ' . $dueDate->format('d/m/Y H:i') . '; herramientas: '
                    . implode(', ', array_column($loanItems, 'descripcion'))
            );
            $pdo->commit();
            respondToAjaxSuccess('Tu solicitud quedó pendiente. La disponibilidad se confirmará al aprobarla; no se reservó stock todavía.');
            setFlashMessage('success', 'Tu solicitud quedó pendiente. La disponibilidad para esas fechas se confirmará al aprobarla; no se reservó stock todavía.');
            header('Location: catalogo.php');
            exit;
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
            error_log('GestionPrestamos catalogo: ' . $exception->getMessage());
            $errorMessage = 'No se pudo enviar la solicitud. Inténtalo nuevamente.';
            respondToAjaxError($errorMessage, 500);
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('GestionPrestamos catalogo: ' . $exception->getMessage());
            $errorMessage = 'No se pudo completar la solicitud. No se realizaron cambios.';
            respondToAjaxError($errorMessage, 500);
        }
    }
}

$flashMessage = takeFlashMessage();
$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$objects = $pdo->query(
    "SELECT o.id, o.codigo, o.nombre, o.descripcion, o.ubicacion,
            o.cantidad_total, o.cantidad_disponible, o.precio_diario,
            c.nombre AS categoria
     FROM objetos o
     INNER JOIN categorias c ON c.id = o.id_categoria
     WHERE o.estado <> 'dado_de_baja'
       AND o.deleted_at IS NULL
       AND c.deleted_at IS NULL
     ORDER BY c.nombre, o.nombre"
)->fetchAll();
$requestsStatement = $pdo->prepare(
    "SELECT p.id, p.fecha_creacion, p.fecha_inicio_prevista,
            p.fecha_prevista_devolucion, p.estado,
            GROUP_CONCAT(
                CONCAT(o.nombre, ' × ', d.cantidad)
                ORDER BY o.nombre
                SEPARATOR ', '
            ) AS herramientas
     FROM prestamos p
     LEFT JOIN detalle_prestamos d
        ON d.id_prestamo = p.id AND d.deleted_at IS NULL
     LEFT JOIN objetos o ON o.id = d.id_objeto
     WHERE p.id_usuario = :id_usuario AND p.deleted_at IS NULL
     GROUP BY p.id, p.fecha_creacion, p.fecha_inicio_prevista,
              p.fecha_prevista_devolucion, p.estado
     ORDER BY p.fecha_creacion DESC, p.id DESC
     LIMIT 30"
);
$requestsStatement->execute(['id_usuario' => $user['id']]);
$requests = $requestsStatement->fetchAll();

?><!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Catálogo | La Obra</title>
    <link rel="stylesheet" href="assets/css/app.css?v=<?= filemtime(__DIR__ . '/assets/css/app.css') ?>">
</head>
<body>
    <main class="page-card page-wide">
        <header class="page-header">
            <div>
                <p class="eyebrow">La Obra · Alquiler de herramientas</p>
                <h1>Catálogo</h1>
                <p class="muted">Indica cuándo necesitas las herramientas. La disponibilidad para ese período se confirma al aprobar; la solicitud pendiente todavía no reserva stock.</p>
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
            <h2>Solicitar herramientas para un período</h2>
            <?php if (!$objects): ?>
                <p class="muted">No hay herramientas registradas para solicitar.</p>
            <?php else: ?>
                <form method="post" action="catalogo.php" class="form-grid form-grid-two">
                    <input type="hidden" name="csrf_token" value="<?= $escape(csrfToken()) ?>">
                    <label for="fecha_inicio_prevista">Fecha y hora de inicio</label>
                    <input id="fecha_inicio_prevista" name="fecha_inicio_prevista" type="datetime-local" min="<?= $escape($minimumDateTime) ?>" required>
                    <label for="fecha_prevista_devolucion">Fecha y hora de devolución</label>
                    <input id="fecha_prevista_devolucion" name="fecha_prevista_devolucion" type="datetime-local" min="<?= $escape($minimumDateTime) ?>" required>

                    <fieldset class="full-width item-picker">
                        <legend>Herramientas del catálogo</legend>
                        <div class="item-picker-list">
                            <?php foreach ($objects as $object): ?>
                                <label class="item-option" for="catalogo-item-<?= (int) $object['id'] ?>">
                                    <span>
                                        <strong><?= $escape($object['nombre']) ?></strong>
                                        <small><?= $escape($object['categoria']) ?> · <?= $escape($object['codigo']) ?> · <?= (int) $object['cantidad_disponible'] ?> disponibles ahora de <?= (int) $object['cantidad_total'] ?></small>
                                        <small>
                                            <?php if ($object['precio_diario'] === null): ?>
                                                Precio diario no cargado
                                            <?php else: ?>
                                                ARS <?= $escape(number_format((float) $object['precio_diario'], 2, ',', '.')) ?> / día
                                            <?php endif; ?>
                                        </small>
                                        <?php if ($object['descripcion']): ?>
                                            <small><?= $escape($object['descripcion']) ?></small>
                                        <?php endif; ?>
                                    </span>
                                    <input
                                        id="catalogo-item-<?= (int) $object['id'] ?>"
                                        name="items[<?= (int) $object['id'] ?>]"
                                        type="number"
                                        min="0"
                                        max="<?= (int) $object['cantidad_total'] ?>"
                                        value="0"
                                        data-price-cents="<?= $object['precio_diario'] === null ? '' : (int) round((float) $object['precio_diario'] * 100) ?>"
                                        data-object-name="<?= $escape($object['nombre']) ?>"
                                        aria-label="Cantidad solicitada de <?= $escape($object['nombre']) ?>"
                                    >
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </fieldset>

                    <section class="estimate-card full-width" aria-labelledby="estimate-title" aria-live="polite">
                        <div>
                            <h3 id="estimate-title">Presupuesto estimado</h3>
                            <p id="estimate-message" class="muted">Selecciona fechas y cantidades para calcular el estimado.</p>
                        </div>
                        <div class="estimate-total">
                            <span>Total orientativo</span>
                            <strong id="estimate-total">—</strong>
                        </div>
                    </section>

                    <label for="observaciones">Observaciones (opcional)</label>
                    <textarea id="observaciones" name="observaciones" rows="3" maxlength="2000"></textarea>
                    <div class="form-buttons full-width">
                        <button type="submit">Enviar solicitud</button>
                    </div>
                </form>
            <?php endif; ?>
        </section>

        <section class="table-section">
            <h2>Mis solicitudes y alquileres</h2>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr><th>N.º</th><th>Herramientas</th><th>Solicitud</th><th>Inicio previsto</th><th>Devolución prevista</th><th>Estado</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($requests as $request): ?>
                            <tr>
                                <td><?= (int) $request['id'] ?></td>
                                <td><?= $escape($request['herramientas'] ?? 'Sin detalle') ?></td>
                                <td><?= $escape(date('d/m/Y H:i', strtotime($request['fecha_creacion']))) ?></td>
                                <td><?= $escape(date('d/m/Y H:i', strtotime($request['fecha_inicio_prevista']))) ?></td>
                                <td><?= $escape(date('d/m/Y H:i', strtotime($request['fecha_prevista_devolucion']))) ?></td>
                                <td>
                                    <?php
                                    $requestStatus = [
                                        'pendiente' => 'Pendiente de aprobación',
                                        'reservado' => 'Reservado',
                                        'activo' => 'Activo',
                                        'vencido' => 'Vencido',
                                        'devuelto' => 'Devuelto',
                                        'rechazado' => 'Rechazado',
                                        'cancelado' => 'Cancelado',
                                    ];
                                    ?>
                                    <?= $escape($requestStatus[$request['estado']] ?? ucfirst($request['estado'])) ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$requests): ?>
                            <tr><td colspan="6">Todavía no tienes solicitudes ni alquileres.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </main>
    <script>
        const startDateInput = document.getElementById('fecha_inicio_prevista');
        const returnDateInput = document.getElementById('fecha_prevista_devolucion');
        const quantityInputs = [...document.querySelectorAll('.item-picker input[type="number"]')];
        const estimateMessage = document.getElementById('estimate-message');
        const estimateTotal = document.getElementById('estimate-total');
        const pesoFormatter = new Intl.NumberFormat('es-AR', {
            style: 'currency',
            currency: 'ARS',
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        });

        if (startDateInput && returnDateInput) {
            const updateReturnMinimum = () => {
                returnDateInput.min = startDateInput.value || startDateInput.min;
            };
            startDateInput.addEventListener('input', updateReturnMinimum);
            updateReturnMinimum();
        }

        const updateEstimate = () => {
            const selectedItems = quantityInputs
                .map((input) => ({
                    input,
                    quantity: Number.parseInt(input.value, 10) || 0,
                    priceCents: input.dataset.priceCents === '' ? null : Number(input.dataset.priceCents),
                    name: input.dataset.objectName,
                }))
                .filter((item) => item.quantity > 0);

            estimateTotal.textContent = '—';
            if (selectedItems.length === 0) {
                estimateMessage.textContent = 'Selecciona fechas y cantidades para calcular el estimado.';
                return;
            }

            const startTimestamp = Date.parse(startDateInput.value);
            const endTimestamp = Date.parse(returnDateInput.value);
            if (
                !Number.isFinite(startTimestamp)
                || !Number.isFinite(endTimestamp)
                || endTimestamp <= startTimestamp
            ) {
                estimateMessage.textContent = 'Indica un período válido; la devolución debe ser posterior al inicio.';
                return;
            }

            const billableDays = Math.max(1, Math.ceil((endTimestamp - startTimestamp) / 86400000));
            const unpricedItems = selectedItems.filter((item) => item.priceCents === null);
            if (unpricedItems.length > 0) {
                estimateMessage.textContent = `Falta cargar el precio diario de: ${unpricedItems.map((item) => item.name).join(', ')}.`;
                return;
            }

            const totalCents = selectedItems.reduce(
                (total, item) => total + item.priceCents * item.quantity * billableDays,
                0
            );
            if (!Number.isSafeInteger(totalCents)) {
                estimateMessage.textContent = 'El importe supera el rango que se puede estimar. Revisa las cantidades y el período.';
                return;
            }

            estimateMessage.textContent = `${billableDays} día(s) facturable(s) · cada período iniciado de 24 horas cuenta como un día. Es un importe orientativo, no una factura ni una reserva confirmada.`;
            estimateTotal.textContent = pesoFormatter.format(totalCents / 100);
        };

        [...quantityInputs, startDateInput, returnDateInput].forEach((input) => {
            input?.addEventListener('input', updateEstimate);
            input?.addEventListener('change', updateEstimate);
        });
    </script>
    <script src="assets/js/ajax-forms.js"></script>
</body>
</html>
