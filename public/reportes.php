<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/config/auth.php';

startAppSession();
requireRole(['administrador', 'encargado']);
$pdo = require __DIR__ . '/../app/config/database.php';
$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$errorMessage = '';
$fromDate = trim((string) ($_GET['desde'] ?? ''));
$toDate = trim((string) ($_GET['hasta'] ?? ''));
$statusFilter = (string) ($_GET['estado'] ?? '');
$allowedStatuses = ['pendiente', 'reservado', 'activo', 'vencido', 'devuelto', 'rechazado', 'cancelado'];
$metrics = ['activos' => 0, 'vencidos' => 0, 'pendientes' => 0, 'reservados' => 0];
$reports = [];

$parseDate = static function (string $value): ?DateTimeImmutable {
    if ($value === '') {
        return null;
    }

    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $errors = DateTimeImmutable::getLastErrors();
    if (
        !$date
        || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
        || $date->format('Y-m-d') !== $value
    ) {
        throw new InvalidArgumentException('Ingresa las fechas con un formato válido.');
    }

    return $date;
};

try {
    $from = $parseDate($fromDate);
    $to = $parseDate($toDate);
    if ($from && $to && $from > $to) {
        throw new InvalidArgumentException('La fecha inicial no puede ser posterior a la fecha final.');
    }
    if ($statusFilter !== '' && !in_array($statusFilter, $allowedStatuses, true)) {
        throw new InvalidArgumentException('Selecciona un estado válido.');
    }

    $metrics = $pdo->query(
        "SELECT
            COALESCE(SUM(
                CASE WHEN estado = 'activo' AND fecha_prevista_devolucion >= NOW()
                     THEN 1 ELSE 0 END
            ), 0) AS activos,
            COALESCE(SUM(
                CASE WHEN estado = 'vencido'
                       OR (estado = 'activo' AND fecha_prevista_devolucion < NOW())
                     THEN 1 ELSE 0 END
            ), 0) AS vencidos,
            COALESCE(SUM(CASE WHEN estado = 'pendiente' THEN 1 ELSE 0 END), 0) AS pendientes,
            COALESCE(SUM(CASE WHEN estado = 'reservado' THEN 1 ELSE 0 END), 0) AS reservados
         FROM prestamos
         WHERE deleted_at IS NULL"
    )->fetch();

    $conditions = ['p.deleted_at IS NULL'];
    $parameters = [];
    if ($from) {
        $conditions[] = 'p.fecha_inicio_prevista >= :desde';
        $parameters['desde'] = $from->format('Y-m-d 00:00:00');
    }
    if ($to) {
        $conditions[] = 'p.fecha_inicio_prevista <= :hasta';
        $parameters['hasta'] = $to->format('Y-m-d 23:59:59');
    }
    if ($statusFilter === 'vencido') {
        $conditions[] = "(p.estado = 'vencido' OR (p.estado = 'activo' AND p.fecha_prevista_devolucion < NOW()))";
    } elseif ($statusFilter === 'activo') {
        $conditions[] = "p.estado = 'activo' AND p.fecha_prevista_devolucion >= NOW()";
    } elseif ($statusFilter !== '') {
        $conditions[] = 'p.estado = :estado';
        $parameters['estado'] = $statusFilter;
    }

    $reportStatement = $pdo->prepare(
        "SELECT p.id, p.fecha_creacion, p.fecha_prestamo,
                p.fecha_inicio_prevista, p.fecha_prevista_devolucion,
                p.fecha_real_devolucion, p.estado,
                u.nombre, u.apellido,
                GROUP_CONCAT(
                    CONCAT(o.nombre, ' × ', d.cantidad)
                    ORDER BY o.nombre
                    SEPARATOR ', '
                ) AS herramientas
         FROM prestamos p
         INNER JOIN usuarios u ON u.id = p.id_usuario
         LEFT JOIN detalle_prestamos d
            ON d.id_prestamo = p.id AND d.deleted_at IS NULL
         LEFT JOIN objetos o ON o.id = d.id_objeto
         WHERE " . implode(' AND ', $conditions) . "
         GROUP BY p.id, p.fecha_creacion, p.fecha_prestamo,
                  p.fecha_inicio_prevista, p.fecha_prevista_devolucion,
                  p.fecha_real_devolucion, p.estado, u.nombre, u.apellido
         ORDER BY p.fecha_prestamo DESC, p.id DESC"
    );
    $reportStatement->execute($parameters);
    $reports = $reportStatement->fetchAll();
} catch (InvalidArgumentException $exception) {
    $errorMessage = $exception->getMessage();
} catch (PDOException $exception) {
    error_log('GestionPrestamos reportes: ' . $exception->getMessage());
    http_response_code(500);
    $errorMessage = 'No se pudieron cargar los reportes. Inténtalo nuevamente más tarde.';
}

$formatDate = static function (?string $date): string {
    return $date ? date('d/m/Y H:i', strtotime($date)) : '—';
};
$statusLabels = [
    'pendiente' => 'Pendiente',
    'reservado' => 'Reservado',
    'activo' => 'Activo',
    'vencido' => 'Vencido',
    'devuelto' => 'Devuelto',
    'rechazado' => 'Rechazado',
    'cancelado' => 'Cancelado',
];

$exportQuery = http_build_query(array_filter([
    'desde' => $fromDate,
    'hasta' => $toDate,
    'estado' => $statusFilter,
    'exportar' => 'csv',
], static fn (string $value): bool => $value !== ''));

if (($_GET['exportar'] ?? '') === 'csv') {
    if ($errorMessage !== '') {
        http_response_code(400);
        header('Content-Type: text/plain; charset=UTF-8');
        echo $errorMessage;
        exit;
    }

    $safeCsvValue = static function (string $value): string {
        if (preg_match('/^[\s\x00-\x1F]*[=+\-@]/u', $value) === 1) {
            return "'" . $value;
        }

        return $value;
    };

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="reporte-alquileres-' . date('Ymd') . '.csv"');
    header('X-Content-Type-Options: nosniff');
    $output = fopen('php://output', 'wb');
    if ($output === false) {
        throw new RuntimeException('No se pudo iniciar la descarga del reporte.');
    }

    fwrite($output, "\xEF\xBB\xBF");
    fputcsv($output, [
        'N.º',
        'Cliente',
        'Herramientas',
        'Fecha de solicitud',
        'Inicio previsto',
        'Inicio real',
        'Devolución prevista',
        'Devolución real',
        'Estado',
    ], ';', '"', '\\');

    foreach ($reports as $report) {
        $displayStatus = $report['estado'];
        if (
            $displayStatus === 'activo'
            && strtotime($report['fecha_prevista_devolucion']) < time()
        ) {
            $displayStatus = 'vencido';
        }

        fputcsv($output, [
            (int) $report['id'],
            $safeCsvValue($report['apellido'] . ', ' . $report['nombre']),
            $safeCsvValue($report['herramientas'] ?? 'Sin detalle'),
            $report['fecha_creacion'],
            $report['fecha_inicio_prevista'],
            in_array($report['estado'], ['pendiente', 'reservado', 'rechazado', 'cancelado'], true)
                ? ''
                : $report['fecha_prestamo'],
            $report['fecha_prevista_devolucion'],
            $report['fecha_real_devolucion'] ?? '',
            $safeCsvValue($statusLabels[$displayStatus] ?? ucfirst($displayStatus)),
        ], ';', '"', '\\');
    }

    fclose($output);
    exit;
}

?><!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Reportes | La Obra</title>
    <link rel="stylesheet" href="assets/css/app.css?v=<?= filemtime(__DIR__ . '/assets/css/app.css') ?>">
</head>
<body>
    <main class="page-card page-wide">
        <header class="page-header">
            <div>
                <p class="eyebrow">La Obra · Alquiler de herramientas</p>
                <h1>Reportes de alquileres</h1>
                <p class="muted">Consulta el estado actual y filtra el historial por fecha y estado.</p>
            </div>
            <nav class="page-actions">
                <a class="button-link button-secondary" href="dashboard.php">Volver al panel</a>
            </nav>
        </header>

        <?php if ($errorMessage !== ''): ?>
            <p class="message error" role="alert"><?= $escape($errorMessage) ?></p>
        <?php endif; ?>

        <section class="dashboard-metrics" aria-label="Resumen actual">
            <article class="metric-card">
                <span class="metric-label">Alquileres activos</span>
                <strong class="metric-value"><?= (int) $metrics['activos'] ?></strong>
            </article>
            <article class="metric-card metric-warning">
                <span class="metric-label">Alquileres vencidos</span>
                <strong class="metric-value"><?= (int) $metrics['vencidos'] ?></strong>
            </article>
            <article class="metric-card">
                <span class="metric-label">Solicitudes pendientes</span>
                <strong class="metric-value"><?= (int) $metrics['pendientes'] ?></strong>
            </article>
            <article class="metric-card">
                <span class="metric-label">Reservas confirmadas</span>
                <strong class="metric-value"><?= (int) $metrics['reservados'] ?></strong>
            </article>
        </section>

        <section class="form-section">
            <h2>Filtrar historial</h2>
            <form method="get" action="reportes.php" class="form-grid form-grid-two">
                <label for="desde">Desde</label>
                <input id="desde" name="desde" type="date" value="<?= $escape($fromDate) ?>">
                <label for="hasta">Hasta</label>
                <input id="hasta" name="hasta" type="date" value="<?= $escape($toDate) ?>">
                <label for="estado">Estado</label>
                <select id="estado" name="estado">
                    <option value="">Todos los estados</option>
                    <?php foreach ($statusLabels as $value => $label): ?>
                        <option value="<?= $escape($value) ?>" <?= $statusFilter === $value ? 'selected' : '' ?>>
                            <?= $escape($label) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <div class="form-buttons full-width">
                    <button type="submit">Aplicar filtros</button>
                    <a class="button-link button-secondary" href="reportes.php">Limpiar</a>
                    <a class="button-link button-secondary" href="reportes.php?<?= $escape($exportQuery) ?>">Descargar CSV</a>
                </div>
            </form>
        </section>

        <section class="table-section">
            <h2>Historial (<?= count($reports) ?> registros)</h2>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>N.º</th>
                            <th>Cliente</th>
                            <th>Herramientas</th>
                            <th>Solicitud</th>
                            <th>Inicio previsto</th>
                            <th>Inicio real</th>
                            <th>Devolución prevista</th>
                            <th>Devolución real</th>
                            <th>Estado</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($reports as $report): ?>
                            <?php
                            $displayStatus = $report['estado'];
                            if (
                                $displayStatus === 'activo'
                                && strtotime($report['fecha_prevista_devolucion']) < time()
                            ) {
                                $displayStatus = 'vencido';
                            }
                            ?>
                            <tr>
                                <td><?= (int) $report['id'] ?></td>
                                <td><?= $escape($report['apellido'] . ', ' . $report['nombre']) ?></td>
                                <td><?= $escape($report['herramientas'] ?? 'Sin detalle') ?></td>
                                <td><?= $escape($formatDate($report['fecha_creacion'])) ?></td>
                                <td><?= $escape($formatDate($report['fecha_inicio_prevista'])) ?></td>
                                <td>
                                    <?= in_array($report['estado'], ['pendiente', 'reservado', 'rechazado', 'cancelado'], true)
                                        ? '—'
                                        : $escape($formatDate($report['fecha_prestamo'])) ?>
                                </td>
                                <td><?= $escape($formatDate($report['fecha_prevista_devolucion'])) ?></td>
                                <td><?= $escape($formatDate($report['fecha_real_devolucion'])) ?></td>
                                <td><?= $escape($statusLabels[$displayStatus] ?? ucfirst($displayStatus)) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$reports): ?>
                            <tr><td colspan="9">No hay alquileres que coincidan con los filtros seleccionados.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </main>
</body>
</html>
