<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/config/auth.php';
require_once __DIR__ . '/../app/config/http.php';
require_once __DIR__ . '/../app/services/AuditoriaService.php';
require_once __DIR__ . '/../app/services/DisponibilidadService.php';

startAppSession();
requireRole(['administrador', 'encargado']);
$user = currentUser();
$pdo = require __DIR__ . '/../app/config/database.php';
$errorMessage = '';

try {
    $pdo->beginTransaction();
    $overdueLoans = $pdo->query(
        "SELECT id
         FROM prestamos
         WHERE estado = 'activo'
           AND fecha_prevista_devolucion < NOW()
           AND deleted_at IS NULL
         FOR UPDATE"
    )->fetchAll(PDO::FETCH_COLUMN);

    if ($overdueLoans) {
        $markLoan = $pdo->prepare("UPDATE prestamos SET estado = 'vencido' WHERE id = :id");
        $markDetails = $pdo->prepare(
            "UPDATE detalle_prestamos
             SET estado_item = 'vencido'
             WHERE id_prestamo = :id
               AND estado_item = 'prestado'
               AND deleted_at IS NULL"
        );
        foreach ($overdueLoans as $loanId) {
            $markLoan->execute(['id' => $loanId]);
            $markDetails->execute(['id' => $loanId]);
            registrarAuditoria(
                $pdo,
                'prestamos',
                (int) $loanId,
                null,
                'marcar_vencido',
                'El préstamo superó su fecha prevista de devolución.'
            );
        }
    }
    $pdo->commit();
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('GestionPrestamos vencimientos: ' . $exception->getMessage());
    $errorMessage = 'No se pudieron actualizar los vencimientos. No se registrará ninguna operación hasta resolver el problema.';
    respondToAjaxError($errorMessage, 500);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $errorMessage === '') {
    // Asistencia IA: agent-host-session://copilotcli/e81861a7-e5fc-4c0d-b3ab-468aa0c93678
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $errorMessage = 'La solicitud expiró. Recarga la página e inténtalo nuevamente.';
        respondToAjaxError($errorMessage, 400);
    } else {
        $action = (string) ($_POST['action'] ?? '');

        try {
            if ($action === 'create') {
                $borrowerId = filter_var($_POST['id_usuario'] ?? null, FILTER_VALIDATE_INT);
                $dueInput = trim((string) ($_POST['fecha_prevista_devolucion'] ?? ''));
                $dueDate = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $dueInput);
                $dateErrors = DateTimeImmutable::getLastErrors();
                $rawItems = $_POST['items'] ?? [];
                $loanNotes = trim((string) ($_POST['observaciones'] ?? ''));

                if ($borrowerId === false || $borrowerId === null) {
                    throw new InvalidArgumentException('Selecciona un usuario válido.');
                }
                if (
                    !$dueDate
                    || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
                    || $dueDate->format('Y-m-d\TH:i') !== $dueInput
                    || $dueDate <= new DateTimeImmutable()
                ) {
                    throw new InvalidArgumentException('La fecha prevista de devolución debe ser posterior a la fecha y hora actuales.');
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
                if (mb_strlen($loanNotes) > 2000) {
                    throw new InvalidArgumentException('Las observaciones no pueden superar 2000 caracteres.');
                }

                $pdo->beginTransaction();
                $borrowerStatement = $pdo->prepare(
                    "SELECT id
                     FROM usuarios
                     WHERE id = :id
                       AND estado = 'activo'
                       AND deleted_at IS NULL
                     FOR UPDATE"
                );
                $borrowerStatement->execute(['id' => $borrowerId]);
                if ($borrowerStatement->fetchColumn() === false) {
                    throw new InvalidArgumentException('El usuario seleccionado no está activo.');
                }

                $overdueStatement = $pdo->prepare(
                    "SELECT COUNT(*)
                     FROM prestamos
                     WHERE id_usuario = :id_usuario
                       AND estado = 'vencido'
                       AND deleted_at IS NULL"
                );
                $overdueStatement->execute(['id_usuario' => $borrowerId]);
                if ((int) $overdueStatement->fetchColumn() > 0) {
                    throw new InvalidArgumentException('El usuario tiene un préstamo vencido pendiente y no puede recibir otro.');
                }

                $loanStatement = $pdo->prepare(
                    "INSERT INTO prestamos
                        (id_usuario, fecha_inicio_prevista, fecha_prevista_devolucion, estado, observaciones)
                     VALUES
                        (:id_usuario, NOW(), :fecha_prevista, 'activo', :observaciones)"
                );
                $loanStatement->execute([
                    'id_usuario' => $borrowerId,
                    'fecha_prevista' => $dueDate->format('Y-m-d H:i:s'),
                    'observaciones' => $loanNotes !== '' ? $loanNotes : null,
                ]);
                $loanId = (int) $pdo->lastInsertId();

                $objectStatement = $pdo->prepare(
                    'SELECT id, codigo, nombre, cantidad_total, cantidad_disponible, estado
                     FROM objetos
                     WHERE id = :id AND deleted_at IS NULL
                     FOR UPDATE'
                );
                $stockUpdate = $pdo->prepare(
                    'UPDATE objetos
                     SET cantidad_disponible = :disponible,
                         estado = :estado
                     WHERE id = :id'
                );
                $detailInsert = $pdo->prepare(
                    "INSERT INTO detalle_prestamos
                        (id_prestamo, id_objeto, cantidad, estado_item)
                     VALUES
                        (:id_prestamo, :id_objeto, :cantidad, 'prestado')"
                );
                $loanItems = [];

                foreach ($items as $objectId => $quantity) {
                    $objectStatement->execute(['id' => $objectId]);
                    $object = $objectStatement->fetch();
                    if (!$object || $object['estado'] !== 'disponible') {
                        throw new InvalidArgumentException('Una de las herramientas seleccionadas no está disponible para alquiler.');
                    }
                    if ((int) $object['cantidad_disponible'] < $quantity) {
                        throw new InvalidArgumentException(
                            'No hay suficientes unidades disponibles de ' . $object['nombre'] . '.'
                        );
                    }

                    $newAvailable = (int) $object['cantidad_disponible'] - $quantity;
                    $newStatus = $newAvailable === 0 ? 'prestado' : 'disponible';
                    $stockUpdate->execute([
                        'disponible' => $newAvailable,
                        'estado' => $newStatus,
                        'id' => $objectId,
                    ]);
                    $detailInsert->execute([
                        'id_prestamo' => $loanId,
                        'id_objeto' => $objectId,
                        'cantidad' => $quantity,
                    ]);
                    $loanItems[] = $object['codigo'] . ' × ' . $quantity;
                }

                registrarAuditoria(
                    $pdo,
                    'prestamos',
                    $loanId,
                    $user['id'],
                    'crear',
                    'Préstamo para el usuario ID ' . $borrowerId . '; herramientas: ' . implode(', ', $loanItems)
                );
                $pdo->commit();
                respondToAjaxSuccess('Alquiler registrado correctamente.');
                setFlashMessage('success', 'Alquiler registrado correctamente.');
                header('Location: prestamos.php');
                exit;
            }

            if (in_array($action, ['approve_request', 'reject_request', 'deliver_reservation', 'cancel_reservation'], true)) {
                $loanId = filter_var($_POST['id_prestamo'] ?? null, FILTER_VALIDATE_INT);
                if ($loanId === false || $loanId === null) {
                    throw new InvalidArgumentException('Selecciona una solicitud válida.');
                }

                $pdo->beginTransaction();
                $loanStatement = $pdo->prepare(
                    "SELECT p.id, p.id_usuario, p.fecha_inicio_prevista,
                            p.fecha_prevista_devolucion,
                            p.estado, u.estado AS estado_usuario
                     FROM prestamos p
                     INNER JOIN usuarios u ON u.id = p.id_usuario
                     WHERE p.id = :id AND p.deleted_at IS NULL
                     FOR UPDATE"
                );
                $loanStatement->execute(['id' => $loanId]);
                $loan = $loanStatement->fetch();
                $expectedState = in_array($action, ['approve_request', 'reject_request'], true)
                    ? 'pendiente'
                    : 'reservado';
                if (!$loan || $loan['estado'] !== $expectedState) {
                    throw new InvalidArgumentException('La solicitud o reserva ya fue procesada o no está disponible.');
                }

                if ($action === 'reject_request') {
                    $rejectDetails = $pdo->prepare(
                        "UPDATE detalle_prestamos
                         SET estado_item = 'rechazado'
                         WHERE id_prestamo = :id AND estado_item = 'solicitado' AND deleted_at IS NULL"
                    );
                    $rejectDetails->execute(['id' => $loanId]);
                    if ($rejectDetails->rowCount() === 0) {
                        throw new InvalidArgumentException('La solicitud no tiene herramientas pendientes de procesar.');
                    }
                    $rejectLoan = $pdo->prepare(
                        "UPDATE prestamos
                         SET estado = 'rechazado'
                         WHERE id = :id AND estado = 'pendiente'"
                    );
                    $rejectLoan->execute(['id' => $loanId]);
                    if ($rejectLoan->rowCount() !== 1) {
                        throw new RuntimeException('No se pudo actualizar el estado de la solicitud.');
                    }

                    registrarAuditoria(
                        $pdo,
                        'prestamos',
                        $loanId,
                        $user['id'],
                        'rechazar_solicitud',
                        'Solicitud de alquiler rechazada. No se modificó el stock.'
                    );
                    $pdo->commit();
                    respondToAjaxSuccess('Solicitud rechazada. El stock no fue modificado.');
                    setFlashMessage('success', 'Solicitud rechazada. El stock no fue modificado.');
                    header('Location: prestamos.php');
                    exit;
                }

                if ($action === 'cancel_reservation') {
                    $reservationDetails = $pdo->prepare(
                        "SELECT id_objeto
                         FROM detalle_prestamos
                         WHERE id_prestamo = :id
                           AND estado_item = 'reservado'
                           AND deleted_at IS NULL
                         ORDER BY id_objeto
                         FOR UPDATE"
                    );
                    $reservationDetails->execute(['id' => $loanId]);
                    $reservedItems = $reservationDetails->fetchAll(PDO::FETCH_COLUMN);
                    if (!$reservedItems) {
                        throw new InvalidArgumentException('La reserva no tiene herramientas reservadas.');
                    }
                    $lockObject = $pdo->prepare(
                        'SELECT id FROM objetos WHERE id = :id AND deleted_at IS NULL FOR UPDATE'
                    );
                    foreach ($reservedItems as $objectId) {
                        $lockObject->execute(['id' => $objectId]);
                    }
                    $cancelDetails = $pdo->prepare(
                        "UPDATE detalle_prestamos
                         SET estado_item = 'cancelado'
                         WHERE id_prestamo = :id AND estado_item = 'reservado' AND deleted_at IS NULL"
                    );
                    $cancelDetails->execute(['id' => $loanId]);
                    $cancelLoan = $pdo->prepare(
                        "UPDATE prestamos
                         SET estado = 'cancelado'
                         WHERE id = :id AND estado = 'reservado'"
                    );
                    $cancelLoan->execute(['id' => $loanId]);
                    if ($cancelLoan->rowCount() !== 1) {
                        throw new RuntimeException('No se pudo cancelar la reserva.');
                    }
                    registrarAuditoria(
                        $pdo,
                        'prestamos',
                        $loanId,
                        $user['id'],
                        'cancelar_reserva',
                        'Reserva cancelada; las unidades quedaron disponibles para otros períodos.'
                    );
                    $pdo->commit();
                    respondToAjaxSuccess('Reserva cancelada. La disponibilidad para esas fechas fue liberada.');
                    setFlashMessage('success', 'Reserva cancelada. La disponibilidad para esas fechas fue liberada.');
                    header('Location: prestamos.php');
                    exit;
                }

                if ($action === 'deliver_reservation') {
                    if (strtotime($loan['fecha_inicio_prevista']) > time()) {
                        throw new InvalidArgumentException('Todavía no llegó la fecha prevista para entregar estas herramientas.');
                    }
                    if (strtotime($loan['fecha_prevista_devolucion']) <= time()) {
                        throw new InvalidArgumentException('El período de esta reserva ya terminó. Cancélala para liberar la disponibilidad.');
                    }
                    if ($loan['estado_usuario'] !== 'activo') {
                        throw new InvalidArgumentException('El cliente no tiene una cuenta activa y no se puede concretar la entrega.');
                    }

                    $reservedDetailsStatement = $pdo->prepare(
                        "SELECT id, id_objeto, cantidad
                         FROM detalle_prestamos
                         WHERE id_prestamo = :id
                           AND estado_item = 'reservado'
                           AND deleted_at IS NULL
                         ORDER BY id_objeto
                         FOR UPDATE"
                    );
                    $reservedDetailsStatement->execute(['id' => $loanId]);
                    $reservedDetails = $reservedDetailsStatement->fetchAll();
                    if (!$reservedDetails) {
                        throw new InvalidArgumentException('La reserva no tiene herramientas pendientes de entrega.');
                    }
                    $objectStatement = $pdo->prepare(
                        'SELECT id, codigo, nombre, cantidad_disponible, estado
                         FROM objetos
                         WHERE id = :id AND deleted_at IS NULL
                         FOR UPDATE'
                    );
                    $stockUpdate = $pdo->prepare(
                        'UPDATE objetos SET cantidad_disponible = :disponible, estado = :estado WHERE id = :id'
                    );
                    $activateDetail = $pdo->prepare(
                        "UPDATE detalle_prestamos
                         SET estado_item = 'prestado'
                         WHERE id = :id AND estado_item = 'reservado'"
                    );
                    $deliveredItems = [];
                    foreach ($reservedDetails as $detail) {
                        $objectStatement->execute(['id' => $detail['id_objeto']]);
                        $object = $objectStatement->fetch();
                        if (
                            !$object
                            || $object['estado'] === 'dado_de_baja'
                            || (int) $object['cantidad_disponible'] < (int) $detail['cantidad']
                        ) {
                            $name = $object['nombre'] ?? ('ID ' . $detail['id_objeto']);
                            throw new InvalidArgumentException(
                                'No hay unidades físicas suficientes de ' . $name . ' para concretar la entrega. La reserva sigue vigente.'
                            );
                        }
                        $newAvailable = (int) $object['cantidad_disponible'] - (int) $detail['cantidad'];
                        $stockUpdate->execute([
                            'disponible' => $newAvailable,
                            'estado' => $newAvailable === 0 ? 'prestado' : 'disponible',
                            'id' => $object['id'],
                        ]);
                        $activateDetail->execute(['id' => $detail['id']]);
                        if ($activateDetail->rowCount() !== 1) {
                            throw new RuntimeException('No se pudo confirmar la entrega de una herramienta reservada.');
                        }
                        $deliveredItems[] = $object['codigo'] . ' × ' . $detail['cantidad'];
                    }

                    $activateLoan = $pdo->prepare(
                        "UPDATE prestamos
                         SET estado = 'activo', fecha_prestamo = NOW()
                         WHERE id = :id AND estado = 'reservado'"
                    );
                    $activateLoan->execute(['id' => $loanId]);
                    if ($activateLoan->rowCount() !== 1) {
                        throw new RuntimeException('No se pudo activar la reserva.');
                    }
                    registrarAuditoria(
                        $pdo,
                        'prestamos',
                        $loanId,
                        $user['id'],
                        'entregar_reserva',
                        'Reserva entregada y alquiler activado; stock físico descontado: '
                            . implode(', ', $deliveredItems)
                    );
                    $pdo->commit();
                    respondToAjaxSuccess('Entrega confirmada. El alquiler está activo y se actualizó el stock.');
                    setFlashMessage('success', 'Entrega confirmada. El alquiler está activo y se actualizó el stock.');
                    header('Location: prestamos.php');
                    exit;
                }

                if ($loan['estado_usuario'] !== 'activo') {
                    throw new InvalidArgumentException('El cliente no tiene una cuenta activa y no se puede aprobar la solicitud.');
                }
                $requestedStart = new DateTimeImmutable($loan['fecha_inicio_prevista']);
                $requestedEnd = new DateTimeImmutable($loan['fecha_prevista_devolucion']);
                $now = new DateTimeImmutable();
                if ($requestedEnd <= $now || $requestedEnd <= $requestedStart) {
                    throw new InvalidArgumentException('El período solicitado ya terminó o tiene fechas inválidas. Rechaza la solicitud y pide al cliente que envíe otra.');
                }
                $startImmediately = $requestedStart <= $now;
                $availabilityStart = $startImmediately ? $now : $requestedStart;

                $detailsStatement = $pdo->prepare(
                    "SELECT id, id_objeto, cantidad
                     FROM detalle_prestamos
                     WHERE id_prestamo = :id
                       AND estado_item = 'solicitado'
                       AND deleted_at IS NULL
                     ORDER BY id_objeto
                     FOR UPDATE"
                );
                $detailsStatement->execute(['id' => $loanId]);
                $requestedDetails = $detailsStatement->fetchAll();
                if (!$requestedDetails) {
                    throw new InvalidArgumentException('La solicitud no tiene herramientas pendientes de procesar.');
                }

                $objectStatement = $pdo->prepare(
                    'SELECT id, codigo, nombre, cantidad_total, cantidad_disponible, estado
                     FROM objetos
                     WHERE id = :id AND deleted_at IS NULL
                     FOR UPDATE'
                );
                $newDetailState = $startImmediately ? 'prestado' : 'reservado';
                $detailUpdate = $pdo->prepare(
                    "UPDATE detalle_prestamos
                     SET estado_item = :estado
                     WHERE id = :id AND estado_item = 'solicitado'"
                );
                $approvedItems = [];
                foreach ($requestedDetails as $detail) {
                    $objectStatement->execute(['id' => $detail['id_objeto']]);
                    $object = $objectStatement->fetch();
                    if (!$object || $object['estado'] === 'dado_de_baja') {
                        $name = $object['nombre'] ?? ('ID ' . $detail['id_objeto']);
                        throw new InvalidArgumentException(
                            'La herramienta ' . $name . ' ya no está disponible para alquilar.'
                        );
                    }

                    $availableForPeriod = unidadesDisponiblesEnPeriodo(
                        $pdo,
                        (int) $object['id'],
                        (int) $object['cantidad_total'],
                        (int) $object['cantidad_disponible'],
                        $availabilityStart,
                        $requestedEnd
                    );
                    if ($availableForPeriod < (int) $detail['cantidad']) {
                        throw new InvalidArgumentException(
                            'No hay unidades suficientes de ' . $object['nombre'] . ' para el período solicitado. La solicitud sigue pendiente y no se reservó.'
                        );
                    }
                    if (
                        $startImmediately
                        && (int) $object['cantidad_disponible'] < (int) $detail['cantidad']
                    ) {
                        throw new InvalidArgumentException(
                            'La herramienta ' . $object['nombre'] . ' tiene disponibilidad futura, pero no unidades físicas para entregar ahora.'
                        );
                    }

                    if ($startImmediately) {
                        $newAvailable = (int) $object['cantidad_disponible'] - (int) $detail['cantidad'];
                        $stockUpdate = $pdo->prepare(
                            'UPDATE objetos
                             SET cantidad_disponible = :disponible, estado = :estado
                             WHERE id = :id'
                        );
                        $stockUpdate->execute([
                            'disponible' => $newAvailable,
                            'estado' => $newAvailable === 0 ? 'prestado' : 'disponible',
                            'id' => $object['id'],
                        ]);
                    }
                    $detailUpdate->execute(['estado' => $newDetailState, 'id' => $detail['id']]);
                    if ($detailUpdate->rowCount() !== 1) {
                        throw new RuntimeException('No se pudo confirmar una de las herramientas solicitadas.');
                    }
                    $approvedItems[] = $object['codigo'] . ' × ' . $detail['cantidad']
                        . ' (' . $availableForPeriod . ' disponibles para el período)';
                }

                $approveLoan = $pdo->prepare(
                    "UPDATE prestamos
                     SET estado = :estado,
                         fecha_prestamo = CASE WHEN :iniciar_ahora = 1 THEN NOW() ELSE fecha_prestamo END
                     WHERE id = :id AND estado = 'pendiente'"
                );
                $approveLoan->execute([
                    'estado' => $startImmediately ? 'activo' : 'reservado',
                    'iniciar_ahora' => $startImmediately ? 1 : 0,
                    'id' => $loanId,
                ]);
                if ($approveLoan->rowCount() !== 1) {
                    throw new RuntimeException('No se pudo aprobar la solicitud.');
                }

                registrarAuditoria(
                    $pdo,
                    'prestamos',
                    $loanId,
                    $user['id'],
                    'aprobar_solicitud',
                    ($startImmediately
                        ? 'Solicitud aprobada con entrega inmediata; stock descontado: '
                        : 'Solicitud aprobada y reserva confirmada para el período solicitado; el stock físico se descontará al entregar: ')
                        . implode(', ', $approvedItems)
                );
                $pdo->commit();
                respondToAjaxSuccess(
                    $startImmediately
                        ? 'Solicitud aprobada. El alquiler está activo y el stock fue actualizado.'
                        : 'Solicitud aprobada. Las unidades quedaron reservadas para el período; el stock físico se descontará al confirmar la entrega.'
                );
                setFlashMessage(
                    'success',
                    $startImmediately
                        ? 'Solicitud aprobada y entregada. El alquiler está activo y se actualizó el stock.'
                        : 'Solicitud aprobada. Las unidades quedaron reservadas para el período; el stock físico se descontará al confirmar la entrega.'
                );
                header('Location: prestamos.php');
                exit;
            }

            if ($action === 'return_item') {
                $detailId = filter_var($_POST['id_detalle'] ?? null, FILTER_VALIDATE_INT);
                $returnNotes = trim((string) ($_POST['observaciones'] ?? ''));
                $returnCondition = (string) ($_POST['condicion'] ?? '');
                if ($detailId === false || $detailId === null) {
                    throw new InvalidArgumentException('Selecciona una línea de alquiler válida.');
                }
                if (!in_array($returnCondition, ['devuelto', 'daniado'], true)) {
                    throw new InvalidArgumentException('Selecciona la condición en que se recibió la herramienta.');
                }
                if (mb_strlen($returnNotes) > 1000) {
                    throw new InvalidArgumentException('La observación de devolución no puede superar 1000 caracteres.');
                }

                $pdo->beginTransaction();
                $detailStatement = $pdo->prepare(
                    "SELECT d.id, d.id_prestamo, d.id_objeto, d.cantidad,
                            d.estado_item, p.estado AS estado_prestamo,
                            p.fecha_prevista_devolucion, o.codigo, o.nombre,
                            o.cantidad_total, o.cantidad_disponible, o.estado AS estado_objeto
                     FROM detalle_prestamos d
                     INNER JOIN prestamos p ON p.id = d.id_prestamo
                     INNER JOIN objetos o ON o.id = d.id_objeto
                     WHERE d.id = :id
                       AND d.deleted_at IS NULL
                       AND p.deleted_at IS NULL
                       AND o.deleted_at IS NULL
                     FOR UPDATE"
                );
                $detailStatement->execute(['id' => $detailId]);
                $detail = $detailStatement->fetch();
                if (
                    !$detail
                    || !in_array($detail['estado_item'], ['prestado', 'vencido'], true)
                    || !in_array($detail['estado_prestamo'], ['activo', 'vencido'], true)
                ) {
                    throw new InvalidArgumentException('Esta línea ya fue devuelta o no tiene un alquiler activo.');
                }

                $newAvailable = (int) $detail['cantidad_disponible'];
                if ($returnCondition === 'devuelto') {
                    $newAvailable += (int) $detail['cantidad'];
                }
                if ($newAvailable > (int) $detail['cantidad_total']) {
                    throw new RuntimeException('La devolución superaría el stock total registrado para esta herramienta.');
                }

                if ($returnCondition === 'daniado') {
                    $objectStatus = $detail['estado_objeto'] === 'dado_de_baja'
                        ? 'dado_de_baja'
                        : 'en_reparacion';
                } else {
                    $objectStatus = $detail['estado_objeto'] === 'prestado'
                        ? 'disponible'
                        : $detail['estado_objeto'];
                }
                $stockStatement = $pdo->prepare(
                    'UPDATE objetos
                     SET cantidad_disponible = :disponible, estado = :estado
                     WHERE id = :id'
                );
                $stockStatement->execute([
                    'disponible' => $newAvailable,
                    'estado' => $objectStatus,
                    'id' => $detail['id_objeto'],
                ]);

                $returnStatement = $pdo->prepare(
                    'UPDATE detalle_prestamos
                     SET estado_item = :estado_item, fecha_devolucion_real = NOW(),
                         observaciones = :observaciones
                     WHERE id = :id'
                );
                $returnStatement->execute([
                    'estado_item' => $returnCondition,
                    'observaciones' => $returnNotes !== '' ? $returnNotes : null,
                    'id' => $detailId,
                ]);

                $remainingStatement = $pdo->prepare(
                    "SELECT COUNT(*)
                     FROM detalle_prestamos
                     WHERE id_prestamo = :id_prestamo
                       AND estado_item IN ('prestado', 'vencido')
                       AND deleted_at IS NULL"
                );
                $remainingStatement->execute(['id_prestamo' => $detail['id_prestamo']]);
                $hasRemainingItems = (int) $remainingStatement->fetchColumn() > 0;
                $loanState = 'devuelto';
                $returnedAt = date('Y-m-d H:i:s');

                if ($hasRemainingItems) {
                    $loanState = strtotime($detail['fecha_prevista_devolucion']) < time() ? 'vencido' : 'activo';
                    $returnedAt = null;
                }

                $loanUpdate = $pdo->prepare(
                    'UPDATE prestamos
                     SET estado = :estado, fecha_real_devolucion = :fecha_real
                     WHERE id = :id'
                );
                $loanUpdate->execute([
                    'estado' => $loanState,
                    'fecha_real' => $returnedAt,
                    'id' => $detail['id_prestamo'],
                ]);

                registrarAuditoria(
                    $pdo,
                    'prestamos',
                    (int) $detail['id_prestamo'],
                    $user['id'],
                    'devolver',
                    'Devolución registrada para ' . $detail['codigo'] . ' (' . $detail['nombre'] . '), cantidad ' . $detail['cantidad']
                        . ($returnCondition === 'daniado' ? '; herramienta marcada para reparación' : '')
                        . ($returnNotes !== '' ? '. Observación: ' . $returnNotes : '')
                );
                $pdo->commit();
                respondToAjaxSuccess(
                    $returnCondition === 'daniado'
                        ? 'Devolución registrada. La herramienta quedó marcada para reparación y no se agregó al stock disponible.'
                        : 'Devolución registrada. Se actualizó el stock de la herramienta.'
                );
                setFlashMessage(
                    'success',
                    $returnCondition === 'daniado'
                        ? 'Devolución registrada. La herramienta quedó marcada para reparación y no se agregó al stock disponible.'
                        : 'Devolución registrada. Se actualizó el stock de la herramienta.'
                );
                header('Location: prestamos.php');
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
            error_log('GestionPrestamos alquileres: ' . $exception->getMessage());
            $errorMessage = 'No se pudo registrar la operación. Revisa los datos e inténtalo otra vez.';
            respondToAjaxError($errorMessage, 500);
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('GestionPrestamos alquileres: ' . $exception->getMessage());
            $errorMessage = $exception->getMessage() === 'La devolución superaría el stock total registrado para esta herramienta.'
                ? $exception->getMessage()
                : 'No se pudo completar la operación. No se aplicaron cambios.';
            respondToAjaxError($errorMessage, 500);
        }
    }
}

$flashMessage = takeFlashMessage();
$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$borrowers = $pdo->query(
    "SELECT id, nombre, apellido, documento
     FROM usuarios
     WHERE estado = 'activo'
       AND deleted_at IS NULL
       AND id_rol = (SELECT id FROM roles WHERE nombre = 'usuario')
     ORDER BY apellido, nombre"
)->fetchAll();
$availableObjects = $pdo->query(
    "SELECT id, codigo, nombre, cantidad_disponible
     FROM objetos
     WHERE estado = 'disponible'
       AND cantidad_disponible > 0
       AND deleted_at IS NULL
     ORDER BY nombre"
)->fetchAll();
$openDetails = $pdo->query(
    "SELECT d.id AS detalle_id, d.cantidad, d.estado_item, d.id_prestamo,
            p.fecha_prevista_devolucion, p.estado AS estado_prestamo,
            u.nombre, u.apellido, u.documento,
            o.codigo, o.nombre AS objeto, o.cantidad_total, o.cantidad_disponible
     FROM detalle_prestamos d
     INNER JOIN prestamos p ON p.id = d.id_prestamo
     INNER JOIN usuarios u ON u.id = p.id_usuario
     INNER JOIN objetos o ON o.id = d.id_objeto
     WHERE d.estado_item IN ('prestado', 'vencido')
       AND d.deleted_at IS NULL
       AND p.estado IN ('activo', 'vencido')
       AND p.deleted_at IS NULL
     ORDER BY p.fecha_prevista_devolucion, p.id, o.nombre"
)->fetchAll();
$pendingRequests = $pdo->query(
    "SELECT p.id, p.fecha_creacion, p.fecha_inicio_prevista,
            p.fecha_prevista_devolucion, p.observaciones,
            u.nombre, u.apellido, u.documento,
            GROUP_CONCAT(
                CONCAT(o.codigo, ' · ', o.nombre, ' × ', d.cantidad)
                ORDER BY o.nombre
                SEPARATOR ', '
            ) AS herramientas
     FROM prestamos p
     INNER JOIN usuarios u ON u.id = p.id_usuario
     INNER JOIN detalle_prestamos d
        ON d.id_prestamo = p.id AND d.estado_item = 'solicitado' AND d.deleted_at IS NULL
     INNER JOIN objetos o ON o.id = d.id_objeto
     WHERE p.estado = 'pendiente' AND p.deleted_at IS NULL
     GROUP BY p.id, p.fecha_creacion, p.fecha_inicio_prevista,
              p.fecha_prevista_devolucion, p.observaciones,
              u.nombre, u.apellido, u.documento
     ORDER BY p.fecha_inicio_prevista, p.id"
)->fetchAll();
$reservations = $pdo->query(
    "SELECT p.id, p.fecha_inicio_prevista, p.fecha_prevista_devolucion,
            u.nombre, u.apellido, u.documento,
            GROUP_CONCAT(
                CONCAT(o.codigo, ' · ', o.nombre, ' × ', d.cantidad)
                ORDER BY o.nombre
                SEPARATOR ', '
            ) AS herramientas
     FROM prestamos p
     INNER JOIN usuarios u ON u.id = p.id_usuario
     INNER JOIN detalle_prestamos d
        ON d.id_prestamo = p.id AND d.estado_item = 'reservado' AND d.deleted_at IS NULL
     INNER JOIN objetos o ON o.id = d.id_objeto
     WHERE p.estado = 'reservado' AND p.deleted_at IS NULL
     GROUP BY p.id, p.fecha_inicio_prevista, p.fecha_prevista_devolucion,
              u.nombre, u.apellido, u.documento
     ORDER BY p.fecha_inicio_prevista, p.id"
)->fetchAll();
$loans = $pdo->query(
    "SELECT p.id, p.fecha_prestamo, p.fecha_inicio_prevista,
            p.fecha_prevista_devolucion,
            p.fecha_real_devolucion, p.estado,
            u.nombre, u.apellido,
            COUNT(d.id) AS cantidad_lineas,
            COALESCE(SUM(d.cantidad), 0) AS cantidad_herramientas
     FROM prestamos p
     INNER JOIN usuarios u ON u.id = p.id_usuario
     LEFT JOIN detalle_prestamos d ON d.id_prestamo = p.id AND d.deleted_at IS NULL
     WHERE p.deleted_at IS NULL
     GROUP BY p.id, p.fecha_prestamo, p.fecha_inicio_prevista, p.fecha_prevista_devolucion,
              p.fecha_real_devolucion, p.estado, u.nombre, u.apellido
     ORDER BY p.id DESC
     LIMIT 100"
)->fetchAll();

?><!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Alquileres | La Obra</title>
    <link rel="stylesheet" href="assets/css/app.css?v=<?= filemtime(__DIR__ . '/assets/css/app.css') ?>">
</head>
<body>
    <main class="page-card page-wide">
        <header class="page-header">
            <div>
                <p class="eyebrow">La Obra · Alquiler de herramientas</p>
                <h1>Alquileres y devoluciones</h1>
                <p class="muted">Registra salidas, controla vencimientos y procesa devoluciones.</p>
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

        <section class="table-section">
            <h2>Solicitudes de alquiler pendientes</h2>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr><th>N.º</th><th>Cliente</th><th>Herramientas solicitadas</th><th>Fecha de solicitud</th><th>Inicio previsto</th><th>Devolución prevista</th><th>Observaciones</th><th>Acciones</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($pendingRequests as $request): ?>
                            <tr>
                                <td><?= (int) $request['id'] ?></td>
                                <td>
                                    <?= $escape($request['apellido'] . ', ' . $request['nombre']) ?>
                                    <?= $request['documento'] ? ' · ' . $escape($request['documento']) : '' ?>
                                </td>
                                <td><?= $escape($request['herramientas']) ?></td>
                                <td><?= $escape(date('d/m/Y H:i', strtotime($request['fecha_creacion']))) ?></td>
                                <td><?= $escape(date('d/m/Y H:i', strtotime($request['fecha_inicio_prevista']))) ?></td>
                                <td><?= $escape(date('d/m/Y H:i', strtotime($request['fecha_prevista_devolucion']))) ?></td>
                                <td><?= $escape($request['observaciones'] ?: '—') ?></td>
                                <td>
                                    <div class="form-buttons">
                                        <form
                                            method="post"
                                            action="prestamos.php"
                                            data-confirm="¿Aprobar esta solicitud? Si el inicio es futuro, quedará reservada para las fechas indicadas."
                                        >
                                            <input type="hidden" name="csrf_token" value="<?= $escape(csrfToken()) ?>">
                                            <input type="hidden" name="action" value="approve_request">
                                            <input type="hidden" name="id_prestamo" value="<?= (int) $request['id'] ?>">
                                            <button
                                                class="compact-button"
                                                type="submit"
                                            >Aprobar / reservar</button>
                                        </form>
                                        <form
                                            method="post"
                                            action="prestamos.php"
                                            data-confirm="¿Rechazar esta solicitud? Esta acción no modificará el stock."
                                        >
                                            <input type="hidden" name="csrf_token" value="<?= $escape(csrfToken()) ?>">
                                            <input type="hidden" name="action" value="reject_request">
                                            <input type="hidden" name="id_prestamo" value="<?= (int) $request['id'] ?>">
                                            <button
                                                class="compact-button button-secondary"
                                                type="submit"
                                            >Rechazar</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$pendingRequests): ?>
                            <tr><td colspan="8">No hay solicitudes pendientes.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="table-section">
            <h2>Reservas aprobadas pendientes de entrega</h2>
            <p class="muted">Estas unidades están reservadas para el período indicado. El stock físico se descuenta al confirmar la entrega.</p>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr><th>N.º</th><th>Cliente</th><th>Herramientas</th><th>Inicio previsto</th><th>Devolución prevista</th><th>Acciones</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($reservations as $reservation): ?>
                            <?php $readyForDelivery = strtotime($reservation['fecha_inicio_prevista']) <= time(); ?>
                            <tr>
                                <td><?= (int) $reservation['id'] ?></td>
                                <td><?= $escape($reservation['apellido'] . ', ' . $reservation['nombre']) ?></td>
                                <td><?= $escape($reservation['herramientas']) ?></td>
                                <td><?= $escape(date('d/m/Y H:i', strtotime($reservation['fecha_inicio_prevista']))) ?></td>
                                <td><?= $escape(date('d/m/Y H:i', strtotime($reservation['fecha_prevista_devolucion']))) ?></td>
                                <td>
                                    <div class="form-buttons">
                                        <form
                                            method="post"
                                            action="prestamos.php"
                                            data-confirm="¿Confirmar la entrega? El alquiler quedará activo y se descontará el stock físico."
                                        >
                                            <input type="hidden" name="csrf_token" value="<?= $escape(csrfToken()) ?>">
                                            <input type="hidden" name="action" value="deliver_reservation">
                                            <input type="hidden" name="id_prestamo" value="<?= (int) $reservation['id'] ?>">
                                            <button
                                                class="compact-button"
                                                type="submit"
                                                <?= $readyForDelivery ? '' : 'disabled' ?>
                                            >
                                                Confirmar entrega
                                            </button>
                                        </form>
                                        <form
                                            method="post"
                                            action="prestamos.php"
                                            data-confirm="¿Cancelar esta reserva? Se liberará la disponibilidad para esas fechas."
                                        >
                                            <input type="hidden" name="csrf_token" value="<?= $escape(csrfToken()) ?>">
                                            <input type="hidden" name="action" value="cancel_reservation">
                                            <input type="hidden" name="id_prestamo" value="<?= (int) $reservation['id'] ?>">
                                            <button
                                                class="compact-button button-secondary"
                                                type="submit"
                                            >Cancelar reserva</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$reservations): ?>
                            <tr><td colspan="6">No hay reservas pendientes de entrega.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="form-section">
            <h2>Registrar alquiler</h2>
            <?php if (!$borrowers): ?>
                <p class="muted">No hay usuarios activos para registrar un alquiler.</p>
            <?php elseif (!$availableObjects): ?>
                <p class="muted">No hay herramientas disponibles. Revisa el inventario antes de registrar un alquiler.</p>
            <?php else: ?>
                <form method="post" action="prestamos.php" class="form-grid form-grid-two">
                    <input type="hidden" name="csrf_token" value="<?= $escape(csrfToken()) ?>">
                    <input type="hidden" name="action" value="create">
                    <label for="id_usuario">Usuario que alquila</label>
                    <select id="id_usuario" name="id_usuario" required>
                        <option value="">Selecciona un usuario</option>
                        <?php foreach ($borrowers as $borrower): ?>
                            <option value="<?= (int) $borrower['id'] ?>">
                                <?= $escape($borrower['apellido'] . ', ' . $borrower['nombre']) ?>
                                <?= $borrower['documento'] ? ' · ' . $escape($borrower['documento']) : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <label for="fecha_prevista_devolucion">Fecha y hora prevista de devolución</label>
                    <input id="fecha_prevista_devolucion" name="fecha_prevista_devolucion" type="datetime-local" required>

                    <fieldset class="full-width item-picker">
                        <legend>Herramientas y cantidades</legend>
                        <div class="item-picker-list">
                            <?php foreach ($availableObjects as $object): ?>
                                <label class="item-option" for="item-<?= (int) $object['id'] ?>">
                                    <span>
                                        <strong><?= $escape($object['nombre']) ?></strong>
                                        <small><?= $escape($object['codigo']) ?> · <?= (int) $object['cantidad_disponible'] ?> disponibles</small>
                                    </span>
                                    <input
                                        id="item-<?= (int) $object['id'] ?>"
                                        name="items[<?= (int) $object['id'] ?>]"
                                        type="number"
                                        min="0"
                                        max="<?= (int) $object['cantidad_disponible'] ?>"
                                        value="0"
                                        aria-label="Cantidad de <?= $escape($object['nombre']) ?>"
                                    >
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </fieldset>

                    <label for="observaciones">Observaciones</label>
                    <textarea id="observaciones" name="observaciones" rows="3" maxlength="2000"></textarea>
                    <div class="form-buttons full-width">
                        <button type="submit">Registrar alquiler</button>
                    </div>
                </form>
            <?php endif; ?>
        </section>

        <section class="table-section">
            <h2>Devoluciones pendientes</h2>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr><th>Alquiler</th><th>Usuario</th><th>Herramienta</th><th>Cantidad</th><th>Devolución prevista</th><th>Estado</th><th>Acción</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($openDetails as $detail): ?>
                            <tr>
                                <td>#<?= (int) $detail['id_prestamo'] ?></td>
                                <td><?= $escape($detail['apellido'] . ', ' . $detail['nombre']) ?></td>
                                <td><?= $escape($detail['codigo'] . ' · ' . $detail['objeto']) ?></td>
                                <td><?= (int) $detail['cantidad'] ?></td>
                                <td><?= $escape(date('d/m/Y H:i', strtotime($detail['fecha_prevista_devolucion']))) ?></td>
                                <td><?= $detail['estado_prestamo'] === 'vencido' ? 'Vencido' : 'Activo' ?></td>
                                <td>
                                    <form
                                        method="post"
                                        action="prestamos.php"
                                        class="return-form"
                                        data-confirm="<?= $escape(
                                            '¿Confirmas la devolución de ' . $detail['cantidad'] . ' unidad(es) de '
                                            . $detail['objeto'] . ' (' . $detail['codigo'] . ') para '
                                            . $detail['apellido'] . ', ' . $detail['nombre']
                                            . ' en el alquiler #' . $detail['id_prestamo'] . '?'
                                        ) ?>"
                                    >
                                        <input type="hidden" name="csrf_token" value="<?= $escape(csrfToken()) ?>">
                                        <input type="hidden" name="action" value="return_item">
                                        <input type="hidden" name="id_detalle" value="<?= (int) $detail['detalle_id'] ?>">
                                        <label for="return-condition-<?= (int) $detail['detalle_id'] ?>">Condición al recibirla</label>
                                        <select id="return-condition-<?= (int) $detail['detalle_id'] ?>" name="condicion" required>
                                            <option value="">Selecciona una condición</option>
                                            <option value="devuelto">En buen estado</option>
                                            <option value="daniado">Dañada · enviar a reparación (no vuelve al stock)</option>
                                        </select>
                                        <label for="return-notes-<?= (int) $detail['detalle_id'] ?>">Observación (opcional)</label>
                                        <input id="return-notes-<?= (int) $detail['detalle_id'] ?>" type="text" name="observaciones" maxlength="1000" placeholder="Estado, accesorios, daños...">
                                        <button
                                            class="compact-button"
                                            type="submit"
                                        >Confirmar devolución</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$openDetails): ?>
                            <tr><td colspan="7">No hay devoluciones pendientes.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="table-section">
            <h2>Historial de alquileres recientes</h2>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr><th>N.º</th><th>Usuario</th><th>Inicio previsto / real</th><th>Devolución prevista</th><th>Herramientas</th><th>Estado</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($loans as $loan): ?>
                            <tr>
                                <td><?= (int) $loan['id'] ?></td>
                                <td><?= $escape($loan['apellido'] . ', ' . $loan['nombre']) ?></td>
                                <td>
                                    <?= $escape(date(
                                        'd/m/Y H:i',
                                        strtotime(in_array($loan['estado'], ['pendiente', 'reservado'], true)
                                            ? $loan['fecha_inicio_prevista']
                                            : $loan['fecha_prestamo'])
                                    )) ?>
                                </td>
                                <td><?= $escape(date('d/m/Y H:i', strtotime($loan['fecha_prevista_devolucion']))) ?></td>
                                <td><?= (int) $loan['cantidad_herramientas'] ?></td>
                                <td><?= $escape([
                                    'pendiente' => 'Pendiente',
                                    'reservado' => 'Reservado',
                                    'activo' => 'Activo',
                                    'vencido' => 'Vencido',
                                    'devuelto' => 'Devuelto',
                                    'rechazado' => 'Rechazado',
                                    'cancelado' => 'Cancelado',
                                ][$loan['estado']] ?? ucfirst($loan['estado'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$loans): ?>
                            <tr><td colspan="6">Todavía no hay alquileres registrados.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </main>
    <dialog class="confirm-dialog" aria-labelledby="confirm-dialog-title" aria-describedby="confirm-dialog-message">
        <form method="dialog" class="confirm-dialog-content">
            <h2 id="confirm-dialog-title">Confirmar operación</h2>
            <p id="confirm-dialog-message"></p>
            <div class="form-buttons">
                <button class="button-secondary" type="submit" value="cancel">Volver</button>
                <button type="button" data-confirm-submit>Continuar</button>
            </div>
        </form>
    </dialog>
    <script>
        const confirmDialog = document.querySelector('.confirm-dialog');
        const confirmMessage = document.getElementById('confirm-dialog-message');
        let pendingForm = null;

        document.querySelectorAll('form').forEach((form) => {
            form.addEventListener('submit', (event) => {
                if (!form.dataset.confirm) {
                    return;
                }
                if (form.dataset.confirmed === 'true') {
                    delete form.dataset.confirmed;
                    return;
                }

                event.preventDefault();
                pendingForm = form;
                confirmMessage.textContent = form.dataset.confirm;
                confirmDialog.showModal();
            });
        });

        document.querySelector('[data-confirm-submit]').addEventListener('click', () => {
            if (!pendingForm) {
                return;
            }

            const form = pendingForm;
            pendingForm = null;
            confirmDialog.close();
            form.dataset.confirmed = 'true';
            form.requestSubmit();
        });

        confirmDialog.addEventListener('close', () => {
            pendingForm = null;
        });
    </script>
    <script src="assets/js/ajax-forms.js"></script>
</body>
</html>
