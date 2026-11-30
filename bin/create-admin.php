<?php
declare(strict_types=1);

use Inventory\Database;
use Inventory\HttpError;
use Inventory\Input;

try {
    $config = require dirname(__DIR__) . '/bootstrap.php';
    if (PHP_OS_FAMILY === 'Windows' && stream_isatty(STDIN)) {
        $escaped = <<<'POWERSHELL'
$ProgressPreference = 'SilentlyContinue'
$OutputEncoding = [System.Text.Encoding]::UTF8
[Console]::OutputEncoding = [System.Text.Encoding]::UTF8
$console = [System.Console]
$prompt = 'Contraseña (mínimo 12 caracteres): '
$console::Error.Write($prompt)
$value = [System.Text.StringBuilder]::new()
while ($true) {
    $key = $console::ReadKey($true)
    if ($key.Key -eq 'Enter') { break }
    if ($key.Key -eq 'Backspace' -and $value.Length -gt 0) { $value.Length--; continue }
    if ($key.KeyChar -ne [char]0 -and -not [char]::IsControl($key.KeyChar)) { [void]$value.Append($key.KeyChar) }
}
$console::Error.WriteLine()
[Console]::WriteLine($value.ToString())
POWERSHELL;
        $command = ['powershell.exe', '-NoProfile', '-Command', $escaped];
    }
    fwrite(STDOUT, 'Nombre del administrador: ');
    $name = Input::text(fgets(STDIN), 'nombre', 100);
    fwrite(STDOUT, 'Correo: ');
    $email = Input::email(fgets(STDIN));
    if (isset($command)) {
        $process = proc_open($command, [STDIN, ['pipe', 'w'], STDERR], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('No se pudo abrir la entrada de contraseña.');
        }
        $password = fgets($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException('No se pudo leer la contraseña.');
        }
    } elseif (stream_isatty(STDIN) && PHP_OS_FAMILY !== 'Windows') {
        fwrite(STDOUT, 'Contraseña (mínimo 12 caracteres): ');
        exec('stty -echo');
        try {
            $password = fgets(STDIN);
        } finally {
            exec('stty echo');
            fwrite(STDOUT, "\n");
        }
    } else {
        fwrite(STDOUT, 'Contraseña (mínimo 12 caracteres): ');
        $password = fgets(STDIN);
    }
    $hash = password_hash(Input::password(rtrim((string) $password, "\r\n")), PASSWORD_DEFAULT);
    $db = new Database($config->database());
    $db->transaction(function () use ($db, $name, $email, $hash) {
        $db->run('SELECT pg_advisory_xact_lock(371821)');
        if ($db->run('SELECT 1 FROM users u JOIN roles r ON r.id = u.role_id WHERE u.active AND r.is_admin LIMIT 1')->fetchColumn()) {
            throw new HttpError(409, 'Ya existe un administrador activo. Gestiona las cuentas desde la aplicación.');
        }
        $db->run(
            'INSERT INTO users (role_id, name, email, password_hash) SELECT id, ?, ?, ? FROM roles WHERE is_admin',
            [$name, $email, $hash],
        );
    });
    echo "Administrador creado.\n";
} catch (HttpError $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
} catch (Throwable $error) {
    fwrite(STDERR, "No se pudo crear el administrador. Verifica la migración y que el correo sea único.\n");
    exit(1);
}
