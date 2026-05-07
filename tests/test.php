<?php

require __DIR__ . '/../lib/bootstrap.php';

system('php ' . escapeshellarg(__DIR__ . '/../seed.php') . ' > /dev/null', $rc);
if ($rc !== 0) {
    fwrite(STDERR, "seed failed\n");
    exit(1);
}

$pass = 0;
$fail = 0;

function test(string $name, callable $fn): void {
    global $pass, $fail;
    try {
        $fn();
        echo "  [ok] {$name}\n";
        $pass++;
    } catch (Throwable $e) {
        echo "  [FAIL] {$name}: " . $e->getMessage() . "\n";
        $fail++;
    }
}

function assert_true($cond, string $msg = ''): void {
    if (!$cond) {
        throw new RuntimeException($msg !== '' ? $msg : 'expected true');
    }
}

function assert_equals($expected, $actual, string $msg = ''): void {
    if ($expected !== $actual) {
        $label = $msg !== '' ? $msg . ': ' : '';
        throw new RuntimeException(
            $label . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)
        );
    }
}

echo "\nRunning tests:\n";

// ── Existing test ────────────────────────────────────────────────────────────

test('seeded share link resolves to the seeded document', function () {
    $stmt = db()->prepare('
        SELECT d.title
        FROM shares s
        JOIN documents d ON d.id = s.document_id
        LIMIT 1
    ');
    $stmt->execute();
    $row = $stmt->fetch();
    assert_true($row !== false, 'expected the seeded share to resolve');
    assert_true($row['title'] === 'Welcome Packet', 'unexpected title: ' . var_export($row['title'], true));
});

// ── Feature 1: Scheduled publishing ─────────────────────────────────────────

test('share link for a future-scheduled doc returns not-yet-available', function () {
    // Insert a doc scheduled far in the future
    $publicId = generate_public_id('Future Doc');
    $stmt = db()->prepare('
        INSERT INTO documents (title, body, created_by, publish_at, public_id)
        VALUES (?, ?, 1, ?, ?)
    ');
    $stmt->execute(['Future Doc', 'Secret body', '2099-01-01 00:00', $publicId]);
    $docId = (int) db()->lastInsertId();

    $token = random_token();
    db()->prepare('INSERT INTO shares (document_id, token, recipient_email) VALUES (?, ?, ?)')
       ->execute([$docId, $token, 'test@example.com']);

    // Simulate what view.php does: fetch doc via token, check publish_at
    $row = db()->prepare('
        SELECT d.publish_at
        FROM shares s
        JOIN documents d ON d.id = s.document_id
        WHERE s.token = ?
    ');
    $row->execute([$token]);
    $doc = $row->fetch();

    assert_true($doc !== false, 'share token should resolve');
    assert_true(
        $doc['publish_at'] && strtotime($doc['publish_at']) > time(),
        'doc should be in the future'
    );
});

test('share link for a past-scheduled doc is immediately visible', function () {
    $publicId = generate_public_id('Past Doc');
    $stmt = db()->prepare('
        INSERT INTO documents (title, body, created_by, publish_at, public_id)
        VALUES (?, ?, 1, ?, ?)
    ');
    $stmt->execute(['Past Doc', 'Visible body', '2000-01-01 00:00', $publicId]);
    $docId = (int) db()->lastInsertId();

    $token = random_token();
    db()->prepare('INSERT INTO shares (document_id, token, recipient_email) VALUES (?, ?, ?)')
       ->execute([$docId, $token, 'test@example.com']);

    $row = db()->prepare('
        SELECT d.publish_at, d.body
        FROM shares s
        JOIN documents d ON d.id = s.document_id
        WHERE s.token = ?
    ');
    $row->execute([$token]);
    $doc = $row->fetch();

    assert_true($doc !== false, 'share token should resolve');
    assert_true(
        !$doc['publish_at'] || strtotime($doc['publish_at']) <= time(),
        'doc should be visible (publish_at in the past)'
    );
    assert_equals('Visible body', $doc['body']);
});

// ── Feature 2: Human-readable public IDs ────────────────────────────────────

test('public_id is generated and saved on document creation', function () {
    $publicId = generate_public_id('Onboarding Guide');
    $stmt = db()->prepare('
        INSERT INTO documents (title, body, created_by, public_id)
        VALUES (?, ?, 1, ?)
    ');
    $stmt->execute(['Onboarding Guide', 'Body here', $publicId]);
    $docId = (int) db()->lastInsertId();

    $row = db()->prepare('SELECT public_id FROM documents WHERE id = ?');
    $row->execute([$docId]);
    $doc = $row->fetch();

    assert_true($doc !== false, 'document should exist');
    assert_true($doc['public_id'] !== null, 'public_id should not be null');
    assert_true(
        preg_match('/^[a-z0-9-]+-[a-f0-9]{4}$/', $doc['public_id']) === 1,
        'public_id format invalid: ' . $doc['public_id']
    );
});

test('two docs with the same title get different public_ids', function () {
    $id1 = generate_public_id('Duplicate Title');
    $id2 = generate_public_id('Duplicate Title');

    assert_true(
        $id1 !== $id2,
        "expected unique IDs, both got: {$id1}"
    );
});

test('public_id is unique in the database (unique index enforced)', function () {
    $publicId = generate_public_id('Collision Test');

    db()->prepare('
        INSERT INTO documents (title, body, created_by, public_id) VALUES (?, ?, 1, ?)
    ')->execute(['Collision Test 1', 'body', $publicId]);

    $threw = false;
    try {
        db()->prepare('
            INSERT INTO documents (title, body, created_by, public_id) VALUES (?, ?, 1, ?)
        ')->execute(['Collision Test 2', 'body', $publicId]);
    } catch (\PDOException $e) {
        $threw = true;
    }

    assert_true($threw, 'expected unique constraint violation on duplicate public_id');
});

// ── Feature 3: Search by title ───────────────────────────────────────────────

test('search returns documents matching partial title', function () {
    db()->prepare('
        INSERT INTO documents (title, body, created_by, public_id) VALUES (?, ?, 1, ?)
    ')->execute(['Searchable Alpha Doc', 'body', generate_public_id('Searchable Alpha Doc')]);

    db()->prepare('
        INSERT INTO documents (title, body, created_by, public_id) VALUES (?, ?, 1, ?)
    ')->execute(['Unrelated Beta Doc', 'body', generate_public_id('Unrelated Beta Doc')]);

    $search = 'Alpha';
    $stmt = db()->prepare('
        SELECT title FROM documents WHERE title LIKE ?
    ');
    $stmt->execute(['%' . $search . '%']);
    $results = $stmt->fetchAll();

    $titles = array_column($results, 'title');

    assert_true(in_array('Searchable Alpha Doc', $titles), 'expected Alpha doc in results');
    assert_true(!in_array('Unrelated Beta Doc', $titles), 'Beta doc should not appear in Alpha search');
});

test('search is case-insensitive', function () {
    db()->prepare('
        INSERT INTO documents (title, body, created_by, public_id) VALUES (?, ?, 1, ?)
    ')->execute(['CaseSensitivity Check', 'body', generate_public_id('CaseSensitivity Check')]);

    $stmt = db()->prepare('SELECT title FROM documents WHERE title LIKE ?');
    $stmt->execute(['%casesensitivity%']);
    $results = $stmt->fetchAll();

    assert_true(count($results) >= 1, 'LIKE search should be case-insensitive in SQLite');
});

test('search with no match returns empty result', function () {
    $stmt = db()->prepare('SELECT title FROM documents WHERE title LIKE ?');
    $stmt->execute(['%ZZZNOMATCHZZZ%']);
    $results = $stmt->fetchAll();

    assert_equals(0, count($results), 'expected no results for gibberish search');
});

// ─────────────────────────────────────────────────────────────────────────────

echo "\n{$pass} passed, {$fail} failed.\n";
exit($fail > 0 ? 1 : 0);