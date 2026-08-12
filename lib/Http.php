<?php
/**
 * Prompturgy — request/response plumbing.
 *
 * The deployment target is an Apache userdir with `Require method GET POST
 * OPTIONS` and no mod_rewrite, so the API is query-string routed and never uses
 * PUT/DELETE. Mutating calls must be POST and carry a CSRF token.
 *
 * @author  g023 (github.com/g023)
 * @license MIT
 */

declare(strict_types=1);

final class Http
{
    /** @var array<string,mixed>|null */
    private static ?array $body = null;

    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => self::basePath(),
            'httponly' => true,
            'samesite' => 'Lax',
            'secure'   => self::isHttps(),
        ]);
        session_name('prompturgy');
        @session_start();
    }

    /**
     * Let go of the session lock.
     *
     * PHP's session files are locked for the whole request, so a model call
     * that takes forty seconds would hold every other request behind it —
     * including the polls that are trying to show what that call is doing. The
     * CSRF check is done by then and nothing else writes to the session, so the
     * lock is released the moment the slow work starts.
     */
    public static function releaseSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    public static function isHttps(): bool
    {
        return (($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off')
            || (int) ($_SERVER['SERVER_PORT'] ?? 80) === 443
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    }

    /** Directory the app is mounted under, e.g. /~user/prompturgy/ */
    public static function basePath(): string
    {
        $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php');
        $dir = rtrim(str_replace('\\', '/', dirname($script)), '/');
        if (basename($dir) === 'api') {
            $dir = rtrim(dirname($dir), '/');
        }
        return ($dir === '' ? '' : $dir) . '/';
    }

    public static function method(): string
    {
        return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    }

    public static function isPost(): bool
    {
        return self::method() === 'POST';
    }

    // -----------------------------------------------------------------------
    // CSRF
    // -----------------------------------------------------------------------

    public static function csrfToken(): string
    {
        self::startSession();
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(24));
        }
        return (string) $_SESSION['csrf'];
    }

    public static function checkCsrf(): bool
    {
        self::startSession();
        $sent = (string) (
            $_SERVER['HTTP_X_CSRF_TOKEN']
            ?? self::raw('csrf')
            ?? ''
        );
        $have = (string) ($_SESSION['csrf'] ?? '');
        return $have !== '' && $sent !== '' && hash_equals($have, $sent);
    }

    // -----------------------------------------------------------------------
    // Input
    // -----------------------------------------------------------------------

    /** Decoded JSON body (or form fields) for the current request. @return array<string,mixed> */
    public static function body(): array
    {
        if (self::$body !== null) {
            return self::$body;
        }
        $ct = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
        $data = [];
        if (str_contains($ct, 'application/json')) {
            $raw = file_get_contents('php://input');
            if (is_string($raw) && $raw !== '') {
                $j = json_decode($raw, true);
                if (is_array($j)) {
                    $data = $j;
                }
            }
        }
        if (!$data && $_POST) {
            $data = $_POST;
        }
        return self::$body = $data;
    }

    /** Raw value from the JSON body, then POST, then GET. */
    public static function raw(string $key, mixed $default = null): mixed
    {
        $b = self::body();
        if (array_key_exists($key, $b)) {
            return $b[$key];
        }
        if (array_key_exists($key, $_POST)) {
            return $_POST[$key];
        }
        if (array_key_exists($key, $_GET)) {
            return $_GET[$key];
        }
        return $default;
    }

    public static function str(string $key, string $default = ''): string
    {
        $v = self::raw($key, $default);
        return is_scalar($v) ? trim((string) $v) : $default;
    }

    public static function int(string $key, int $default = 0): int
    {
        $v = self::raw($key, $default);
        return is_numeric($v) ? (int) $v : $default;
    }

    public static function num(string $key, float $default = 0.0): float
    {
        $v = self::raw($key, $default);
        return is_numeric($v) ? (float) $v : $default;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $v = self::raw($key, null);
        if ($v === null) {
            return $default;
        }
        if (is_bool($v)) {
            return $v;
        }
        $s = strtolower(trim((string) (is_scalar($v) ? $v : '')));
        return in_array($s, ['1', 'true', 'yes', 'on'], true);
    }

    /** @return array<int,mixed> */
    public static function arr(string $key): array
    {
        $v = self::raw($key, []);
        if (is_array($v)) {
            return array_values($v);
        }
        if (is_string($v) && trim($v) !== '') {
            $j = json_decode($v, true);
            if (is_array($j)) {
                return array_values($j);
            }
            return array_values(array_filter(array_map('trim', explode(',', $v)), static fn(string $s): bool => $s !== ''));
        }
        return [];
    }

    /** @return array<string,mixed> */
    public static function obj(string $key): array
    {
        $v = self::raw($key, []);
        if (is_array($v)) {
            return $v;
        }
        if (is_string($v) && trim($v) !== '') {
            $j = json_decode($v, true);
            if (is_array($j)) {
                return $j;
            }
        }
        return [];
    }

    // -----------------------------------------------------------------------
    // Output
    // -----------------------------------------------------------------------

    public static function noStore(): void
    {
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');
    }

    /** @param array<string,mixed> $extra */
    public static function ok(mixed $data = null, array $extra = []): never
    {
        self::send(array_merge(['ok' => true, 'data' => $data], $extra), 200);
    }

    public static function fail(string $message, int $status = 400, mixed $data = null): never
    {
        self::send(['ok' => false, 'error' => $message, 'data' => $data], $status);
    }

    /** @param array<string,mixed> $payload */
    public static function send(array $payload, int $status = 200): never
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            self::noStore();
        }
        echo json_encode(
            $payload,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR
        );
        exit;
    }

    /** Stream a JSON document as a download (used by the export endpoint). */
    public static function download(array $payload, string $filename): never
    {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) . '"');
            self::noStore();
        }
        echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    public static function requirePost(): void
    {
        if (!self::isPost()) {
            self::fail('This action requires POST.', 405);
        }
        if (!self::checkCsrf()) {
            self::fail('Invalid or missing CSRF token — reload the page.', 419);
        }
    }

    /** HTML-escape helper for the shell template. */
    public static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
