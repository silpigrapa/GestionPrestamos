<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/config/auth.php';

requireAuthentication();
$user = currentUser();
$pdo = require __DIR__ . '/../app/config/database.php';
$isStaff = in_array($user['role'], ['administrador', 'encargado'], true);
$errorMessage = '';
$metrics = [];
$recentLoans = [];
$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');

try {
    if ($isStaff) {
        $metrics = $pdo->query(
            "SELECT
                (SELECT COUNT(*)
                 FROM objetos
                 WHERE deleted_at IS NULL AND estado <> 'dado_de_baja') AS tipos_herramienta,
                (SELECT COALESCE(SUM(cantidad_total), 0)
                 FROM objetos
                 WHERE deleted_at IS NULL AND estado <> 'dado_de_baja') AS unidades_totales,
                (SELECT COALESCE(SUM(cantidad_disponible), 0)
                 FROM objetos
                 WHERE deleted_at IS NULL AND estado = 'disponible') AS unidades_disponibles,
                (SELECT COUNT(*)
                 FROM prestamos
                 WHERE deleted_at IS NULL AND estado = 'pendiente') AS solicitudes_pendientes,
                (SELECT COUNT(*)
                 FROM prestamos
                 WHERE deleted_at IS NULL AND estado = 'reservado') AS reservas_confirmadas,
                (SELECT COUNT(*)
                 FROM prestamos
                 WHERE deleted_at IS NULL
                   AND estado = 'activo'
                   AND fecha_prevista_devolucion >= NOW()) AS alquileres_activos,
                (SELECT COUNT(*)
                 FROM prestamos
                 WHERE deleted_at IS NULL
                   AND (
                       estado = 'vencido'
                       OR (estado = 'activo' AND fecha_prevista_devolucion < NOW())
                   )) AS alquileres_vencidos"
        )->fetch();

        $recentStatement = $pdo->query(
            "SELECT p.id,
                    CASE WHEN p.estado IN ('pendiente', 'reservado')
                         THEN p.fecha_inicio_prevista ELSE p.fecha_prestamo END AS fecha_prestamo,
                    p.fecha_inicio_prevista, p.fecha_prevista_devolucion, p.estado,
                    u.nombre, u.apellido,
                    COALESCE(SUM(d.cantidad), 0) AS unidades,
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
             WHERE p.deleted_at IS NULL
             GROUP BY p.id, p.fecha_prestamo, p.fecha_inicio_prevista,
                      p.fecha_prevista_devolucion,
                      p.estado, u.nombre, u.apellido
             ORDER BY p.fecha_prestamo DESC, p.id DESC
             LIMIT 6"
        );
    } else {
        $metricsStatement = $pdo->prepare(
            "SELECT
                COUNT(*) AS alquileres_totales,
                COALESCE(SUM(CASE WHEN estado = 'pendiente' THEN 1 ELSE 0 END), 0) AS solicitudes_pendientes,
                COALESCE(SUM(CASE WHEN estado = 'reservado' THEN 1 ELSE 0 END), 0) AS reservas_confirmadas,
                COALESCE(SUM(
                    CASE WHEN estado = 'activo'
                           AND fecha_prevista_devolucion >= NOW()
                         THEN 1 ELSE 0 END
                ), 0) AS alquileres_activos,
                COALESCE(SUM(
                    CASE WHEN estado = 'vencido'
                           OR (estado = 'activo' AND fecha_prevista_devolucion < NOW())
                         THEN 1 ELSE 0 END
                ), 0) AS alquileres_vencidos
             FROM prestamos
             WHERE id_usuario = :id_usuario AND deleted_at IS NULL"
        );
        $metricsStatement->execute(['id_usuario' => $user['id']]);
        $metrics = $metricsStatement->fetch();

        $recentStatement = $pdo->prepare(
            "SELECT p.id,
                    CASE WHEN p.estado IN ('pendiente', 'reservado')
                         THEN p.fecha_inicio_prevista ELSE p.fecha_prestamo END AS fecha_prestamo,
                    p.fecha_inicio_prevista, p.fecha_prevista_devolucion, p.estado,
                    COALESCE(SUM(d.cantidad), 0) AS unidades,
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
             GROUP BY p.id, p.fecha_prestamo, p.fecha_inicio_prevista,
                      p.fecha_prevista_devolucion, p.estado
             ORDER BY p.fecha_prestamo DESC, p.id DESC
             LIMIT 6"
        );
        $recentStatement->execute(['id_usuario' => $user['id']]);
    }

    $recentLoans = $recentStatement->fetchAll();
} catch (PDOException $exception) {
    error_log('GestionPrestamos dashboard: ' . $exception->getMessage());
    http_response_code(500);
    $errorMessage = 'No se pudieron cargar los datos del panel. Inténtalo nuevamente más tarde.';
}

$formatDate = static function (string $date): string {
    return date('d/m/Y H:i', strtotime($date));
};

?><!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Inicio | La Obra</title>
    <link rel="stylesheet" href="assets/css/app.css?v=<?= filemtime(__DIR__ . '/assets/css/app.css') ?>">
</head>
<body>
    <main class="page-card page-wide">
        <header class="page-header">
            <div>
                <p class="eyebrow">La Obra · Alquiler de herramientas</p>
                <h1>Panel principal</h1>
                <p class="muted">
                    Hola, <?= $escape($user['name']) ?>.
                    Rol: <?= $escape($user['role']) ?>.
                </p>
            </div>
            <form method="post" action="logout.php">
                <input type="hidden" name="csrf_token" value="<?= $escape(csrfToken()) ?>">
                <button class="button-secondary" type="submit">Cerrar sesión</button>
            </form>
        </header>

        <?php if ($errorMessage !== ''): ?>
            <p class="message error" role="alert"><?= $escape($errorMessage) ?></p>
        <?php else: ?>
            <section class="dashboard-metrics" aria-label="Resumen">
                <?php if ($isStaff): ?>
                    <article class="metric-card">
                        <span class="metric-label">Tipos de herramienta</span>
                        <strong class="metric-value"><?= (int) $metrics['tipos_herramienta'] ?></strong>
                    </article>
                    <article class="metric-card">
                        <span class="metric-label">Unidades en inventario</span>
                        <strong class="metric-value"><?= (int) $metrics['unidades_totales'] ?></strong>
                    </article>
                    <article class="metric-card">
                        <span class="metric-label">Unidades disponibles</span>
                        <strong class="metric-value"><?= (int) $metrics['unidades_disponibles'] ?></strong>
                    </article>
                    <article class="metric-card">
                        <span class="metric-label">Alquileres activos</span>
                        <strong class="metric-value"><?= (int) $metrics['alquileres_activos'] ?></strong>
                    </article>
                    <article class="metric-card metric-warning">
                        <span class="metric-label">Solicitudes pendientes</span>
                        <strong class="metric-value"><?= (int) $metrics['solicitudes_pendientes'] ?></strong>
                    </article>
                    <article class="metric-card">
                        <span class="metric-label">Reservas confirmadas</span>
                        <strong class="metric-value"><?= (int) $metrics['reservas_confirmadas'] ?></strong>
                    </article>
                    <article class="metric-card metric-warning">
                        <span class="metric-label">Alquileres vencidos</span>
                        <strong class="metric-value"><?= (int) $metrics['alquileres_vencidos'] ?></strong>
                    </article>
                <?php else: ?>
                    <article class="metric-card">
                        <span class="metric-label">Mis solicitudes y alquileres</span>
                        <strong class="metric-value"><?= (int) $metrics['alquileres_totales'] ?></strong>
                    </article>
                    <article class="metric-card metric-warning">
                        <span class="metric-label">Solicitudes pendientes</span>
                        <strong class="metric-value"><?= (int) $metrics['solicitudes_pendientes'] ?></strong>
                    </article>
                    <article class="metric-card">
                        <span class="metric-label">Reservas confirmadas</span>
                        <strong class="metric-value"><?= (int) $metrics['reservas_confirmadas'] ?></strong>
                    </article>
                    <article class="metric-card">
                        <span class="metric-label">Activos</span>
                        <strong class="metric-value"><?= (int) $metrics['alquileres_activos'] ?></strong>
                    </article>
                    <article class="metric-card metric-warning">
                        <span class="metric-label">Vencidos</span>
                        <strong class="metric-value"><?= (int) $metrics['alquileres_vencidos'] ?></strong>
                    </article>
                <?php endif; ?>
            </section>

            <section class="welcome">
                <h2>Bienvenido a La Obra</h2>
                <p>Alquilamos todas las herramientas que necesitás para tu construcción.</p>
                <nav class="dashboard-links" aria-label="Secciones del sistema">
                    <?php if ($user['role'] === 'administrador'): ?>
                        <a class="button-link" href="usuarios.php">Gestionar usuarios</a>
                        <a class="button-link" href="categorias.php">Gestionar categorías</a>
                        <a class="button-link" href="auditoria.php">Consultar auditoría</a>
                    <?php endif; ?>
                    <?php if ($isStaff): ?>
                        <a class="button-link" href="objetos.php">Gestionar herramientas</a>
                        <a class="button-link" href="prestamos.php">Alquileres y devoluciones</a>
                        <a class="button-link" href="reportes.php">Reportes</a>
                    <?php else: ?>
                        <a class="button-link" href="catalogo.php">Ver catálogo y solicitar</a>
                    <?php endif; ?>
                    <?php if ($isStaff): ?>
                        <a class="button-link button-secondary" href="facturacion.php">Facturación</a>
                    <?php endif; ?>
                </nav>
            </section>

            <section class="table-section">
                <h2><?= $isStaff ? 'Alquileres recientes' : 'Mis solicitudes y alquileres recientes' ?></h2>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>N.º</th>
                                <?php if ($isStaff): ?><th>Cliente</th><?php endif; ?>
                                <th>Herramientas</th>
                                <th>Inicio previsto / real</th>
                                <th>Devolución prevista</th>
                                <th>Estado</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($recentLoans as $loan): ?>
                                <tr>
                                    <td><?= (int) $loan['id'] ?></td>
                                    <?php if ($isStaff): ?>
                                        <td><?= $escape($loan['apellido'] . ', ' . $loan['nombre']) ?></td>
                                    <?php endif; ?>
                                    <td><?= $escape($loan['herramientas'] ?? 'Sin detalle') ?></td>
                                    <td><?= $escape($formatDate($loan['fecha_prestamo'])) ?></td>
                                    <td><?= $escape($formatDate($loan['fecha_prevista_devolucion'])) ?></td>
                                    <td><?= $escape(ucfirst($loan['estado'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (!$recentLoans): ?>
                                <tr>
                                    <td colspan="<?= $isStaff ? 6 : 5 ?>">
                                        <?= $isStaff ? 'Todavía no hay alquileres registrados.' : 'Todavía no tienes alquileres registrados.' ?>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endif; ?>
    </main>
    <script src="assets/js/ajax-forms.js"></script>
</body>
</html>
