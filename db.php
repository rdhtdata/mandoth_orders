<?php
declare(strict_types=1);

function resolve_config_path(): ?string {
    $outsidePath = dirname(__DIR__) . '/mandoth_config.php';
    $localPath = __DIR__ . '/config.php';

    // If local config.php exists inside public_html, mirror it safely outside public_html
    if (file_exists($localPath) && !file_exists($outsidePath)) {
        @copy($localPath, $outsidePath);
    }

    if (file_exists($outsidePath)) {
        return $outsidePath;
    }
    if (file_exists($localPath)) {
        return $localPath;
    }
    return null;
}

function load_config(): array {
    static $cfg = null;
    if ($cfg !== null) {
        return $cfg;
    }
    $path = resolve_config_path();
    if ($path === null) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok' => false,
            'error' => 'Missing config.php. Visit setup.php to complete one-click setup.',
        ]);
        exit;
    }
    $cfg = require $path;
    if (!empty($cfg['timezone'])) {
        date_default_timezone_set($cfg['timezone']);
    }
    return $cfg;
}

function get_pdo(): PDO {
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }
    $cfg = load_config();
    $dsn = sprintf(
        'mysql:host=%s;dbname=%s;charset=utf8mb4',
        $cfg['db_host'],
        $cfg['db_name']
    );
    $pdo = new PDO($dsn, $cfg['db_user'], $cfg['db_pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}

function now_ms(): int {
    return (int) round(microtime(true) * 1000);
}

function json_response(array $data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function require_api_key(): void {
    $cfg = load_config();
    $expected = (string) ($cfg['api_key'] ?? '');
    $provided = '';

    if (!empty($_SERVER['HTTP_X_API_KEY'])) {
        $provided = trim((string) $_SERVER['HTTP_X_API_KEY']);
    } elseif (!empty($_SERVER['HTTP_AUTHORIZATION']) && preg_match('/^Bearer\s+(.+)$/i', $_SERVER['HTTP_AUTHORIZATION'], $m)) {
        $provided = trim($m[1]);
    } elseif (!empty($_GET['api_key'])) {
        $provided = trim((string) $_GET['api_key']);
    }

    if ($expected === '' || !hash_equals($expected, $provided)) {
        json_response(['ok' => false, 'error' => 'Unauthorized: invalid API key.'], 401);
    }
}
