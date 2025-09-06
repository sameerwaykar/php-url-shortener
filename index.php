<?php
function load_env(string $path = '.env')
{
    $pairs = [];
    if (file_exists($path)) {
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    } elseif (file_exists('.env.example')) {
        $lines = file('.env.example', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    } else {
        return [];
    }
    foreach ($lines as $line) {
        if (trim($line) === '' || str_starts_with(trim($line), '#'))
            continue;
        [$k, $v] = explode('=', $line, 2) + [null, null];
        if ($k)
            $pairs[trim($k)] = trim($v);
    }
    return $pairs;
}

$env = load_env();
$appDomain = rtrim($env['APP_DOMAIN'] ?? 'http://localhost:8000', '/');
$codeLen = intval($env['CODE_LENGTH'] ?? 7);

$appDomain = rtrim(getenv('APP_DOMAIN') ?: 'http://localhost:8000', '/');
$codeLen = intval(getenv('CODE_LENGTH') ?: 7);
if ($codeLen < 6)
    $codeLen = 6;
if ($codeLen > 8)
    $codeLen = 8;

$dsn = "mysql:host=127.0.0.1;port=3306;dbname=url_shortener;charset=utf8mb4";
$user = "root";
$pass = "";

if (!$dsn || !$user) {
    die("❌ Missing DB_DSN or DB_USER in .env file\n");
}

try {
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (PDOException $e) {
    die("❌ DB Connection failed: " . $e->getMessage());
}



function json_response($data, $status = 200)
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

function normalize_url(string $url): ?string
{
    $url = trim($url);
    if ($url === '')
        return null;
    if (!preg_match('#^https?://#i', $url)) {
        $url = 'http://' . $url;
    }
    $parts = parse_url($url);
    if ($parts === false)
        return null;

    $scheme = strtolower($parts['scheme'] ?? 'http');
    $host = $parts['host'] ?? null;
    if (!$host)
        return null;

    $port = isset($parts['port']) ? ':' . $parts['port'] : '';
    $path = $parts['path'] ?? '/';
    $query = isset($parts['query']) ? '?' . $parts['query'] : '';
    $fragment = ''; 

    $normalized = "$scheme://$host$port$path$query";
    if (!filter_var($normalized, FILTER_VALIDATE_URL))
        return null;

    return $normalized;
}

function generate_code(int $len = 7): string
{
    $chars = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $bytes = random_bytes($len);
    $out = '';
    for ($i = 0; $i < $len; $i++) {
        $out .= $chars[ord($bytes[$i]) % strlen($chars)];
    }
    return $out;
}

function find_by_url(PDO $pdo, string $url)
{
    $stmt = $pdo->prepare('SELECT * FROM links WHERE url = ? LIMIT 1');
    $stmt->execute([$url]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function find_by_code(PDO $pdo, string $code)
{
    $stmt = $pdo->prepare('SELECT * FROM links WHERE code = ? LIMIT 1');
    $stmt->execute([$code]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function insert_link(PDO $pdo, string $code, string $url, ?int $expires_at)
{
    $stmt = $pdo->prepare('INSERT INTO links (code, url, expires_at) VALUES (?, ?, ?)');
    $stmt->execute([$code, $url, $expires_at]);
}



$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($method === 'POST' && $path === '/api/shorten') {
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $long = $input['url'] ?? $input['long_url'] ?? null;
    $ttl_min = isset($input['ttl_minutes']) ? (int) $input['ttl_minutes'] : null;
    $expiry_ts = isset($input['expiry_timestamp']) ? (int) $input['expiry_timestamp'] : null;

    if (!$long)
        json_response(['error' => 'Missing url field'], 400);
    $normalized = normalize_url($long);
    if (!$normalized)
        json_response(['error' => 'Invalid url'], 400);

 
    $existing = find_by_url($pdo, $normalized);
    if ($existing) {
        $short = $appDomain . '/u/' . $existing['code'];
        json_response(['code' => $existing['code'], 'short_url' => $short, 'expires_at' => $existing['expires_at']]);
    }


    $expires_at = null;
    if ($ttl_min !== null && $ttl_min > 0) {
        $expires_at = time() + ($ttl_min * 60);
    } elseif ($expiry_ts !== null && $expiry_ts > time()) {
        $expires_at = $expiry_ts;
    }


    $tries = 0;
    do {
        $code = generate_code($GLOBALS['codeLen']);
        $conflict = find_by_code($pdo, $code);
        $tries++;
        if ($tries > 10) {
            json_response(['error' => 'Failed to generate unique code'], 500);
        }
    } while ($conflict);


    insert_link($pdo, $code, $normalized, $expires_at);

    $short = $appDomain . '/u/' . $code;
    json_response(['code' => $code, 'short_url' => $short, 'expires_at' => $expires_at], 201);
}


if ($method === 'GET' && preg_match('#^/u/([A-Za-z0-9]{6,8})$#', $path, $matches)) {
    $code = $matches[1];
    $row = find_by_code($pdo, $code);
    if (!$row)
        json_response(['error' => 'Not found'], 404);
    if ($row['expires_at'] !== null && $row['expires_at'] < time()) {
        json_response(['error' => 'Link expired'], 410);
    }
    header('Location: ' . $row['url'], true, 302);
    exit;
}


if ($method === 'GET' && preg_match('#^/api/info/([A-Za-z0-9]{6,8})$#', $path, $matches)) {
    $code = $matches[1];
    $row = find_by_code($pdo, $code);
    if (!$row)
        json_response(['error' => 'Not found'], 404);
    json_response([
        'code' => $row['code'],
        'url' => $row['url'],
        'created_at' => $row['created_at'],
        'expires_at' => $row['expires_at']
    ]);
}


if ($method === 'GET' && ($path === '/' || $path === '')) {
    header('Content-Type: text/plain; charset=utf-8');
    echo "Minimal PHP URL shortener\n";
    echo "POST /api/shorten -> {url, ttl_minutes} returns {code, short_url}\n";
    echo "GET /u/{code} -> redirects\n";
    echo "GET /api/info/{code} -> metadata\n";
    exit;
}


http_response_code(404);
echo "Not found\n";
