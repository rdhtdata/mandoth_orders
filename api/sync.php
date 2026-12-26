<?php
declare(strict_types=1);

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../helpers.php';

header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, X-API-Key, Authorization');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_api_key();

$action = $_GET['action'] ?? '';
$pdo = get_pdo();
ensure_schema_migrations($pdo);

function ensure_users_estimate_column(PDO $pdo): void {
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM users LIKE 'can_customer_estimate'")->fetchAll();
        if (empty($cols)) {
            $pdo->exec('ALTER TABLE users ADD COLUMN can_customer_estimate TINYINT(1) NOT NULL DEFAULT 0');
            $pdo->exec("UPDATE users SET can_customer_estimate = 1 WHERE role = 'ADMIN'");
        }
        $catCols = $pdo->query("SHOW COLUMNS FROM users LIKE 'can_edit_catalog'")->fetchAll();
        if (empty($catCols)) {
            $pdo->exec('ALTER TABLE users ADD COLUMN can_edit_catalog TINYINT(1) NOT NULL DEFAULT 0');
            $pdo->exec("UPDATE users SET can_edit_catalog = 1 WHERE role = 'ADMIN'");
        }
        $moCol = $pdo->query("SHOW COLUMNS FROM customer_order_items LIKE 'compiled_mo_no'")->fetchAll();
        if (empty($moCol)) {
            $pdo->exec('ALTER TABLE customer_order_items ADD COLUMN compiled_mo_no VARCHAR(64) NOT NULL DEFAULT ""');
        }
        $coUpdCol = $pdo->query("SHOW COLUMNS FROM customer_orders LIKE 'updated_by'")->fetchAll();
        if (empty($coUpdCol)) {
            $pdo->exec('ALTER TABLE customer_orders ADD COLUMN updated_by VARCHAR(120) NOT NULL DEFAULT ""');
        }
        $coiRemCol = $pdo->query("SHOW COLUMNS FROM customer_order_items LIKE 'remarks'")->fetchAll();
        if (empty($coiRemCol)) {
            $pdo->exec('ALTER TABLE customer_order_items ADD COLUMN remarks TEXT NOT NULL');
        }
        $moiRemCol = $pdo->query("SHOW COLUMNS FROM manufacturer_order_items LIKE 'remarks'")->fetchAll();
        if (empty($moiRemCol)) {
            $pdo->exec('ALTER TABLE manufacturer_order_items ADD COLUMN remarks TEXT NOT NULL');
        }
    } catch (Throwable $_) {
        // Ignore if table not yet created
    }
}

function ensure_sync_logs_table(PDO $pdo): void {
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS sync_logs (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(64) NOT NULL DEFAULT "",
            employee_name VARCHAR(120) NOT NULL DEFAULT "",
            device_code VARCHAR(32) NOT NULL DEFAULT "",
            sync_type VARCHAR(32) NOT NULL DEFAULT "auto",
            pushed_count INT NOT NULL DEFAULT 0,
            pulled_count INT NOT NULL DEFAULT 0,
            synced_at BIGINT NOT NULL DEFAULT 0,
            INDEX idx_sync_logs_time (synced_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

function record_sync_log(PDO $pdo, string $username, string $employeeName, string $deviceCode, string $syncType, int $pushed, int $pulled, int $serverTime): void {
    $pdo->prepare(
        'INSERT INTO sync_logs (username, employee_name, device_code, sync_type, pushed_count, pulled_count, synced_at)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([$username, $employeeName, $deviceCode, $syncType, $pushed, $pulled, $serverTime]);

    // Keep only the latest 50 sync records
    $pdo->exec(
        'DELETE FROM sync_logs WHERE id NOT IN (SELECT id FROM (SELECT id FROM sync_logs ORDER BY id DESC LIMIT 50) AS keep_rows)'
    );
}

try {
    if ($action === 'ping') {
        $counts = [
            'products' => (int) $pdo->query('SELECT COUNT(*) FROM products')->fetchColumn(),
            'customerOrders' => (int) $pdo->query('SELECT COUNT(*) FROM customer_orders WHERE deleted_at IS NULL')->fetchColumn(),
            'manufacturerOrders' => (int) $pdo->query('SELECT COUNT(*) FROM manufacturer_orders WHERE deleted_at IS NULL')->fetchColumn(),
        ];
        json_response([
            'ok' => true,
            'serverTime' => now_ms(),
            'counts' => $counts,
        ]);
    } elseif ($action === 'push' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        handle_push($pdo);
    } elseif ($action === 'pull') {
        handle_pull($pdo);
    } elseif ($action === 'image') {
        handle_image_download();
    } else {
        json_response(['ok' => false, 'error' => 'Unknown action. Use ping, push, pull, or image.'], 400);
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    json_response(['ok' => false, 'error' => $e->getMessage()], 500);
}

function get_uploads_dir(): string {
    // Store uploaded product images outside public_html so Git deploys never erase them
    $outside = dirname(__DIR__, 2) . '/mandoth_uploads/product_images';
    if (!is_dir($outside)) {
        @mkdir($outside, 0755, true);
    }
    if (is_dir($outside) && is_writable($outside)) {
        return $outside;
    }
    $fallback = dirname(__DIR__) . '/uploads/product_images';
    if (!is_dir($fallback)) {
        @mkdir($fallback, 0755, true);
    }
    return $fallback;
}

function handle_image_download(): void {
    $file = basename(trim((string) ($_GET['file'] ?? '')));
    if ($file === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $file)) {
        http_response_code(400);
        exit;
    }
    $path = get_uploads_dir() . '/' . $file;
    if (!file_exists($path)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

function handle_push(PDO $pdo): void {
    $raw = file_get_contents('php://input');
    $body = json_decode($raw ?: '{}', true);
    if (!is_array($body)) {
        json_response(['ok' => false, 'error' => 'Invalid JSON body.'], 400);
    }

    $serverTime = now_ms();
    $username = strtolower(trim((string) ($body['username'] ?? '')));
    $deviceCode = trim((string) ($body['deviceCode'] ?? ''));
    $employeeName = trim((string) ($body['employeeName'] ?? ''));
    $syncType = !empty($body['force']) ? 'force_push' : 'push';

    $pushedProducts = 0;
    $pushedCustomerOrders = 0;
    $pushedManufacturerOrders = 0;
    $pushedUsers = 0;
    $deletedCount = 0;

    $pdo->beginTransaction();

    // 0. Upsert users (syncs admin-created logins, permission edits, and password changes)
    $upsertUser = $pdo->prepare(
        'INSERT INTO users
         (username, display_name, role, password_hash, password_version, can_customer_order, can_manufacturer_order, can_order_logs, can_customer_estimate, can_edit_catalog, device_code, updated_at, deleted_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL)
         ON DUPLICATE KEY UPDATE
            display_name = IF(VALUES(updated_at) >= updated_at, VALUES(display_name), display_name),
            role = IF(VALUES(updated_at) >= updated_at, VALUES(role), role),
            password_hash = IF(VALUES(updated_at) >= updated_at, VALUES(password_hash), password_hash),
            password_version = IF(VALUES(updated_at) >= updated_at, VALUES(password_version), password_version),
            can_customer_order = IF(VALUES(updated_at) >= updated_at, VALUES(can_customer_order), can_customer_order),
            can_manufacturer_order = IF(VALUES(updated_at) >= updated_at, VALUES(can_manufacturer_order), can_manufacturer_order),
            can_order_logs = IF(VALUES(updated_at) >= updated_at, VALUES(can_order_logs), can_order_logs),
            can_customer_estimate = IF(VALUES(updated_at) >= updated_at, VALUES(can_customer_estimate), can_customer_estimate),
            can_edit_catalog = IF(VALUES(updated_at) >= updated_at, VALUES(can_edit_catalog), can_edit_catalog),
            device_code = IF(VALUES(updated_at) >= updated_at, VALUES(device_code), device_code),
            updated_at = GREATEST(updated_at, VALUES(updated_at)),
            deleted_at = IF(VALUES(updated_at) >= updated_at, NULL, deleted_at)'
    );
    foreach (($body['users'] ?? []) as $u) {
        $uname = strtolower(trim((string) ($u['username'] ?? '')));
        $phash = trim((string) ($u['passwordHash'] ?? ''));
        if ($uname === '' || $phash === '') continue;
        $isAdm = strtoupper(trim((string) ($u['role'] ?? 'EMPLOYEE'))) === 'ADMIN';
        $upsertUser->execute([
            $uname,
            trim((string) ($u['displayName'] ?? $uname)),
            $isAdm ? 'ADMIN' : 'EMPLOYEE',
            $phash,
            max(1, (int) ($u['passwordVersion'] ?? 1)),
            ($isAdm || !empty($u['canCustomerOrder'])) ? 1 : 0,
            ($isAdm || !empty($u['canManufacturerOrder'])) ? 1 : 0,
            ($isAdm || !empty($u['canOrderLogs'])) ? 1 : 0,
            ($isAdm || !empty($u['canCustomerEstimate'])) ? 1 : 0,
            ($isAdm || !empty($u['canEditCatalog'])) ? 1 : 0,
            trim((string) ($u['deviceCode'] ?? '')),
            max($serverTime, (int) ($u['updatedAt'] ?? $serverTime)),
        ]);
        $pushedUsers++;
    }

    $softDelUser = $pdo->prepare('UPDATE users SET deleted_at = ?, updated_at = ? WHERE username = ?');
    foreach (($body['deletedUsernames'] ?? []) as $uname) {
        $un = strtolower(trim((string) $uname));
        if ($un === '') continue;
        $softDelUser->execute([$serverTime, $serverTime, $un]);
        $deletedCount++;
    }

    // 1. Upsert products (merging weight lists so weights added on different devices never overwrite each other)
    $selectProd = $pdo->prepare('SELECT weights_json, image_file FROM products WHERE code = ?');
    $upsertProd = $pdo->prepare(
        'INSERT INTO products (code, name, factory, weights_json, image_file, updated_at)
         VALUES (?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
            name = VALUES(name),
            factory = VALUES(factory),
            weights_json = VALUES(weights_json),
            image_file = IF(VALUES(image_file) != "", VALUES(image_file), image_file),
            updated_at = VALUES(updated_at)'
    );

    foreach (($body['products'] ?? []) as $p) {
        $code = trim((string) ($p['code'] ?? ''));
        if ($code === '') continue;
        $incomingWeights = array_map('floatval', is_array($p['weights'] ?? null) ? $p['weights'] : []);
        $selectProd->execute([$code]);
        $existing = $selectProd->fetch();
        $existingWeights = $existing ? (json_decode((string) $existing['weights_json'], true) ?: []) : [];
        $mergedWeights = array_values(array_unique(array_filter(array_merge($existingWeights, $incomingWeights), fn($w) => $w > 0)));
        sort($mergedWeights, SORT_NUMERIC);

        $imgFile = basename(trim((string) ($p['imageFile'] ?? '')));
        $imgB64 = trim((string) ($p['imageBase64'] ?? ''));
        if ($imgFile !== '' && $imgB64 !== '' && preg_match('/^[A-Za-z0-9._-]+$/', $imgFile)) {
            $decoded = base64_decode($imgB64, true);
            if ($decoded !== false && strlen($decoded) > 0 && strlen($decoded) <= 2_000_000) {
                @file_put_contents(get_uploads_dir() . '/' . $imgFile, $decoded, LOCK_EX);
            }
        }

        $upsertProd->execute([
            $code,
            trim((string) ($p['name'] ?? '')),
            trim((string) ($p['factory'] ?? 'Unassigned')) ?: 'Unassigned',
            json_encode($mergedWeights),
            $imgFile,
            $serverTime,
        ]);
        $pushedProducts++;
    }

    // 2. Upsert customer orders
    $findCo = $pdo->prepare('SELECT id FROM customer_orders WHERE order_uuid = ?');
    $insertCo = $pdo->prepare(
        'INSERT INTO customer_orders
         (order_uuid, order_no, customer_name, customer_phone, notes, order_date, order_time, total_weight, created_by, updated_by, device_code, created_at, updated_at, deleted_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL)'
    );
    $updateCo = $pdo->prepare(
        'UPDATE customer_orders SET
            order_no = ?, customer_name = ?, customer_phone = ?, notes = ?,
            order_date = ?, order_time = ?, total_weight = ?,
            created_by = ?, updated_by = ?, device_code = ?, updated_at = ?, deleted_at = NULL
         WHERE id = ?'
    );
    $delCoItems = $pdo->prepare('DELETE FROM customer_order_items WHERE order_id = ?');
    $insCoItem = $pdo->prepare(
        'INSERT INTO customer_order_items
         (order_id, sl_no, product_code, product_name, factory, weight, quantity, purity, total_weight, image_file, compiled_mo_no, remarks)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );

    foreach (($body['customerOrders'] ?? []) as $co) {
        $uuid = trim((string) ($co['orderUuid'] ?? ''));
        $orderNo = trim((string) ($co['orderNo'] ?? ''));
        if ($uuid === '' || $orderNo === '') continue;

        $items = is_array($co['items'] ?? null) ? $co['items'] : [];
        $totalWt = 0.0;
        foreach ($items as $it) {
            $totalWt += (float) ($it['totalWeight'] ?? ((float) ($it['weight'] ?? 0) * (int) ($it['quantity'] ?? 1)));
        }

        $createdBy = trim((string) ($co['createdBy'] ?? '')) ?: $employeeName;
        $updatedBy = trim((string) ($co['updatedBy'] ?? ''));
        $findCo->execute([$uuid]);
        $existingId = $findCo->fetchColumn();

        $existingManualBySig = [];
        if ($existingId) {
            $orderId = (int) $existingId;
            // Preserve admin MANUAL* overrides so a stale device push cannot wipe them
            $prevItemsStmt = $pdo->prepare('SELECT product_code, factory, weight, purity, compiled_mo_no FROM customer_order_items WHERE order_id = ?');
            $prevItemsStmt->execute([$orderId]);
            foreach ($prevItemsStmt->fetchAll() as $pi) {
                $prevMo = trim((string) ($pi['compiled_mo_no'] ?? ''));
                if ($prevMo !== '' && is_manual_override($prevMo)) {
                    $sig = normalize_product_code((string) $pi['product_code']) . '|' .
                        strtolower(trim((string) $pi['factory'])) . '|' .
                        number_format((float) $pi['weight'], 2, '.', '') . '|' .
                        strtolower(trim((string) $pi['purity']));
                    $existingManualBySig[$sig] = $prevMo;
                }
            }
            $updateCo->execute([
                $orderNo,
                trim((string) ($co['customerName'] ?? '')),
                trim((string) ($co['customerPhone'] ?? '')),
                trim((string) ($co['notes'] ?? '')),
                trim((string) ($co['orderDate'] ?? date('Y-m-d'))),
                trim((string) ($co['orderTime'] ?? '00:00')) ?: '00:00',
                $totalWt,
                $createdBy,
                $updatedBy,
                $deviceCode,
                $serverTime,
                $orderId,
            ]);
            $delCoItems->execute([$orderId]);
        } else {
            $insertCo->execute([
                $uuid,
                $orderNo,
                trim((string) ($co['customerName'] ?? '')),
                trim((string) ($co['customerPhone'] ?? '')),
                trim((string) ($co['notes'] ?? '')),
                trim((string) ($co['orderDate'] ?? date('Y-m-d'))),
                trim((string) ($co['orderTime'] ?? '00:00')) ?: '00:00',
                $totalWt,
                $createdBy,
                $updatedBy,
                $deviceCode,
                (int) ($co['createdAt'] ?? $serverTime),
                $serverTime,
            ]);
            $orderId = (int) $pdo->lastInsertId();
        }

        $sl = 1;
        foreach ($items as $it) {
            $wt = (float) ($it['weight'] ?? 0);
            $qty = max(1, (int) ($it['quantity'] ?? 1));
            $code = trim((string) ($it['productCode'] ?? ''));
            $fac = trim((string) ($it['factory'] ?? 'Unassigned')) ?: 'Unassigned';
            $pur = trim((string) ($it['purity'] ?? '92.5%')) ?: '92.5%';
            $moRef = trim((string) ($it['compiledMoNo'] ?? ''));
            if (!is_manual_override($moRef)) {
                $sig = normalize_product_code($code) . '|' .
                    strtolower($fac) . '|' .
                    number_format($wt, 2, '.', '') . '|' .
                    strtolower($pur);
                if (isset($existingManualBySig[$sig])) {
                    $moRef = $existingManualBySig[$sig];
                }
            }
            $insCoItem->execute([
                $orderId,
                (int) ($it['slNo'] ?? $sl),
                $code,
                trim((string) ($it['productName'] ?? '')),
                $fac,
                $wt,
                $qty,
                $pur,
                (float) ($it['totalWeight'] ?? ($wt * $qty)),
                trim((string) ($it['imageFile'] ?? '')),
                $moRef,
                trim((string) ($it['remarks'] ?? '')),
            ]);
            $sl++;
        }
        $pushedCustomerOrders++;
    }

    // 3. Upsert manufacturer orders
    $findMo = $pdo->prepare('SELECT id FROM manufacturer_orders WHERE order_uuid = ?');
    $insertMo = $pdo->prepare(
        'INSERT INTO manufacturer_orders
         (order_uuid, order_no, factory_name, order_date, source_dates, notes, total_weight, created_by, device_code, created_at, updated_at, deleted_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL)'
    );
    $updateMo = $pdo->prepare(
        'UPDATE manufacturer_orders SET
            order_no = ?, factory_name = ?, order_date = ?, source_dates = ?, notes = ?,
            total_weight = ?, created_by = ?, device_code = ?, updated_at = ?, deleted_at = NULL
         WHERE id = ?'
    );
    $delMoItems = $pdo->prepare('DELETE FROM manufacturer_order_items WHERE order_id = ?');
    $insMoItem = $pdo->prepare(
        'INSERT INTO manufacturer_order_items
         (order_id, sl_no, product_code, product_name, weight, quantity, purity, total_weight, image_file, source_order_nos, remarks)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );

    foreach (($body['manufacturerOrders'] ?? []) as $mo) {
        $uuid = trim((string) ($mo['orderUuid'] ?? ''));
        $orderNo = trim((string) ($mo['orderNo'] ?? ''));
        if ($uuid === '' || $orderNo === '') continue;

        $items = is_array($mo['items'] ?? null) ? $mo['items'] : [];
        $totalWt = 0.0;
        foreach ($items as $it) {
            $totalWt += (float) ($it['totalWeight'] ?? ((float) ($it['weight'] ?? 0) * (int) ($it['quantity'] ?? 1)));
        }
        $sourceDates = is_array($mo['sourceDates'] ?? null)
            ? implode(',', array_map('trim', $mo['sourceDates']))
            : trim((string) ($mo['sourceDates'] ?? ''));
        $createdBy = trim((string) ($mo['createdBy'] ?? '')) ?: $employeeName;

        $findMo->execute([$uuid]);
        $existingId = $findMo->fetchColumn();

        if ($existingId) {
            $orderId = (int) $existingId;
            $updateMo->execute([
                $orderNo,
                trim((string) ($mo['factoryName'] ?? '')),
                trim((string) ($mo['orderDate'] ?? date('Y-m-d'))),
                $sourceDates,
                trim((string) ($mo['notes'] ?? '')),
                $totalWt,
                $createdBy,
                $deviceCode,
                $serverTime,
                $orderId,
            ]);
            $delMoItems->execute([$orderId]);
        } else {
            $insertMo->execute([
                $uuid,
                $orderNo,
                trim((string) ($mo['factoryName'] ?? '')),
                trim((string) ($mo['orderDate'] ?? date('Y-m-d'))),
                $sourceDates,
                trim((string) ($mo['notes'] ?? '')),
                $totalWt,
                $createdBy,
                $deviceCode,
                (int) ($mo['createdAt'] ?? $serverTime),
                $serverTime,
            ]);
            $orderId = (int) $pdo->lastInsertId();
        }

        $sl = 1;
        foreach ($items as $it) {
            $wt = (float) ($it['weight'] ?? 0);
            $qty = max(1, (int) ($it['quantity'] ?? 1));
            $insMoItem->execute([
                $orderId,
                (int) ($it['slNo'] ?? $sl),
                trim((string) ($it['productCode'] ?? '')),
                trim((string) ($it['productName'] ?? '')),
                $wt,
                $qty,
                trim((string) ($it['purity'] ?? '92.5%')) ?: '92.5%',
                (float) ($it['totalWeight'] ?? ($wt * $qty)),
                trim((string) ($it['imageFile'] ?? '')),
                trim((string) ($it['sourceOrderNos'] ?? '')),
                trim((string) ($it['remarks'] ?? '')),
            ]);
            $sl++;
        }
        $pushedManufacturerOrders++;
        reconcile_after_mo_change($pdo, $orderNo, $serverTime);
    }

    // 4. Process deletions (soft-delete tombstone so other devices also remove them, and remove line items)
    $softDelCo = $pdo->prepare('UPDATE customer_orders SET deleted_at = ?, updated_at = ? WHERE order_uuid = ?');
    $delCoItemsByUuid = $pdo->prepare('DELETE coi FROM customer_order_items coi INNER JOIN customer_orders co ON co.id = coi.order_id WHERE co.order_uuid = ?');
    foreach (($body['deletedCustomerOrderUuids'] ?? []) as $uuid) {
        $u = trim((string) $uuid);
        if ($u === '') continue;
        $delCoItemsByUuid->execute([$u]);
        $softDelCo->execute([$serverTime, $serverTime, $u]);
        $deletedCount++;
    }

    $findMoNoByUuid = $pdo->prepare('SELECT order_no FROM manufacturer_orders WHERE order_uuid = ?');
    $softDelMo = $pdo->prepare('UPDATE manufacturer_orders SET deleted_at = ?, updated_at = ? WHERE order_uuid = ?');
    $delMoItemsByUuid = $pdo->prepare('DELETE moi FROM manufacturer_order_items moi INNER JOIN manufacturer_orders mo ON mo.id = moi.order_id WHERE mo.order_uuid = ?');
    foreach (($body['deletedManufacturerOrderUuids'] ?? []) as $uuid) {
        $u = trim((string) $uuid);
        if ($u === '') continue;
        $findMoNoByUuid->execute([$u]);
        $deletedMoNo = (string) ($findMoNoByUuid->fetchColumn() ?: '');
        $delMoItemsByUuid->execute([$u]);
        $softDelMo->execute([$serverTime, $serverTime, $u]);
        if ($deletedMoNo !== '') {
            reconcile_after_mo_change($pdo, $deletedMoNo, $serverTime);
        }
        $deletedCount++;
    }

    $pdo->commit();

    $totalPushed = $pushedUsers + $pushedProducts + $pushedCustomerOrders + $pushedManufacturerOrders + $deletedCount;
    record_sync_log($pdo, $username, $employeeName, $deviceCode, $syncType, $totalPushed, 0, $serverTime);

    json_response([
        'ok' => true,
        'serverTime' => $serverTime,
        'pushedUsers' => $pushedUsers,
        'pushedProducts' => $pushedProducts,
        'pushedCustomerOrders' => $pushedCustomerOrders,
        'pushedManufacturerOrders' => $pushedManufacturerOrders,
        'deletedCount' => $deletedCount,
    ]);
}

function handle_pull(PDO $pdo): void {
    $since = max(0, (int) ($_GET['since'] ?? 0));
    $serverTime = now_ms();

    // Products updated since timestamp
    $pStmt = $pdo->prepare('SELECT code, name, factory, weights_json, image_file, updated_at FROM products WHERE updated_at > ? ORDER BY code ASC');
    $pStmt->execute([$since]);
    $products = [];
    foreach ($pStmt->fetchAll() as $row) {
        $products[] = [
            'code' => $row['code'],
            'name' => $row['name'],
            'factory' => $row['factory'],
            'weights' => json_decode((string) $row['weights_json'], true) ?: [],
            'imageFile' => $row['image_file'],
            'updatedAt' => (int) $row['updated_at'],
        ];
    }

    // Active customer orders updated since timestamp
    $coStmt = $pdo->prepare('SELECT * FROM customer_orders WHERE deleted_at IS NULL AND updated_at > ? ORDER BY order_date DESC, order_time DESC');
    $coStmt->execute([$since]);
    $coRows = $coStmt->fetchAll();
    $coItemStmt = $pdo->prepare('SELECT * FROM customer_order_items WHERE order_id = ? ORDER BY sl_no ASC');
    $customerOrders = [];
    foreach ($coRows as $row) {
        $coItemStmt->execute([(int) $row['id']]);
        $items = array_map(fn($it) => [
            'slNo' => (int) $it['sl_no'],
            'productCode' => $it['product_code'],
            'productName' => $it['product_name'],
            'factory' => $it['factory'],
            'weight' => (float) $it['weight'],
            'quantity' => (int) $it['quantity'],
            'purity' => $it['purity'],
            'totalWeight' => (float) $it['total_weight'],
            'imageFile' => $it['image_file'],
            'compiledMoNo' => (string) ($it['compiled_mo_no'] ?? ''),
            'remarks' => (string) ($it['remarks'] ?? ''),
        ], $coItemStmt->fetchAll());

        $customerOrders[] = [
            'orderUuid' => $row['order_uuid'],
            'orderNo' => $row['order_no'],
            'customerName' => $row['customer_name'],
            'customerPhone' => $row['customer_phone'],
            'notes' => $row['notes'],
            'orderDate' => $row['order_date'],
            'orderTime' => $row['order_time'],
            'totalWeight' => (float) $row['total_weight'],
            'createdBy' => $row['created_by'],
            'updatedBy' => (string) ($row['updated_by'] ?? ''),
            'createdAt' => (int) $row['created_at'],
            'updatedAt' => (int) $row['updated_at'],
            'items' => $items,
        ];
    }

    // Active manufacturer orders updated since timestamp
    $moStmt = $pdo->prepare('SELECT * FROM manufacturer_orders WHERE deleted_at IS NULL AND updated_at > ? ORDER BY order_date DESC');
    $moStmt->execute([$since]);
    $moRows = $moStmt->fetchAll();
    $moItemStmt = $pdo->prepare('SELECT * FROM manufacturer_order_items WHERE order_id = ? ORDER BY sl_no ASC');
    $manufacturerOrders = [];
    foreach ($moRows as $row) {
        $moItemStmt->execute([(int) $row['id']]);
        $items = array_map(fn($it) => [
            'slNo' => (int) $it['sl_no'],
            'productCode' => $it['product_code'],
            'productName' => $it['product_name'],
            'weight' => (float) $it['weight'],
            'quantity' => (int) $it['quantity'],
            'purity' => $it['purity'],
            'totalWeight' => (float) $it['total_weight'],
            'imageFile' => $it['image_file'],
            'sourceOrderNos' => $it['source_order_nos'],
            'remarks' => (string) ($it['remarks'] ?? ''),
        ], $moItemStmt->fetchAll());

        $rawDates = trim((string) $row['source_dates']);
        $manufacturerOrders[] = [
            'orderUuid' => $row['order_uuid'],
            'orderNo' => $row['order_no'],
            'factoryName' => $row['factory_name'],
            'orderDate' => $row['order_date'],
            'sourceDates' => $rawDates === '' ? [] : array_values(array_filter(array_map('trim', explode(',', $rawDates)))),
            'notes' => $row['notes'],
            'totalWeight' => (float) $row['total_weight'],
            'createdBy' => $row['created_by'],
            'createdAt' => (int) $row['created_at'],
            'updatedAt' => (int) $row['updated_at'],
            'items' => $items,
        ];
    }

    // Deleted UUIDs since timestamp
    $delCoStmt = $pdo->prepare('SELECT order_uuid FROM customer_orders WHERE deleted_at IS NOT NULL AND updated_at > ?');
    $delCoStmt->execute([$since]);
    $deletedCoUuids = $delCoStmt->fetchAll(PDO::FETCH_COLUMN);

    $delMoStmt = $pdo->prepare('SELECT order_uuid FROM manufacturer_orders WHERE deleted_at IS NOT NULL AND updated_at > ?');
    $delMoStmt->execute([$since]);
    $deletedMoUuids = $delMoStmt->fetchAll(PDO::FETCH_COLUMN);

    // Users updated since timestamp
    $uStmt = $pdo->prepare('SELECT * FROM users WHERE deleted_at IS NULL AND updated_at > ? ORDER BY username ASC');
    $uStmt->execute([$since]);
    $users = array_map(fn($row) => [
        'username' => $row['username'],
        'displayName' => $row['display_name'],
        'role' => $row['role'],
        'passwordHash' => $row['password_hash'],
        'passwordVersion' => (int) $row['password_version'],
        'canCustomerOrder' => ((int) $row['can_customer_order']) === 1,
        'canManufacturerOrder' => ((int) $row['can_manufacturer_order']) === 1,
        'canOrderLogs' => ((int) $row['can_order_logs']) === 1,
        'canCustomerEstimate' => ((int) ($row['can_customer_estimate'] ?? 0)) === 1,
        'canEditCatalog' => ((int) ($row['can_edit_catalog'] ?? 0)) === 1,
        'deviceCode' => $row['device_code'],
        'updatedAt' => (int) $row['updated_at'],
    ], $uStmt->fetchAll());

    $delUStmt = $pdo->prepare('SELECT username FROM users WHERE deleted_at IS NOT NULL AND updated_at > ?');
    $delUStmt->execute([$since]);
    $deletedUsernames = $delUStmt->fetchAll(PDO::FETCH_COLUMN);

    // Record pull sync event if caller identified themselves (or forced sync)
    $pullUser = strtolower(trim((string) ($_GET['username'] ?? '')));
    $pullEmp = trim((string) ($_GET['employee'] ?? ''));
    $pullDev = trim((string) ($_GET['device'] ?? ''));
    $isForce = !empty($_GET['force']);
    $totalPulled = count($users) + count($products) + count($customerOrders) + count($manufacturerOrders);
    if ($isForce || $pullUser !== '' || $pullEmp !== '') {
        record_sync_log(
            $pdo,
            $pullUser,
            $pullEmp,
            $pullDev,
            $isForce ? 'force_sync' : 'auto_sync',
            (int) ($_GET['pushed'] ?? 0),
            $totalPulled,
            $serverTime
        );
    }

    json_response([
        'ok' => true,
        'serverTime' => $serverTime,
        'users' => $users,
        'deletedUsernames' => $deletedUsernames,
        'products' => $products,
        'customerOrders' => $customerOrders,
        'manufacturerOrders' => $manufacturerOrders,
        'deletedCustomerOrderUuids' => $deletedCoUuids,
        'deletedManufacturerOrderUuids' => $deletedMoUuids,
    ]);
}
