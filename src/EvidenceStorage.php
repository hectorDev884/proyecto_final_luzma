<?php
declare(strict_types=1);

namespace Inventory;

final class EvidenceStorage
{
    public const MAX_BYTES = 20 * 1024 * 1024;

    public function __construct(private readonly Config $config)
    {
    }

    public function listing(mixed $path): array
    {
        $path = $this->path($path);
        $listing = $this->request($path, true, [CURLOPT_CUSTOMREQUEST => 'MLSD']);
        $entries = [];
        foreach (preg_split('/\r?\n/', $listing) as $line) {
            if (!preg_match('/^([^ ]+) (.+)$/D', $line, $match)
                || !preg_match('/(?:^|;)type=(dir|file);/i', $match[1], $type)
                || !$this->validSegment($match[2])) {
                continue;
            }
            $name = $match[2];
            preg_match('/(?:^|;)size=(\d+);/i', $match[1], $size);
            $entries[] = [
                'name' => $name,
                'path' => $path === '' ? $name : "$path/$name",
                'directory' => strtolower($type[1]) === 'dir',
                'size' => isset($size[1]) ? (int) $size[1] : null,
            ];
        }
        usort($entries, fn (array $a, array $b) => ($b['directory'] <=> $a['directory']) ?: strnatcasecmp($a['name'], $b['name']));
        return $entries;
    }

    public function upload(mixed $path, array $file): void
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) {
            throw new HttpError(422, 'Selecciona un archivo y revisa el límite de carga en PHP.');
        }
        if ($file['size'] > self::MAX_BYTES) {
            throw new HttpError(413, 'El archivo supera 20 MB.');
        }
        $folder = $this->path($path);
        $name = $this->name($file['name']);
        $this->requireAvailable($folder, $name);
        $target = $this->child($folder, $name);
        $temporary = $this->child($folder, 'carga-' . bin2hex(random_bytes(16)) . '.tmp');
        $stream = fopen($file['tmp_name'], 'rb');
        if (!$stream) {
            throw new HttpError(422, 'No se pudo leer el archivo.');
        }
        try {
            $this->request($temporary, false, [CURLOPT_UPLOAD => true, CURLOPT_INFILE => $stream, CURLOPT_INFILESIZE => $file['size']]);
            $this->requireAvailable($folder, $name);
            $this->command(['RNFR ' . $this->absolute($temporary), 'RNTO ' . $this->absolute($target)]);
        } catch (\Throwable $error) {
            try {
                $this->command(['DELE ' . $this->absolute($temporary)]);
            } catch (\Throwable) {
                // The server may already have removed the incomplete upload.
            }
            throw $error;
        } finally {
            fclose($stream);
        }
    }

    public function download(mixed $path): array
    {
        $path = $this->path($path, false);
        $file = tmpfile();
        if (!$file) {
            throw new \RuntimeException('No se pudo crear el archivo temporal.');
        }
        try {
            $this->request($path, false, [
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_FILE => $file,
                CURLOPT_MAXFILESIZE => self::MAX_BYTES,
                CURLOPT_NOPROGRESS => false,
                CURLOPT_XFERINFOFUNCTION => fn ($handle, $total, $received) =>
                    $total > self::MAX_BYTES || $received > self::MAX_BYTES ? 1 : 0,
            ]);
            fflush($file);
            $size = fstat($file)['size'];
            rewind($file);
            return [$file, basename($path), $size];
        } catch (\Throwable $error) {
            fclose($file);
            throw $error;
        }
    }

    public function createDirectory(mixed $path, mixed $name): void
    {
        $remote = $this->child($this->path($path), $this->name($name));
        $this->command(['MKD ' . $this->absolute($remote)]);
    }

    public function remove(mixed $path, bool $directory): void
    {
        $path = $this->path($path, false);
        if ($directory && $this->listing($path)) {
            throw new HttpError(409, 'Solo se pueden eliminar carpetas vacías.');
        }
        $this->command([($directory ? 'RMD ' : 'DELE ') . $this->absolute($path)]);
    }

    private function command(array $commands): void
    {
        $this->request('', true, [CURLOPT_QUOTE => $commands, CURLOPT_NOBODY => true]);
    }

    private function request(string $path, bool $directory, array $options): string
    {
        $host = $this->config->get('FTP_HOST');
        $port = $this->config->get('FTP_PORT', '21');
        $mode = $this->config->get('FTP_MODE', 'ftps');
        $user = $this->config->get('FTP_USER');
        if ($host === '' || $user === '') {
            throw new HttpError(503, 'Configura FTP_HOST y FTP_USER en .env para administrar evidencias.');
        }
        if (!preg_match('/^[a-zA-Z0-9.-]+$/D', $host) || !ctype_digit($port) || (int) $port < 1 || (int) $port > 65535
            || !in_array($mode, ['ftp', 'ftps'], true) || ($this->config->production() && $mode !== 'ftps')) {
            throw new HttpError(503, 'Revisa la configuración FTP del servidor.');
        }
        $absolute = $this->absolute($path);
        $encoded = rawurlencode($absolute);
        $encoded = preg_replace('/(?<!^)%2F/', '/', $encoded);
        $url = "ftp://$host:$port/$encoded" . ($directory && $absolute !== '/' ? '/' : '');
        $handle = curl_init($url);
        $defaults = [
            CURLOPT_USERNAME => $user,
            CURLOPT_PASSWORD => $this->config->get('FTP_PASSWORD'),
            CURLOPT_USE_SSL => $mode === 'ftps' ? CURLUSESSL_ALL : CURLUSESSL_NONE,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FTP_SKIP_PASV_IP => true,
            CURLOPT_CONNECTTIMEOUT => 7,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_PROXY => '',
            CURLOPT_RETURNTRANSFER => true,
        ];
        $certificate = $this->config->get('FTP_CA_FILE');
        if ($certificate !== '') {
            $defaults[CURLOPT_CAINFO] = $certificate;
        }
        curl_setopt_array($handle, array_replace($defaults, $options));
        $response = curl_exec($handle);
        if ($response === false) {
            $error = curl_errno($handle);
            $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            error_log("Inventario FTP: curl=$error status=$status");
            throw match (true) {
                in_array($error, [CURLE_FILESIZE_EXCEEDED, CURLE_ABORTED_BY_CALLBACK], true) => new HttpError(413, 'El archivo supera 20 MB.'),
                in_array($status, [550, 553], true) => new HttpError(409, 'El servidor rechazó la operación. Revisa el nombre, permisos y contenido de la carpeta.'),
                default => new HttpError(502, 'No se pudo completar la operación con el servidor de evidencias.'),
            };
        }
        return is_string($response) ? $response : '';
    }

    private function requireAvailable(string $folder, string $name): void
    {
        foreach ($this->listing($folder) as $entry) {
            if ($entry['name'] === $name) {
                throw new HttpError(409, 'Ya existe una evidencia con ese nombre.');
            }
        }
    }

    private function absolute(string $path): string
    {
        $root = $this->path(trim($this->config->get('FTP_ROOT', '/'), '/'));
        return '/' . implode('/', array_filter([$root, $path], fn ($part) => $part !== ''));
    }

    private function child(string $path, string $name): string
    {
        return $path === '' ? $name : "$path/$name";
    }

    private function path(mixed $path, bool $allowEmpty = true): string
    {
        if ($path === '' && $allowEmpty) {
            return '';
        }
        if (!is_string($path) || strlen($path) > 1000) {
            throw new HttpError(422, 'La ruta no es válida.');
        }
        foreach (explode('/', $path) as $segment) {
            $this->name($segment);
        }
        return $path;
    }

    private function name(mixed $name): string
    {
        if (!is_string($name) || !$this->validSegment($name)) {
            throw new HttpError(422, 'Usa letras, números, espacios, guiones, paréntesis o puntos en el nombre.');
        }
        return $name;
    }

    private function validSegment(string $name): bool
    {
        return strlen($name) <= 180 && !str_ends_with($name, '.') && !str_ends_with($name, ' ')
            && preg_match('/^[\p{L}\p{N}_-][\p{L}\p{N} _.()\-]*$/uD', $name) === 1;
    }
}
