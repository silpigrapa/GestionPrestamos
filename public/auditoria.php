<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/config/auth.php';

startAppSession();
requireRole(['administrador']);
$pdo = require __DIR__ . '/../app/config/database.php';
$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$errorMessage = '';
$fromDate = trim((string) ($_GET['desde'] ?? ''));
$toDate = trim((string) ($_GET['hasta'] ?? ''));
$actionFilter = trim((string) ($_GET['accion'] ?? ''));
$tableFilter = trim((string) ($_GET['tabla'] ?? ''));
$userFilter = trim((string) ($_GET['usuario'] ?? ''));
$page = filter_var($_GET['pagina'] ?? 1, FILTER_VALIDATE_INT);
$page = $page !== false && $page > 0 ? $page : 1;
$pageSize = 50;
$actions = [];
$tables = [];
$users = [];
$entries = [];
$totalEntries = 0;
$totalPages = 1;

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

    $actions = $pdo->query(
        'SELECT DISTINCT accion FROM auditoria ORDER BY accion'
    )->fetchAll(PDO::FETCH_COLUMN);
    $tables = $pdo->query(
        'SELECT DISTINCT tabla_afectada FROM auditoria ORDER BY tabla_afectada'
    )->fetchAll(PDO::FETCH_COLUMN);
    $users = $pdo->query(
        'SELECT id, nombre, apellido
         FROM usuarios
         ORDER BY apellido, nombre'
    )->fetchAll();

    if ($actionFilter !== '' && !in_array($actionFilter, $actions, true)) {
        throw new InvalidArgumentException('Selecciona una acción válida.');
    }
    if ($tableFilter !== '' && !in_array($tableFilter, $tables, true)) {
        throw new InvalidArgumentException('Selecciona una sección válida.');
    }
    if ($userFilter !== '' && filter_var($userFilter, FILTER_VALIDATE_INT) === false) {
        throw new InvalidArgumentException('Selecciona un usuario válido.');
    }

    $conditions = [];
    $parameters = [];
    if ($from) {
        $conditions[] = 'a.fecha_hora >= :desde';
        $parameters['desde'] = $from->format('Y-m-d 00:00:00');
    }
    if ($to) {
        $conditions[] = 'a.fecha_hora <= :hasta';
        $parameters['hasta'] = $to->format('Y-m-d 23:59:59');
    }
    if ($actionFilter !== '') {
        $conditions[] = 'a.accion = :accion';
        $parameters['accion'] = $actionFilter;
    }
    if ($tableFilter !== '') {
        $conditions[] = 'a.tabla_afectada = :tabla';
        $parameters['tabla'] = $tableFilter;
    }
    if ($userFilter !== '') {
        $conditions[] = 'a.id_usuario_accion = :usuario';
        $parameters['usuario'] = (int) $userFilter;
    }

    $whereClause = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';
    $countStatement = $pdo->prepare('SELECT COUNT(*) FROM auditoria a ' . $whereClause);
    $countStatement->execute($parameters);
    $totalEntries = (int) $countStatement->fetchColumn();
    $totalPages = max(1, (int) ceil($totalEntries / $pageSize));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $pageSize;

    $entriesStatement = $pdo->prepare(
        "SELECT a.id, a.tabla_afectada, a.id_registro, a.accion, a.detalle, a.fecha_hora,
                u.nombre AS usuario_nombre, u.apellido AS usuario_apellido
         FROM auditoria a
         LEFT JOIN usuarios u ON u.id = a.id_usuario_accion
         $whereClause
         ORDER BY a.fecha_hora DESC, a.id DESC
         LIMIT $pageSize OFFSET $offset"
    );
    $entriesStatement->execute($parameters);
    $entries = $entriesStatement->fetchAll();
} catch (InvalidArgumentException $exception) {
    $errorMessage = $exception->getMessage();
} catch (PDOException $exception) {
    error_log('GestionPrestamos auditoria: ' . $exception->getMessage());
    http_response_code(500);
    $errorMessage = 'No se pudo cargar la auditoría. Inténtalo nuevamente más tarde.';
}

$queryString = static function (int $targetPage) use (
    $fromDate,
    $toDate,
    $actionFilter,
    $tableFilter,
    $userFilter
): string {
    $filters = array_filter([
        'desde' => $fromDate,
        'hasta' => $toDate,
        'accion' => $actionFilter,
        'tabla' => $tableFilter,
        'usuario' => $userFilter,
        'pagina' => $targetPage,
    ], static fn (string|int $value): bool => (string) $value !== '');

    return http_build_query($filters);
};

?><!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Auditoría | La Obra</title>
    <link rel="stylesheet" href="assets/css/app.css?v=<?= filemtime(__DIR__ . '/assets/css/app.css') ?>">
</head>
<body>
    <main class="page-card page-wide">
        <header class="page-header">
            <div>
                <p class="eyebrow">La Obra · Alquiler de herramientas</p>
                <h1>Auditoría del sistema</h1>
                <p class="muted">Consulta las acciones registradas, quién las realizó y cuándo.</p>
            </div>
            <nav class="page-actions">
                <a class="button-link button-secondary" href="dashboard.php">Volver al panel</a>
            </nav>
        </header>

        <?php if ($errorMessage !== ''): ?>
            <p class="message error" role="alert"><?= $escape($errorMessage) ?></p>
        <?php endif; ?>

        <section class="form-section">
            <h2>Filtrar registros</h2>
            <form method="get" action="auditoria.php" class="form-grid form-grid-two">
                <label for="desde">Desde</label>
                <input id="desde" name="desde" type="date" value="<?= $escape($fromDate) ?>">
                <label for="hasta">Hasta</label>
                <input id="hasta" name="hasta" type="date" value="<?= $escape($toDate) ?>">

                <label for="accion">Acción</label>
                <select id="accion" name="accion">
                    <option value="">Todas las acciones</option>
                    <?php foreach ($actions as $action): ?>
                        <option value="<?= $escape($action) ?>" <?= $actionFilter === $action ? 'selected' : '' ?>>
                            <?= $escape(ucfirst(str_replace('_', ' ', $action))) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <label for="tabla">Sección</label>
                <select id="tabla" name="tabla">
                    <option value="">Todas las secciones</option>
                    <?php foreach ($tables as $table): ?>
                        <option value="<?= $escape($table) ?>" <?= $tableFilter === $table ? 'selected' : '' ?>>
                            <?= $escape(ucfirst($table)) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <label for="usuario">Usuario que realizó la acción</label>
                <select id="usuario" name="usuario">
                    <option value="">Todos los usuarios</option>
                    <?php foreach ($users as $account): ?>
                        <option value="<?= (int) $account['id'] ?>" <?= $userFilter === (string) $account['id'] ? 'selected' : '' ?>>
                            <?= $escape($account['apellido'] . ', ' . $account['nombre']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <div class="form-buttons full-width">
                    <button type="submit">Aplicar filtros</button>
                    <a class="button-link button-secondary" href="auditoria.php">Limpiar</a>
                </div>
            </form>
        </section>

        <section class="table-section">
            <h2>Registros (<?= $totalEntries ?>)</h2>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Fecha y hora</th>
                            <th>Usuario</th>
                            <th>Acción</th>
                            <th>Sección / registro</th>
                            <th>Detalle</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($entries as $entry): ?>
                            <tr>
                                <td><?= $escape(date('d/m/Y H:i:s', strtotime($entry['fecha_hora']))) ?></td>
                                <td>
                                    <?= $entry['usuario_nombre'] !== null
                                        ? $escape($entry['usuario_apellido'] . ', ' . $entry['usuario_nombre'])
                                        : 'Sistema o cuenta eliminada' ?>
                                </td>
                                <td><?= $escape(ucfirst(str_replace('_', ' ', $entry['accion']))) ?></td>
                                <td><?= $escape(ucfirst($entry['tabla_afectada'])) ?> · #<?= (int) $entry['id_registro'] ?></td>
                                <td><?= $escape($entry['detalle'] ?? '—') ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$entries): ?>
                            <tr><td colspan="5">No hay registros que coincidan con los filtros seleccionados.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($totalPages > 1): ?>
                <nav class="page-actions" aria-label="Paginación de auditoría">
                    <?php if ($page > 1): ?>
                        <a class="button-link button-secondary" href="auditoria.php?<?= $escape($queryString($page - 1)) ?>">Anterior</a>
                    <?php endif; ?>
                    <span class="muted">Página <?= $page ?> de <?= $totalPages ?></span>
                    <?php if ($page < $totalPages): ?>
                        <a class="button-link button-secondary" href="auditoria.php?<?= $escape($queryString($page + 1)) ?>">Siguiente</a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        </section>
    </main>
</body>
</html>
