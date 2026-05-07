<?php

$db = new PDO('sqlite:' . __DIR__ . '/db.sqlite');

$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$db->exec("
CREATE TABLE IF NOT EXISTS migrations (
    filename TEXT PRIMARY KEY
)
");

$files = glob(__DIR__ . '/migrations/*.sql');

sort($files);

foreach ($files as $file) {
    $name = basename($file);

    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM migrations WHERE filename = ?'
    );

    $stmt->execute([$name]);

    if ($stmt->fetchColumn() == 0) {
        echo "Applying $name\n";

        $sql = file_get_contents($file);

        $db->exec($sql);

        $insert = $db->prepare(
            'INSERT INTO migrations(filename) VALUES (?)'
        );

        $insert->execute([$name]);
    }
}