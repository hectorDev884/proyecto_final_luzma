<?php
declare(strict_types=1);

namespace Inventory;

use PDOException;
use Throwable;

final class Application
{
    private readonly Database $db;
    private readonly AccessDao $access;
    private readonly AuthDao $auth;
    private readonly Session $session;
    private readonly string $method;
    private readonly string $path;

    public function __construct(private readonly Config $config, private readonly string $root)
    {
        $this->method = $_SERVER['REQUEST_METHOD'];
        $this->path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
        $this->session = new Session($config);
        $this->db = new Database($config->database());
        $this->access = new AccessDao($this->db);
        $this->auth = new AuthDao($this->db);
    }

    public function run(): void
    {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');
        header("Content-Security-Policy: default-src 'self'; style-src 'self' https://cdn.jsdelivr.net; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
        $user = null;
        try {
            $identity = $this->session->identity();
            if ($identity) {
                $candidate = $this->access->findUser((int) $identity[0]);
                if ($candidate && $candidate['active'] && $candidate['session_version'] === $identity[1]) {
                    $user = $candidate;
                }
            }
            if (in_array($this->method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                $this->session->verifyCsrf();
            }
            if (str_starts_with($this->path, '/api/')) {
                if (!$user) {
                    throw new HttpError(401, 'Inicia sesión para continuar.');
                }
                session_write_close();
                $this->api($user);
                return;
            }
            $this->page($user);
        } catch (HttpError $error) {
            $this->error($error->status, $error->getMessage());
        } catch (PDOException $error) {
            switch ($error->getCode()) {
                case '23503':
                    $this->error(409, 'El registro está en uso o la referencia ya no existe.');
                    break;
                case '23505':
                    $this->error(409, 'Ya existe un registro con ese nombre, correo o SKU.');
                    break;
                default:
                    error_log('Inventario PDO: ' . $error->getCode());
                    $this->error(500, 'No se pudo guardar o consultar la información.');
            }
        } catch (Throwable $error) {
            error_log('Inventario: ' . get_class($error) . ' en ' . basename($error->getFile()) . ':' . $error->getLine());
            $this->error(500, 'Ocurrió un error al procesar la solicitud.');
        }
    }

    private function page(?array $user): void
    {
        $route = "$this->method $this->path";
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        switch ($route) {
            case 'GET /':
                if (!$user) {
                    $this->redirect('/login');
                }
                $this->view('workspace', ['user' => $user, 'density' => $this->session->preference(), 'csrf' => $this->session->token()]);
                return;
            case 'GET /login':
                if ($user) {
                    $this->redirect('/');
                }
                $this->authView('login');
                return;
            case 'POST /login':
                $this->auth->attempt('login', $ip, 30);
                $email = Input::email($_POST['email'] ?? null);
                $password = $_POST['password'] ?? '';
                $account = $this->access->findUser($email);
                $valid = is_string($password) && strlen($password) <= 72 && !str_contains($password, "\0") && password_verify(
                    $password,
                    $account['password_hash'] ?? '$2y$12$WNhftoDBcl/9Qy12Ftcj7eAT/uDm/rBsxlrX.cGQPv9nlXVhPz1hW',
                );
                if (!$valid || !$account || !$account['active']) {
                    throw new HttpError(401, 'El correo o la contraseña no son válidos.');
                }
                $this->session->signIn($account);
                $this->redirect('/');
            case 'POST /logout':
                $this->session->signOut();
                $this->redirect('/login');
            case 'GET /password/forgot':
                $this->authView('forgot');
                return;
            case 'POST /password/forgot':
                $this->auth->attempt('recovery', $ip, 8);
                $account = $this->access->findUser(Input::email($_POST['email'] ?? null));
                $this->sendPasswordLink($account);
                $this->authView('sent');
                return;
            case 'GET /password/reset':
                $token = $_GET['token'] ?? '';
                if (!is_string($token) || !$this->auth->validToken($token)) {
                    throw new HttpError(422, 'El enlace es inválido o ya caducó.');
                }
                $this->authView('reset', ['token' => $token]);
                return;
            case 'POST /password/reset':
                $this->auth->attempt('reset', $ip, 12);
                $password = Input::password($_POST['password'] ?? null);
                $token = $_POST['token'] ?? '';
                if ($password !== ($_POST['confirmation'] ?? null) || !is_string($token)) {
                    throw new HttpError(422, 'Confirma la contraseña con el mismo valor.');
                }
                $this->auth->replacePassword($token, $password);
                $this->session->signOut();
                $this->redirect('/login?changed=1');
            default:
                throw new HttpError(404, 'No encontramos esta página.');
        }
    }

    private function api(array $user): void
    {
        $route = "$this->method $this->path";
        if ($route === 'PATCH /api/preference') {
            $this->session->setPreference(Input::text($this->input()['value'] ?? null, 'preferencia', 20));
            $this->json(['ok' => true]);
            return;
        }
        if ($route === 'POST /api/password/change') {
            $this->auth->attempt('change', (string) $user['id'], 5);
            $this->sendPasswordLink($user, true);
            $this->json(['message' => 'Revisa tu correo para continuar con el cambio.']);
            return;
        }
        if (preg_match('~^/api/(catalogs|access)/(products|categories|warehouses|users|roles)(?:/(\d+))?$~D', $this->path, $match)) {
            $this->manage($match, $user);
            return;
        }
        if ($route === 'POST /api/movements') {
            $this->permit($user, 'inventory');
            $this->json(['id' => (new MovementService($this->db))->register($this->input(), $user)]);
            return;
        }
        if ($route === 'GET /api/movements') {
            $this->permit($user, 'inventory');
            $this->json((new ReportsDao($this->db))->report('movements', $_GET));
            return;
        }
        if ($route === 'GET /api/stock') {
            $this->permit($user, 'inventory');
            $this->json((new ReportsDao($this->db))->report('stock', $_GET));
            return;
        }
        if ($this->method === 'GET' && preg_match('~^/api/reports/(stock|movements)(?:/(csv|xlsx|pdf))?$~D', $this->path, $match)) {
            $this->permit($user, 'reports');
            $report = (new ReportsDao($this->db))->report($match[1], $_GET, isset($match[2]));
            if (isset($match[2])) {
                (new ReportExporter())->send($match[1], $match[2], $report);
            } else {
                $this->json($report);
            }
            return;
        }
        if ($route === 'GET /api/overview') {
            $this->permit($user, 'inventory', 'reports', 'catalogs');
            $summary = $this->db->run(
                "SELECT (SELECT count(*) FROM products WHERE active) AS products, (SELECT count(*) FROM warehouses WHERE active) AS warehouses,
                 (SELECT coalesce(sum(quantity), 0) FROM stock) AS units, (SELECT count(*) FROM movements WHERE created_at >= current_date) AS today",
            )->fetch();
            $this->json($summary);
            return;
        }
        if (str_starts_with($this->path, '/api/evidence')) {
            $this->permit($user, 'evidence');
            $this->evidence($route);
            return;
        }
        throw new HttpError(404, 'Operación desconocida.');
    }

    private function manage(array $match, array $user): void
    {
        [, $group, $resource] = $match;
        $id = isset($match[3]) ? Input::id($match[3]) : null;
        $catalog = $group === 'catalogs';
        if ($catalog === in_array($resource, ['users', 'roles'], true)) {
            throw new HttpError(404, 'Recurso desconocido.');
        }
        if ($catalog && $this->method === 'GET') {
            $this->permit($user, 'catalogs', 'inventory', 'reports');
        } else {
            $this->permit($user, $catalog ? 'catalogs' : 'access');
        }
        $dao = $catalog ? new CatalogDao($this->db) : $this->access;
        if ($this->method === 'GET' && $id === null) {
            $this->json($dao->listing($resource));
            return;
        }
        if (($this->method === 'POST' && $id === null) || ($this->method === 'PUT' && $id !== null)) {
            $input = $this->input();
            $saved = match (true) {
                $catalog => $dao->save($resource, $id, $input),
                $resource === 'roles' => $this->access->saveRole($id, $input),
                default => $this->access->saveUser($id, $input, $user['id']),
            };
            $this->json(['id' => $saved]);
            return;
        }
        if ($this->method === 'DELETE' && $id !== null) {
            match (true) {
                $catalog => $dao->remove($resource, $id),
                $resource === 'roles' => $this->access->removeRole($id),
                default => $this->access->removeUser($id, $user['id']),
            };
            $this->json(['ok' => true]);
            return;
        }
        throw new HttpError(405, 'Método no permitido.');
    }

    private function evidence(string $route): void
    {
        $storage = new EvidenceStorage($this->config);
        $path = $_GET['path'] ?? '';
        switch ($route) {
            case 'GET /api/evidence':
                $this->json($storage->listing($path));
                return;
            case 'GET /api/evidence/download':
                [$file, $name, $size] = $storage->download($path);
                header('Content-Type: application/octet-stream');
                header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($name));
                header('Content-Length: ' . $size);
                fpassthru($file);
                fclose($file);
                return;
            case 'POST /api/evidence/upload':
                $storage->upload($_POST['path'] ?? '', $_FILES['file'] ?? []);
                break;
            case 'POST /api/evidence/folders':
                $input = $this->input();
                $storage->createDirectory($input['path'] ?? '', $input['name'] ?? '');
                break;
            case 'DELETE /api/evidence':
                $input = $this->input();
                $storage->remove($input['path'] ?? '', Input::boolean($input['directory'] ?? null));
                break;
            default:
                throw new HttpError(404, 'Operación desconocida.');
        }
        $this->json(['ok' => true]);
    }

    private function sendPasswordLink(?array $account, bool $authenticated = false): void
    {
        $mailer = new Mailer($this->config);
        if (!$mailer->configured()) {
            throw new HttpError(503, 'El correo no está configurado. Completa SMTP_HOST y SMTP_FROM en .env.');
        }
        if (!$account || !$account['active']) {
            return;
        }
        $token = $this->auth->issueToken($account['id'], $account['email']);
        if ($token !== null) {
            try {
                $mailer->passwordLink($account['email'], $token);
            } catch (Throwable $error) {
                error_log('Inventario SMTP: ' . get_class($error) . ' en código ' . $error->getCode());
                if ($authenticated) {
                    throw new HttpError(502, 'No se pudo enviar el correo. Revisa la configuración SMTP.');
                }
            }
        }
    }

    private function permit(array $user, string ...$permissions): void
    {
        if (!array_intersect($permissions, $user['permissions'])) {
            throw new HttpError(403, 'Tu rol no tiene permiso para esta operación.');
        }
    }

    private function input(): array
    {
        $body = file_get_contents('php://input', false, null, 0, 65537);
        $input = json_decode($body, true);
        if (strlen($body) > 65536 || !is_array($input) || !str_starts_with(ltrim($body), '{')) {
            throw new HttpError(422, 'Los datos de la solicitud no son válidos.');
        }
        return $input;
    }

    private function json(array $payload): void
    {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private function error(int $status, string $message): void
    {
        http_response_code($status);
        if (str_starts_with($this->path, '/api/')) {
            $this->json(['error' => $message]);
        } else {
            $this->authView('error', ['message' => $message]);
        }
    }

    private function authView(string $mode, array $data = []): void
    {
        $this->view('auth', $data + ['mode' => $mode, 'csrf' => $this->session->token()]);
    }

    private function view(string $name, array $variables): void
    {
        extract($variables, EXTR_SKIP);
        require $this->root . "/views/$name.php";
    }

    private function redirect(string $path): never
    {
        header('Location: ' . $path, true, 303);
        exit;
    }
}
