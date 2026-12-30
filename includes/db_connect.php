<?php
$configPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
$databaseConfig = is_file($configPath) ? require $configPath : array();

if (!is_array($databaseConfig)) {
    die('Database configuration is invalid.');
}

$host = isset($databaseConfig['host']) ? $databaseConfig['host'] : (getenv('DB_HOST') ?: 'localhost');
$port = isset($databaseConfig['port']) ? (int) $databaseConfig['port'] : (int) (getenv('DB_PORT') ?: 3306);
$dbname = isset($databaseConfig['database']) ? $databaseConfig['database'] : (getenv('DB_NAME') ?: 'desh_business');
$username = isset($databaseConfig['username']) ? $databaseConfig['username'] : (getenv('DB_USERNAME') ?: 'root');
$password = isset($databaseConfig['password']) ? $databaseConfig['password'] : (getenv('DB_PASSWORD') ?: '');

try {
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        $host,
        $port,
        $dbname
    );
    $pdo = new PDO($dsn, $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    if ($pdo->query("SHOW TABLES LIKE 'sales'")->fetchColumn()) {
        $discountColumn = $pdo->query("SHOW COLUMNS FROM sales LIKE 'discount'")->fetch();
        if (!$discountColumn) {
            $pdo->exec('ALTER TABLE sales ADD COLUMN discount DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER amount_paid');
        }
    }
} catch(PDOException $e) {
    die("Connection failed: " . $e->getMessage());
}
?>