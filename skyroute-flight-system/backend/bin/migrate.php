<?php
declare(strict_types=1);

// CLI usage (run from /backend):
//   php bin/migrate.php            # apply pending migrations from ../database/migrations
//   php bin/migrate.php --seed     # apply migrations, then run all seeders (idempotent)
// Each migration runs in a transaction and is recorded in schema_migrations.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require __DIR__ . '/../src/bootstrap.php';

use SkyRoute\Core\Database;

$root = dirname(__DIR__, 2);
$pdo = Database::connection();
$pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
    filename VARCHAR(255) PRIMARY KEY,
    applied_at TIMESTAMPTZ NOT NULL DEFAULT now()
)');

$applied = $pdo->query('SELECT filename FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);

foreach (glob($root . '/database/migrations/*.sql') ?: [] as $file) {
    $name = basename($file);
    if (in_array($name, $applied, true)) {
        echo "skip   {$name}\n";
        continue;
    }
    echo "apply  {$name}\n";
    $pdo->beginTransaction();
    try {
        $pdo->exec((string) file_get_contents($file));
        $stmt = $pdo->prepare('INSERT INTO schema_migrations (filename) VALUES (:f)');
        $stmt->execute([':f' => $name]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        fwrite(STDERR, "FAILED {$name}: {$e->getMessage()}\n");
        exit(1);
    }
}

if (in_array('--seed', $argv ?? [], true)) {
    foreach (glob($root . '/database/seeders/*.sql') ?: [] as $file) {
        echo 'seed   ' . basename($file) . "\n";
        $pdo->exec((string) file_get_contents($file));
    }
}

echo "Done.\n";
