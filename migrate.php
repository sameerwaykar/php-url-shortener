<?php
$dsn  = "mysql:host=127.0.0.1;port=3306;dbname=url_shortener;charset=utf8mb4";
$user = "root";
$pass = "";

try {
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (PDOException $e) {
    die("Database connection failed: " . $e->getMessage());
}

$pdo->exec("
    CREATE TABLE IF NOT EXISTS links (
    id INT AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(10) NOT NULL UNIQUE,
    url TEXT NOT NULL,
    expires_at INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
");

echo "✅ Migration complete: 'urls' table is ready in MySQL.\n";
