<?php

require __DIR__ . '/lib/bootstrap.php';

$dbPath = __DIR__ . '/db.sqlite';
if (file_exists($dbPath)) {
    unlink($dbPath);
}

$pdo = db();
$pdo->exec(file_get_contents(__DIR__ . '/schema.sql'));

// Run migrations on the fresh DB
$pdo->exec("
CREATE TABLE IF NOT EXISTS migrations (
    filename TEXT PRIMARY KEY
)
");

$files = glob(__DIR__ . '/migrations/*.sql');
sort($files);
foreach ($files as $file) {
    $name = basename($file);
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM migrations WHERE filename = ?');
    $stmt->execute([$name]);
    if ($stmt->fetchColumn() == 0) {
        $pdo->exec(file_get_contents($file));
        $pdo->prepare('INSERT INTO migrations(filename) VALUES (?)')->execute([$name]);
    }
}

$pdo->exec("
    INSERT INTO staff (email, name) VALUES
        ('freddy@folio.example', 'Freddy Folio')
");

$publicId = generate_public_id('Welcome Packet');

$stmt = $pdo->prepare('
    INSERT INTO documents (title, body, created_by, public_id)
    VALUES (?, ?, 1, ?)
');
$stmt->execute([
    'Welcome Packet',
    "Welcome to Folio!\n\nThis is the body of your welcome packet.",
    $publicId,
]);
$docId = (int) $pdo->lastInsertId();

$token = random_token();
$stmt = $pdo->prepare('
    INSERT INTO shares (document_id, token, recipient_email)
    VALUES (?, ?, ?)
');
$stmt->execute([$docId, $token, 'recipient@example.com']);

echo "Seeded db.sqlite.\n";
echo "Admin:        http://localhost:8000/admin.php\n";
echo "Sample share: http://localhost:8000/view.php?token={$token}\n";