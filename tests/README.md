# Pruebas de integración

Usa una base PostgreSQL vacía dedicada a pruebas. La suite crea registros de inventario y cuentas para comprobar las operaciones. GitHub Actions monta los servicios y ejecuta la suite en cada pull request.

1. Instala las dependencias PHP y ejecuta `python -m pip install -r tests/requirements.txt`.
2. Configura `DB_*` para la base de prueba. Ejecuta `php bin/migrate.php` y `php bin/create-admin.php`.
3. Define `TEST_ADMIN_EMAIL` y `TEST_ADMIN_PASSWORD` con los datos de ese administrador. Arranca PHP como indica el README. Si cambias el puerto, define `TEST_BASE_URL` con la dirección que vas a probar.
4. Ejecuta `python tests/integration.py`. La suite prueba el arranque, los catálogos, los movimientos, permisos, cookies y reportes.

Para la prueba de concurrencia, arranca otra instancia PHP con la misma base en un puerto distinto y pon su dirección en `TEST_PEER_URL`. Para correo y evidencias, configura las variables SMTP y FTP para escuchar en `127.0.0.1`, usa `SMTP_SECURITY=none` y `FTP_MODE=ftp`, y configura `TEST_MAIL_DIR` y `TEST_FTP_DIR` como carpetas temporales. Arranca `python tests/services.py` antes de PHP y de la suite. Para comprobar la caducidad desde HTTP, activa `TEST_EXPIRE_TOKEN=1` y conserva las variables de la base de pruebas en la terminal que ejecuta Python.
