# La Obra · Gestión de alquiler de herramientas

Aplicación web en PHP y MariaDB para administrar herramientas, clientes, solicitudes de alquiler, entregas, devoluciones y reportes.

## Datos académicos

- **Autora:** Silvia Graciela Acosta.
- **Carrera:** Tecnicatura Superior en Análisis y Desarrollo de Software.
- **Institución:** Instituto Superior Gaspar L. Benavento.
- **Asignatura:** Programación 3.

## Requisitos

- PHP 8.1 o superior.
- Extensiones PHP `pdo_mysql` y `mbstring`.
- MariaDB 10.6 o compatible.
- Apache con PHP habilitado, o un servidor web equivalente.

## Instalación local

1. Coloca la carpeta `GestionPrestamos` dentro del directorio publicado por tu servidor web. Con la configuración local usada durante el desarrollo, la aplicación se abre en `http://localhost/GestionPrestamos/`.
2. Crea la base de datos importando `database/esquema_db.sql` con una herramienta como phpMyAdmin o desde la consola de MariaDB. El esquema crea la base `gestion_prestamos` y sus tablas.
3. Configura la conexión local en `app/config/database.local.php`. El archivo debe devolver un arreglo con esta estructura:

   ```php
   <?php

   return [
       'host' => '127.0.0.1',
       'database' => 'gestion_prestamos',
       'username' => 'TU_USUARIO_LOCAL',
       'password' => 'TU_CONTRASENA_LOCAL',
   ];
   ```

   Reemplaza los valores de usuario y contraseña por los de tu instalación. **No compartas ni subas este archivo**: está excluido de Git mediante `.gitignore`.

4. Crea la cuenta administradora desde una terminal interactiva, situado en la carpeta del proyecto:

   ```bash
   php database/crear_administrador.php
   ```

   El programa solicita nombre, apellido, email y contraseña. La contraseña debe tener al menos 12 caracteres y se solicita sin mostrarla en pantalla.
5. Abre `http://localhost/GestionPrestamos/` e inicia sesión con esa cuenta.

## Actualizar una base existente

Si la base todavía no tiene solicitudes y reservas por fecha, realiza primero una copia de seguridad y aplica, en este orden y una sola vez, `database/migracion_solicitudes.sql`, `database/migracion_reservas_por_fecha.sql` y `database/migracion_precios_diarios.sql` sobre `gestion_prestamos`:

```bash
mysql -u TU_USUARIO_LOCAL -p < database/migracion_solicitudes.sql
mysql -u TU_USUARIO_LOCAL -p < database/migracion_reservas_por_fecha.sql
mysql -u TU_USUARIO_LOCAL -p < database/migracion_precios_diarios.sql
```

Si la base ya tiene solicitudes y reservas por fecha, aplica únicamente `database/migracion_precios_diarios.sql`, una sola vez. En esta instalación local, esa última migración ya fue aplicada. MariaDB pedirá la contraseña en la terminal. Las migraciones amplían los estados permitidos, agregan las fechas previstas y agregan el precio diario opcional; no recrean tablas ni descuentan existencias. No vuelvas a importar migraciones ya aplicadas ni el esquema inicial sobre una base con datos existentes: `CREATE TABLE IF NOT EXISTS` no reemplaza sus definiciones.

## Uso por rol

- **Administrador:** gestiona usuarios y categorías, consulta la auditoría, administra herramientas y alquileres, y accede a reportes.
- **Encargado:** gestiona herramientas, procesa solicitudes, registra alquileres y devoluciones, y consulta reportes.
- **Cliente (rol `usuario`):** consulta el catálogo, envía solicitudes y ve únicamente sus propias solicitudes y alquileres.

### Solicitudes y devoluciones

1. El cliente elige herramientas, cantidades y las fechas previstas de inicio y devolución en **Ver catálogo y solicitar**.
2. La solicitud queda pendiente y no modifica el stock.
3. Al aprobarla, el encargado confirma el período: el sistema vuelve a comprobar la disponibilidad frente a los alquileres y reservas que se superponen. Si el inicio es futuro, confirma una reserva sin descontar el stock físico; si corresponde iniciar de inmediato, descuenta el stock y activa el alquiler. Si la rechaza, el stock no cambia.
4. El encargado puede cancelar una reserva aprobada antes de entregar las herramientas para liberar su disponibilidad. Las herramientas con reservas futuras no se pueden archivar ni reducir de inventario hasta cancelar esas reservas.
5. Al recibir una herramienta, el encargado registra si está en buen estado o dañada. Las unidades dañadas se envían a reparación y no regresan al stock disponible.

### Precios diarios

Las operaciones principales de escritura —inicio/cierre de sesión, solicitudes, préstamos, devoluciones, herramientas, usuarios y categorías— se envían mediante peticiones AJAX con respuestas JSON. La interfaz informa errores de validación o conexión y actualiza la vista tras una operación exitosa. El servidor conserva las validaciones, permisos, protección CSRF, transacciones y auditoría.

En **Gestionar herramientas**, el administrador puede cargar o actualizar el precio diario desde el formulario de cada herramienta mediante AJAX. El precio admite hasta dos decimales y se almacena en la base de datos. El encargado puede editar otros datos de la herramienta, pero no cambiar su precio.

El precio diario se almacena por herramienta y se muestra en el inventario. En el catálogo, el cliente puede ver una estimación del importe a partir de las cantidades y fechas que selecciona. Cada período iniciado de 24 horas cuenta como un día (mínimo un día). El estimado se presenta en pesos argentinos (ARS), no modifica ni confirma la solicitud y no constituye una factura; la facturación formal continúa pendiente.

## Reportes

Desde **Reportes**, el personal puede filtrar el historial por fechas y estado, y descargar los resultados filtrados como CSV para abrirlos en una planilla de cálculo.

## Consideraciones

- Las contraseñas se guardan como hashes; no pueden recuperarse en texto legible. Actualmente, un administrador puede asignar una nueva contraseña a un cliente o encargado desde **Gestionar usuarios**.
- Archivar herramientas o categorías es un borrado lógico: se conserva el registro y puede restaurarse desde la aplicación.
- Mantén `app/config/database.local.php` fuera de copias públicas y repositorios compartidos.
