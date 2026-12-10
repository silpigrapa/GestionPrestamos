USE gestion_prestamos;

ALTER TABLE prestamos
    ADD COLUMN fecha_inicio_prevista DATETIME NULL AFTER fecha_prestamo;

UPDATE prestamos
SET fecha_inicio_prevista = fecha_prestamo
WHERE fecha_inicio_prevista IS NULL;

ALTER TABLE prestamos
    MODIFY fecha_inicio_prevista DATETIME NOT NULL,
    MODIFY estado ENUM(
        'pendiente',
        'reservado',
        'activo',
        'devuelto',
        'vencido',
        'cancelado',
        'rechazado'
    ) NOT NULL DEFAULT 'activo';

ALTER TABLE detalle_prestamos
    MODIFY estado_item ENUM(
        'solicitado',
        'reservado',
        'rechazado',
        'cancelado',
        'prestado',
        'devuelto',
        'vencido',
        'perdido',
        'daniado'
    ) NOT NULL DEFAULT 'prestado';
