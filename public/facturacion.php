<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/config/auth.php';

requireRole(['administrador', 'encargado']);

?><!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Facturación | La Obra</title>
    <link rel="stylesheet" href="assets/css/app.css?v=<?= filemtime(__DIR__ . '/assets/css/app.css') ?>">
</head>
<body>
    <main class="page-card page-wide">
        <header class="page-header">
            <div>
                <p class="eyebrow">La Obra · Alquiler de herramientas</p>
                <h1>Facturación</h1>
                <p class="muted">Consulta la información de facturación del sistema.</p>
            </div>
            <nav class="page-actions">
                <a class="button-link button-secondary" href="dashboard.php">Volver al panel</a>
            </nav>
        </header>

        <section class="welcome" aria-labelledby="billing-status-title">
            <h2 id="billing-status-title">Próximamente</h2>
            <p>La sección de facturación está en construcción y estará disponible en una próxima actualización.</p>
        </section>
    </main>
</body>
</html>
