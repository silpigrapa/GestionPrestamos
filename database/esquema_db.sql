CREATE DATABASE IF NOT EXISTS gestion_prestamos
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE gestion_prestamos;

CREATE TABLE IF NOT EXISTS roles (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    nombre VARCHAR(50) NOT NULL,
    descripcion TEXT NULL,
    deleted_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_roles_nombre (nombre)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS usuarios (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    nombre VARCHAR(100) NOT NULL,
    apellido VARCHAR(100) NOT NULL,
    documento VARCHAR(50) NULL,
    email VARCHAR(150) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    id_rol INT UNSIGNED NOT NULL,
    estado ENUM('activo', 'inactivo', 'suspendido') NOT NULL DEFAULT 'activo',
    fecha_creacion DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    fecha_actualizacion DATETIME NULL DEFAULT NULL
        ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_usuarios_documento (documento),
    UNIQUE KEY uq_usuarios_email (email),
    KEY idx_usuarios_rol (id_rol),
    KEY idx_usuarios_estado (estado),
    CONSTRAINT fk_usuarios_rol
        FOREIGN KEY (id_rol) REFERENCES roles (id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS categorias (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    nombre VARCHAR(100) NOT NULL,
    descripcion TEXT NULL,
    fecha_creacion DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_categorias_nombre (nombre)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS objetos (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    codigo VARCHAR(50) NOT NULL,
    nombre VARCHAR(150) NOT NULL,
    descripcion TEXT NULL,
    id_categoria INT UNSIGNED NOT NULL,
    ubicacion VARCHAR(150) NULL,
    precio_diario DECIMAL(12,2) NULL DEFAULT NULL,
    cantidad_total INT UNSIGNED NOT NULL DEFAULT 1,
    cantidad_disponible INT UNSIGNED NOT NULL DEFAULT 1,
    estado ENUM('disponible', 'prestado', 'en_reparacion', 'dado_de_baja')
        NOT NULL DEFAULT 'disponible',
    fecha_creacion DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    fecha_actualizacion DATETIME NULL DEFAULT NULL
        ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_objetos_codigo (codigo),
    KEY idx_objetos_categoria (id_categoria),
    KEY idx_objetos_estado (estado),
    CONSTRAINT fk_objetos_categoria
        FOREIGN KEY (id_categoria) REFERENCES categorias (id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,
    CONSTRAINT chk_objetos_cantidades
        CHECK (cantidad_disponible <= cantidad_total)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS prestamos (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    id_usuario INT UNSIGNED NOT NULL,
    fecha_prestamo DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    fecha_inicio_prevista DATETIME NOT NULL,
    fecha_prevista_devolucion DATETIME NOT NULL,
    fecha_real_devolucion DATETIME NULL,
    estado ENUM('pendiente', 'reservado', 'activo', 'devuelto', 'vencido', 'cancelado', 'rechazado')
        NOT NULL DEFAULT 'activo',
    observaciones TEXT NULL,
    fecha_creacion DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    fecha_actualizacion DATETIME NULL DEFAULT NULL
        ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_prestamos_usuario (id_usuario),
    KEY idx_prestamos_estado_vencimiento (estado, fecha_prevista_devolucion),
    KEY idx_prestamos_fecha (fecha_prestamo),
    CONSTRAINT fk_prestamos_usuario
        FOREIGN KEY (id_usuario) REFERENCES usuarios (id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS detalle_prestamos (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    id_prestamo INT UNSIGNED NOT NULL,
    id_objeto INT UNSIGNED NOT NULL,
    cantidad INT UNSIGNED NOT NULL DEFAULT 1,
    estado_item ENUM('solicitado', 'reservado', 'rechazado', 'cancelado', 'prestado', 'devuelto', 'vencido', 'perdido', 'daniado')
        NOT NULL DEFAULT 'prestado',
    observaciones TEXT NULL,
    fecha_devolucion_real DATETIME NULL,
    deleted_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_detalle_prestamo_objeto (id_prestamo, id_objeto),
    KEY idx_detalle_objeto (id_objeto),
    KEY idx_detalle_estado (estado_item),
    CONSTRAINT fk_detalle_prestamo
        FOREIGN KEY (id_prestamo) REFERENCES prestamos (id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,
    CONSTRAINT fk_detalle_objeto
        FOREIGN KEY (id_objeto) REFERENCES objetos (id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,
    CONSTRAINT chk_detalle_cantidad
        CHECK (cantidad > 0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS auditoria (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tabla_afectada VARCHAR(100) NOT NULL,
    id_registro INT UNSIGNED NOT NULL,
    id_usuario_accion INT UNSIGNED NULL,
    accion VARCHAR(50) NOT NULL,
    detalle TEXT NULL,
    fecha_hora DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_auditoria_registro (tabla_afectada, id_registro),
    KEY idx_auditoria_usuario_fecha (id_usuario_accion, fecha_hora),
    CONSTRAINT fk_auditoria_usuario
        FOREIGN KEY (id_usuario_accion) REFERENCES usuarios (id)
        ON UPDATE CASCADE
        ON DELETE SET NULL
) ENGINE=InnoDB;

INSERT INTO roles (nombre, descripcion)
VALUES
    ('administrador', 'Administra la configuración y los datos del sistema'),
    ('encargado', 'Registra préstamos, devoluciones y consulta reportes'),
    ('usuario', 'Consulta el catálogo y sus propios préstamos')
ON DUPLICATE KEY UPDATE descripcion = VALUES(descripcion);
