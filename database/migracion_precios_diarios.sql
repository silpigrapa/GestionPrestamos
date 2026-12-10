USE gestion_prestamos;

ALTER TABLE objetos
    ADD COLUMN precio_diario DECIMAL(12,2) NULL DEFAULT NULL AFTER ubicacion;
