<?php
declare(strict_types=1);

/**
 * Seeds all 219 Sri Mandoth Jewellers products from catalog_seed.json into MySQL.
 * Run via browser once (with ?api_key=YOUR_API_KEY) or via CLI: php seed_products.php
 */
require_once __DIR__ . '/db.php';

if (PHP_SAPI !== 'cli') {
    require_api_key();
}

$jsonFile = __DIR__ . '/catalog_seed.json';
if (!file_exists($jsonFile)) {
    die("catalog_seed.json not found.\n");
}

$products = json_decode((string) file_get_contents($jsonFile), true);
if (!is_array($products)) {
    die("Invalid catalog_seed.json.\n");
}

$pdo = get_pdo();
$now = now_ms();
$stmt = $pdo->prepare(
    'INSERT INTO products (code, name, factory, weights_json, image_file, updated_at)
     VALUES (?, ?, ?, ?, ?, ?)
     ON DUPLICATE KEY UPDATE
       name = VALUES(name),
       factory = VALUES(factory),
       image_file = VALUES(image_file),
       updated_at = VALUES(updated_at)'
);

$pdo->beginTransaction();
$count = 0;
foreach ($products as $p) {
    $stmt->execute([
        trim((string) ($p['code'] ?? '')),
        trim((string) ($p['name'] ?? '')),
        trim((string) ($p['factory'] ?? 'Unassigned')) ?: 'Unassigned',
        json_encode($p['weights'] ?? []),
        trim((string) ($p['imageFile'] ?? '')),
        $now,
    ]);
    $count++;
}
$pdo->commit();

if (PHP_SAPI === 'cli') {
    echo "Seeded {$count} products successfully.\n";
} else {
    json_response(['ok' => true, 'seededProducts' => $count]);
}
