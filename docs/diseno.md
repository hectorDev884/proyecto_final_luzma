# Diseño de Inventario Operativo

## Arquitectura

El navegador usa Bootstrap y Fetch sobre HTTP. El enrutador de `public/index.php` entrega las vistas de autenticación y el espacio de trabajo. La aplicación valida sesión, CSRF y permisos. Los DAO consultan PostgreSQL a través de PDO. El servicio de movimientos coordina transacciones. El adaptador de evidencias se comunica con FTP o FTPS y el servicio de correo usa SMTP.

## Modelo de datos

```mermaid
erDiagram
    ROLES ||--o{ USERS : asigna
    USERS ||--o{ PASSWORD_TOKENS : solicita
    CATEGORIES ||--o{ PRODUCTS : agrupa
    PRODUCTS ||--o{ STOCK : contabiliza
    WAREHOUSES ||--o{ STOCK : contiene
    USERS o|--o{ MOVEMENTS : registra
    WAREHOUSES o|--o{ MOVEMENTS : origen
    WAREHOUSES o|--o{ MOVEMENTS : destino
    MOVEMENTS ||--|{ MOVEMENT_ITEMS : incluye
    PRODUCTS ||--o{ MOVEMENT_ITEMS : registra
```

`stock` identifica cada combinación de producto y almacén con una clave compuesta. El movimiento y todos sus renglones se guardan junto con las existencias. La salida exige unidades suficientes en origen. La transferencia descuenta y recibe en almacenes distintos dentro de la misma transacción. Las operaciones bloquean las combinaciones en orden fijo y los reintentos con la misma clave y contenido devuelven el folio ya generado.

El historial conserva el nombre del operador si se elimina su cuenta. Los nombres de productos y almacenes se consultan del catálogo vigente. PostgreSQL protege los catálogos referenciados contra la eliminación. Se pueden desactivar para retirarlos de nuevos movimientos.

## Permisos iniciales

| Operación | Administrador | Operaciones | Consulta |
| --- | --- | --- | --- |
| Alta, edición y baja de catálogos | Sí | Sí | |
| Consulta de catálogos y existencias en reportes | Sí | Sí | Sí |
| Registro y consulta de movimientos operativos | Sí | Sí | |
| Administración de evidencias | Sí | Sí | |
| Consulta y exportación de informes | Sí | Sí | Sí |
| Alta, edición y baja de usuarios y roles | Sí | | |
| Preferencia y cambio de contraseña propios | Sí | Sí | Sí |

El administrador puede crear roles con permisos de catálogos, movimientos, evidencias y reportes. La aplicación protege el rol de administrador del sistema y exige conservar al menos un administrador activo.

## Entrega individual en GitHub

Usar `main` como rama de entrega y `feat/inventario-operativo` para el pull request inicial. Con un repositorio vacío en GitHub, configura el remoto y sube ambas ramas desde PowerShell.

```powershell
git remote add origin 'https://github.com/TU_USUARIO/inventario-operativo.git'
git push -u origin main
git push -u origin feat/inventario-operativo
```

Abre los issues correspondientes, vincula los que resuelve el pull request mediante `Closes #N`, revisa el diff y confirma que CI pasó antes de integrar. Mantén abierto el issue de publicación hasta verificar la URL.

| Issue | Criterio de cierre |
| --- | --- |
| Inventario y catálogos | CRUD y movimientos transaccionales probados. |
| Acceso, correo y cookies | Permisos, sesiones y enlaces de contraseña verificados. |
| Evidencias e informes | Operaciones FTP y descargas verificadas. |
| Publicación | URL con HTTPS y flujos de producción comprobados. |
