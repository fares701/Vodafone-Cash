
<?php
declare(strict_types=1);

define('DB_CHARSET', 'utf8mb4');
define('SMS_INGEST_TOKEN', getenv('SMS_INGEST_TOKEN') ?: '');

define('UPLOAD_DIR', __DIR__ . '/storage/receipts');

function db(): PDO {
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $databaseUrl = getenv('DATABASE_URL');

    if (!$databaseUrl) {
        throw new RuntimeException('DATABASE_URL is not configured.');
    }

    $db = parse_url($databaseUrl);

    if (
        $db === false ||
        empty($db['host']) ||
        empty($db['user']) ||
        !isset($db['pass']) ||
        empty($db['path'])
    ) {
        throw new RuntimeException('Invalid DATABASE_URL.');
    }

    $host = $db['host'];
    $port = $db['port'] ?? 3306;
    $name = ltrim($db['path'], '/');
    $user = rawurldecode($db['user']);
    $pass = rawurldecode($db['pass']);

    $pdo = new PDO(
        "mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4",
        $user,
        $pass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]
    );

    return $pdo;
}
