<?php
require 'src/Core/Env.php';
\SkyRoute\Core\Env::load(__DIR__ . '/.env');
require 'src/Core/Database.php';

$db = \SkyRoute\Core\Database::connection();

foreach (['airports'] as $table) {
    $stmt = $db->query(
        'SELECT COUNT(*) FROM "' . $table . '"'
    );

    echo $table . ' rows: ' . $stmt->fetchColumn() . PHP_EOL;

    $stmt = $db->query('SELECT * FROM "' . $table . '" LIMIT 5');

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        print_r($row);
    }
}
