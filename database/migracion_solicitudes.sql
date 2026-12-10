USE gestion_prestamos;

ALTER TABLE prestamos
    MODIFY estado ENUM(
        'pendiente',
        'activo',
        'devuelto',
        'vencido',
        'cancelado',
        'rechazado'
    ) NOT NULL DEFAULT 'activo';

ALTER TABLE detalle_prestamos
    MODIFY estado_item ENUM(
        'solicitado',
        'rechazado',
        'prestado',
        'devuelto',
        'vencido',
        'perdido',
        'daniado'
    ) NOT NULL DEFAULT 'prestado';
