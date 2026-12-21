<?php
declare(strict_types=1);

// Apply the fresh Subtext schema to the already-created, empty MySQL database.
// This is intentionally CLI-only; never expose a database installer over HTTP.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found.\n");
}
require_once __DIR__ . '/../app/bootstrap.php';

$config = appConfig()['db'];
$schemaPath = dirname(__DIR__, 2) . '/database/mysql/001_schema.sql';
if (!is_file($schemaPath) || !is_readable($schemaPath)) {
    fwrite(STDERR, "Schema file not found: {$schemaPath}\n");
    exit(2);
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$connection = null;
try {
    $connection = new mysqli(
        $config['host'],
        $config['user'],
        $config['password'],
        $config['name'],
        (int)$config['port']
    );
    $connection->set_charset('utf8mb4');
    $sql = file_get_contents($schemaPath);
    if ($sql === false || trim($sql) === '') {
        throw new RuntimeException('Schema file is empty or unreadable.');
    }

    $connection->multi_query($sql);
    do {
        if ($result = $connection->store_result()) {
            $result->free();
        }
    } while ($connection->more_results() && $connection->next_result());

    if ($connection->errno) {
        throw new RuntimeException($connection->error);
    }

    echo "Subtext database schema installed successfully.\n";
    echo "No student or teacher accounts and no personal data were imported.\n";
    echo "Default course catalogue entries were created; you can add more from the teacher workspace.\n";
} catch (Throwable $error) {
    fwrite(STDERR, "Database installation failed: " . $error->getMessage() . "\n");
    exit(1);
} finally {
    if ($connection instanceof mysqli) {
        $connection->close();
    }
}
