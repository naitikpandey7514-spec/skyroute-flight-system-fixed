<?php
require 'src/Core/Env.php';
\SkyRoute\Core\Env::load(__DIR__ . '/.env');
require 'src/Core/Database.php';

$db = \SkyRoute\Core\Database::connection();

echo "DATABASE: ";
echo $db->query('SELECT current_database()')->fetchColumn();
echo PHP_EOL . PHP_EOL;

echo "AIRPORT-RELATED TABLES:" . PHP_EOL;

$stmt = $db->query("
    SELECT table_name
    FROM information_schema.tables
    WHERE table_schema = 'public'
      AND table_name ILIKE '%airport%'
    ORDER BY table_name
");

$tables = $stmt->fetchAll(PDO::FETCH_COLUMN);

if (!$tables) {
    echo "No airport-related tables found." . PHP_EOL;
}

foreach ($tables as $table) {
    echo $table . PHP_EOL;
}
