# Inventario Operativo

Aplicación web para registrar entradas, salidas y transferencias entre almacenes. Incluye catálogos, usuarios y roles, contraseña por correo, evidencias remotas y reportes en Excel, PDF y CSV.

## Arranque con Docker

Instala e inicia Docker Desktop con soporte para contenedores Linux. Desde la carpeta del proyecto ejecuta:

```powershell
docker compose up -d --build
docker compose exec app php bin/create-admin.php
```

El primer comando construye la aplicación, inicia PostgreSQL y aplica las migraciones; el segundo solicita los datos del administrador. Abre [http://localhost:8081](http://localhost:8081). La base de datos se conserva en el volumen `postgres_data` al ejecutar `docker compose down`; `docker compose down -v` también elimina los datos.

La base de Docker es independiente de la instalación local. Para cambiar la contraseña de desarrollo de PostgreSQL, define `DOCKER_DB_PASSWORD` en `.env` **antes del primer arranque**. Si cambias el puerto con `APP_PORT`, ajusta también `DOCKER_APP_URL` (por ejemplo, `http://localhost:8082`). La contraseña de una base ya inicializada debe cambiarse dentro de PostgreSQL; modificar la variable por sí solo no la actualiza. SMTP y FTP usan las variables documentadas más abajo. Si usas `FTP_CA_FILE`, monta el archivo dentro del contenedor y configura su ruta interna.

Para revisar el estado y los registros usa `docker compose ps` y `docker compose logs -f app`. Para volver a levantar los servicios ejecuta `docker compose up -d`.

## Arranque en Windows

Ejecuta los comandos desde la carpeta que contiene este README.

### 1. Preparar PHP, Composer y PostgreSQL

- Instala PHP 8.4 y verifica la versión con `php --version`.
- Usa `php --ini` para ubicar el `php.ini` de la terminal. En Windows, usa `extension_dir = "ext"` y habilita las extensiones quitando el punto y coma inicial de estas líneas si aparecen comentadas.

  ```ini
  extension=curl
  extension=fileinfo
  extension=gd
  extension=mbstring
  extension=pdo_pgsql
  extension=zip
  upload_max_filesize=20M
  post_max_size=24M
  ```

  Comprueba los módulos con `php -m`. PHP también debe incluir `dom`, `openssl`, `simplexml`, `xml`, `xmlreader`, `xmlwriter` y `zlib`. Las compilaciones de Windows suelen incluirlos.

- Instala Composer y abre una terminal nueva para verificar `composer --version`. [Instalador oficial de Composer](https://getcomposer.org/download/)
- Instala PostgreSQL o confirma que tu servidor existente acepte conexiones. Ten a mano la cuenta administradora de PostgreSQL para crear la base de datos. Si `psql` no está en el `PATH`, usa el programa **SQL Shell (psql)** del menú de inicio o abre el ejecutable de la instalación.

  ```powershell
  & 'C:\Program Files\PostgreSQL\17\bin\psql.exe' -h 127.0.0.1 -p 5432 -U postgres -d postgres
  ```

  Ejecuta estas instrucciones dentro de `psql`. `\password` pide una nueva contraseña para la cuenta de la aplicación sin escribirla en el comando SQL.

  ```sql
  CREATE ROLE inventario_app LOGIN;
  \password inventario_app
  CREATE DATABASE inventario OWNER inventario_app;
  \q
  ```

### 2. Configurar la aplicación y crear el administrador

```powershell
composer install
if (-not (Test-Path .env)) { Copy-Item .env.example .env }
notepad .env
```

Deja `APP_URL=http://localhost:8080` y ajusta `DB_HOST`, `DB_PORT`, `DB_NAME` y `DB_USER` si usas otros valores. Escribe en `DB_PASSWORD` la contraseña que configuraste con `\password`. Usa comillas simples para valores con espacios o caracteres como `#` y `$`. El repositorio comparte `.env.example` y Git ignora `.env`.

```powershell
php bin/migrate.php
php bin/create-admin.php
```

El segundo comando pide nombre, correo y contraseña de al menos 12 caracteres. Esta cuenta es la administradora de la aplicación y es independiente de la cuenta de PostgreSQL. Si ya hay un administrador activo, administra las cuentas desde el menú Usuarios.

### 3. Levantar el servidor

```powershell
php -S localhost:8080 -t public public/index.php
```

Abre la aplicación e inicia sesión con el correo y la contraseña del administrador. Deja abierta la terminal. Pulsa **Ctrl+C** para detener el servidor. [Abrir Inventario Operativo](http://localhost:8080)

En la primera prueba, crea una categoría, un producto asociado y dos almacenes. Registra 10 unidades de entrada al primero, 3 de salida y una transferencia de 2 al segundo. El saldo debe quedar en 5 y 2 unidades. En **Reportes**, aplica un filtro de almacén y descarga el resultado.

## Correo y evidencias

Puedes iniciar la aplicación y usar el inventario al completar la configuración de PostgreSQL. Completa las siguientes variables y vuelve a probar los módulos correspondientes cuando tengas los servicios.

| Variables | Uso |
| --- | --- |
| `SMTP_HOST`, `SMTP_PORT`, `SMTP_FROM` | Servidor y remitente autorizado. |
| `SMTP_SECURITY` | `tls` para STARTTLS, `ssl` para TLS implícito y `none` para un servidor local de prueba. |
| `SMTP_USER`, `SMTP_PASSWORD` | Autenticación SMTP. Para un buzón de captura local pueden quedar vacías. |
| `FTP_HOST`, `FTP_PORT`, `FTP_USER`, `FTP_PASSWORD` | Servidor y cuenta remota con permisos de lectura y escritura. El servidor debe admitir modo pasivo y `MLSD`. |
| `FTP_MODE`, `FTP_ROOT` | Usa `ftps` para FTP explícito con TLS. `ftp` está habilitado en desarrollo. Configura una cuenta confinada al directorio de evidencias, sin enlaces simbólicos, y usa `/` si esa carpeta ya es su raíz. |
| `FTP_CA_FILE` | Ruta absoluta a la CA de confianza si es necesario configurarla para cURL. |

Los enlaces de contraseña duran 30 minutos y cada cambio invalida los enlaces pendientes y las sesiones anteriores. Para probar el ciclo de cookies, selecciona **Compacta** en **Mi cuenta**, recarga y usa **Eliminar preferencia**.

En Evidencias, crea una carpeta, súbele un archivo de hasta 20 MB, descárgalo y comprueba que conserva su contenido. Elimina el archivo y después la carpeta vacía.

## Solución de problemas

| Síntoma | Qué revisar |
| --- | --- |
| PostgreSQL rechaza la conexión | Comprueba que el servicio esté levantado, el puerto sea correcto y el usuario pueda entrar a la base con `psql -h 127.0.0.1 -p 5432 -U inventario_app -d inventario`. |
| Composer indica que falta una extensión | Ejecuta `php --ini` y revisa el archivo que usa esa terminal. Ejecuta `php -m` después de habilitar la extensión. |
| El puerto 8080 está ocupado | Cambia `APP_URL` en `.env` a `http://localhost:8081` y ejecuta `php -S localhost:8081 -t public public/index.php`. Abre el puerto 8081. |
| No llegan enlaces por correo | Revisa las variables SMTP, el remitente permitido, el buzón de spam y el registro de PHP. |
| La carga de evidencias falla | Revisa la configuración FTP, el acceso pasivo en el servidor y los límites `upload_max_filesize` y `post_max_size`. |

## Publicación

1. Usa un servidor con PHP 8.4, PostgreSQL, SMTP y FTPS. Prepara el acceso HTTPS y establece el directorio público del sitio en `public/`.
2. Instala las dependencias con `composer install --no-dev --optimize-autoloader`. Inyecta las credenciales de producción con variables del servidor o con un `.env` fuera del directorio público. Establece `APP_ENV=production`, `APP_URL=https://tu-dominio`, la configuración PostgreSQL y los datos de SMTP y FTPS.
3. Ejecuta `php bin/migrate.php` y `php bin/create-admin.php`. Desactiva `display_errors` y activa los registros. Usa PHP-FPM o Apache para servir la aplicación. Apache puede usar `public/.htaccess` con `mod_rewrite`. En Nginx, configura `try_files $uri $uri/ /index.php?$query_string;` y envía `index.php` a PHP-FPM.
4. Abre la URL pública y repite los flujos de inventario, permisos, correo, evidencias y exportación. Guarda la URL y el resultado de CI para la entrega.

## Diseño, pruebas y GitHub

El modelo de datos, la matriz de permisos y el flujo de trabajo individual están en [docs/diseno.md](docs/diseno.md). GitHub Actions comprueba la sintaxis y ejecuta las pruebas de integración contra una base de datos de prueba. Para reproducirlas localmente, usa una base vacía exclusiva de pruebas y sigue [tests/README.md](tests/README.md).
