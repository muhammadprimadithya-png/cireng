<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Jakarta');

function database(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $databasePath = getenv('SARA_DB_PATH');
    if ($databasePath === false || $databasePath === '') {
        $databasePath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'sara-private' . DIRECTORY_SEPARATOR . 'store.sqlite';
    }
    $directory = dirname($databasePath);
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Cannot create private database directory.');
    }

    $pdo = new PDO('sqlite:' . $databasePath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS admins (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT NOT NULL UNIQUE,
            password_hash TEXT NOT NULL,
            created_at TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS products (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            description TEXT NOT NULL DEFAULT \'\',
            price INTEGER NOT NULL CHECK (price > 0),
            emoji TEXT NOT NULL DEFAULT \'🍽️\',
            active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0, 1)),
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS product_images (
            product_id INTEGER PRIMARY KEY,
            mime_type TEXT NOT NULL CHECK (mime_type = \'image/jpeg\'),
            image_data BLOB NOT NULL,
            updated_at TEXT NOT NULL,
            FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
        );
        CREATE TABLE IF NOT EXISTS orders (
            id TEXT PRIMARY KEY,
            customer_name TEXT NOT NULL,
            phone TEXT NOT NULL,
            address TEXT NOT NULL,
            delivery TEXT NOT NULL,
            note TEXT NOT NULL DEFAULT \'\',
            payment TEXT NOT NULL,
            items_json TEXT NOT NULL,
            total INTEGER NOT NULL CHECK (total >= 0),
            status TEXT NOT NULL,
            access_hash TEXT NOT NULL,
            ip_hash TEXT NOT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_orders_created_at ON orders(created_at);
        CREATE INDEX IF NOT EXISTS idx_orders_ip_created ON orders(ip_hash, created_at);
        CREATE TABLE IF NOT EXISTS login_attempts (
            ip_hash TEXT PRIMARY KEY,
            attempts INTEGER NOT NULL,
            window_started INTEGER NOT NULL,
            blocked_until INTEGER NOT NULL DEFAULT 0
        );'
    );
    return $pdo;
}

function start_app_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $host = parse_url('http://' . (string)($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST);
    $remoteAddress = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $localDevelopment = in_array($remoteAddress, ['127.0.0.1', '::1'], true) &&
        in_array(strtolower((string)$host), ['localhost', '127.0.0.1', '::1'], true);
    $isHttps = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && $_SERVER['HTTPS'] !== 'off';
    if (!$isHttps && !$localDevelopment) {
        http_response_code(426);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        exit('HTTPS is required.');
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    session_name('sara_admin_session');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isHttps || !$localDevelopment,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();
    if (!isset($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
}

function json_response(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function request_json(): array
{
    $length = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($length > 65536) {
        json_response(['error' => 'Permintaan terlalu besar.'], 413);
    }
    $raw = file_get_contents('php://input');
    $data = json_decode($raw === false ? '' : $raw, true);
    if (!is_array($data)) {
        json_response(['error' => 'Format permintaan tidak valid.'], 400);
    }
    return $data;
}

function require_csrf(): void
{
    $provided = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $expected = $_SESSION['csrf'] ?? '';
    if (!is_string($provided) || !is_string($expected) || $expected === '' || !hash_equals($expected, $provided)) {
        json_response(['error' => 'Sesi keamanan tidak valid. Muat ulang halaman lalu coba lagi.'], 419);
    }
}

function require_admin(): int
{
    $id = filter_var($_SESSION['admin_id'] ?? null, FILTER_VALIDATE_INT);
    if ($id === false || $id === null || $id < 1) {
        json_response(['error' => 'Silakan login sebagai admin.'], 401);
    }
    $sessionAuthHash = $_SESSION['admin_auth_hash'] ?? '';
    $statement = database()->prepare('SELECT password_hash FROM admins WHERE id = :id');
    $statement->execute(['id' => $id]);
    $admin = $statement->fetch();
    if (!$admin || !is_string($sessionAuthHash) ||
        !hash_equals(hash('sha256', $admin['password_hash']), $sessionAuthHash)) {
        unset($_SESSION['admin_id'], $_SESSION['admin_auth_hash']);
        json_response(['error' => 'Sesi admin sudah tidak berlaku. Silakan login kembali.'], 401);
    }
    return $id;
}

function text_length(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

function public_product(array $row): array
{
    return [
        'id' => (int)$row['id'],
        'name' => $row['name'],
        'description' => $row['description'],
        'price' => (int)$row['price'],
        'emoji' => $row['emoji'],
        'image' => !empty($row['image_available']),
        'active' => (bool)$row['active'],
    ];
}
