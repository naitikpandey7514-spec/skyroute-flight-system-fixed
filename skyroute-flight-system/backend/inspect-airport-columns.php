<?php
require 'src/Core/Env.php';
\SkyRoute\Core\Env::load(__DIR__ . '/.env');
require 'src/Core/Database.php';

$db = \SkyRoute\Core\Database::connection();

$sql = "SELECT column_name, data_type, is_nullable
        FROM information_schema.columns
        WHERE table_schema = 'public'
          AND table_name = 'airports'
        ORDER BY ordinal_position";

foreach ($db->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
    echo $row['column_name'] . ' | '
       . $row['data_type'] . ' | nullable='
       . $row['is_nullable'] . PHP_EOL;
}
