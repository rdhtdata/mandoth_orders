<?php
declare(strict_types=1);

/**
 * Shared helpers for schema migrations, MO/CO status reconciliation,
 * discrepancy verification, exception logging, and URL building.
 */

function ensure_schema_migrations(PDO $pdo): void {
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

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS exception_logs (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            entity_type VARCHAR(32) NOT NULL,
            entity_ref VARCHAR(64) NOT NULL,
            entity_uuid VARCHAR(64) NOT NULL DEFAULT "",
            action VARCHAR(48) NOT NULL,
            changes_json MEDIUMTEXT NOT NULL,
            reason_note TEXT NOT NULL,
            admin_user VARCHAR(120) NOT NULL DEFAULT "Admin",
            created_at BIGINT NOT NULL DEFAULT 0,
            INDEX idx_exc_created (created_at),
            INDEX idx_exc_ref (entity_ref),
            INDEX idx_exc_type (entity_type)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    try {
        $estCols = $pdo->query("SHOW COLUMNS FROM users LIKE 'can_customer_estimate'")->fetchAll();
        if (empty($estCols)) {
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
        $moUpdCol = $pdo->query("SHOW COLUMNS FROM manufacturer_orders LIKE 'updated_by'")->fetchAll();
        if (empty($moUpdCol)) {
            $pdo->exec('ALTER TABLE manufacturer_orders ADD COLUMN updated_by VARCHAR(120) NOT NULL DEFAULT ""');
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
        // Ignore non-fatal migration errors on already-migrated schemas
    }
}

function normalize_product_code(string $code): string {
    return (string) preg_replace('/[^A-Z0-9]/', '', strtoupper(trim($code)));
}

function is_manual_override(string $compiledMoNo): bool {
    return stripos(trim($compiledMoNo), 'MANUAL') === 0;
}

/**
 * Builds an in-memory lookup index of all active (non-deleted) Manufacturer Orders
 * and their line items for fast, exact discrepancy verification.
 *
 * @return array{orders: array<string, array<string, mixed>>, by_key: array<string, list<array{mo_no: string, weight: float}>>}
 */
function build_active_mo_index(PDO $pdo): array {
    $orders = [];
    $byKey = [];

    $stmt = $pdo->query(
        'SELECT mo.id, mo.order_no, mo.factory_name, mo.order_date,
                moi.product_code, moi.weight, moi.purity, moi.source_order_nos
         FROM manufacturer_orders mo
         LEFT JOIN manufacturer_order_items moi ON moi.order_id = mo.id
         WHERE mo.deleted_at IS NULL
         ORDER BY mo.id ASC'
    );

    foreach ($stmt->fetchAll() as $row) {
        $moNo = trim((string) ($row['order_no'] ?? ''));
        if ($moNo === '') continue;
        $moKey = strtoupper($moNo);
        $factory = strtolower(trim((string) ($row['factory_name'] ?? '')));

        if (!isset($orders[$moKey])) {
            $orders[$moKey] = [
                'id' => (int) $row['id'],
                'order_no' => $moNo,
                'factory_name' => (string) $row['factory_name'],
                'order_date' => (string) $row['order_date'],
            ];
        }

        if ($row['product_code'] === null) continue;
        $normCode = normalize_product_code((string) $row['product_code']);
        $purity = strtolower(trim((string) ($row['purity'] ?? '')));
        $weight = (float) ($row['weight'] ?? 0);
        $srcRaw = (string) ($row['source_order_nos'] ?? '');

        foreach (explode(',', $srcRaw) as $srcTok) {
            $srcOrder = strtolower(trim($srcTok));
            if ($srcOrder === '') continue;
            $key = $srcOrder . '|' . $factory . '|' . $normCode . '|' . $purity;
            $byKey[$key][] = [
                'mo_no' => $moNo,
                'weight' => $weight,
            ];
        }
    }

    return [
        'orders' => $orders,
        'by_key' => $byKey,
    ];
}

/**
 * Verifies a customer order item's true factory status against active Manufacturer Orders.
 *
 * Returns:
 *   status: 'manual' | 'sent_mo' | 'pending' | 'discrepancy'
 *   mo_no: verified MO number or MANUAL string (empty when pending/discrepancy)
 *   stale_mo_no: the broken MO reference when status === 'discrepancy'
 *   is_sent: bool (true for 'manual' and 'sent_mo', false for 'pending' and 'discrepancy')
 */
function resolve_item_factory_status(string $orderNo, array $item, array $moIndex): array {
    $raw = trim((string) ($item['compiled_mo_no'] ?? ''));
    if ($raw !== '' && is_manual_override($raw)) {
        return [
            'status' => 'manual',
            'mo_no' => $raw,
            'stale_mo_no' => '',
            'is_sent' => true,
        ];
    }

    $itemWt = (float) ($item['weight'] ?? 0);
    $key = strtolower(trim($orderNo)) . '|' .
        strtolower(trim((string) ($item['factory'] ?? ''))) . '|' .
        normalize_product_code((string) ($item['product_code'] ?? '')) . '|' .
        strtolower(trim((string) ($item['purity'] ?? '')));

    $matches = [];
    foreach (($moIndex['by_key'][$key] ?? []) as $cand) {
        if (abs($cand['weight'] - $itemWt) < 0.01) {
            $matches[] = $cand['mo_no'];
        }
    }

    if ($raw !== '') {
        foreach ($matches as $m) {
            if (strcasecmp($m, $raw) === 0) {
                return [
                    'status' => 'sent_mo',
                    'mo_no' => $m,
                    'stale_mo_no' => '',
                    'is_sent' => true,
                ];
            }
        }
        if (!empty($matches)) {
            return [
                'status' => 'sent_mo',
                'mo_no' => $matches[0],
                'stale_mo_no' => '',
                'is_sent' => true,
            ];
        }
        // compiled_mo_no points to a deleted MO or an MO that does not contain this item!
        return [
            'status' => 'discrepancy',
            'mo_no' => '',
            'stale_mo_no' => $raw,
            'is_sent' => false,
        ];
    }

    if (!empty($matches)) {
        return [
            'status' => 'sent_mo',
            'mo_no' => $matches[0],
            'stale_mo_no' => '',
            'is_sent' => true,
        ];
    }

    return [
        'status' => 'pending',
        'mo_no' => '',
        'stale_mo_no' => '',
        'is_sent' => false,
    ];
}

/**
 * Stamps blank customer_order_items.compiled_mo_no rows that match an active Manufacturer Order,
 * using normalized product codes so formatting differences (e.g. AV-63 vs AV63) never skip items.
 */
function reconcile_mo_links_for_mo(PDO $pdo, string $moNo, int $now): int {
    $moNo = trim($moNo);
    if ($moNo === '') return 0;

    $moStmt = $pdo->prepare(
        'SELECT mo.id, mo.factory_name, moi.product_code, moi.weight, moi.purity, moi.source_order_nos
         FROM manufacturer_orders mo
         INNER JOIN manufacturer_order_items moi ON moi.order_id = mo.id
         WHERE mo.order_no = ? AND mo.deleted_at IS NULL'
    );
    $moStmt->execute([$moNo]);
    $moItems = $moStmt->fetchAll();
    if (empty($moItems)) return 0;

    $affectedOrderIds = [];
    $updatedItems = 0;

    $findCoItems = $pdo->prepare(
        'SELECT coi.id, coi.order_id, coi.product_code, coi.weight, coi.purity, coi.factory, coi.compiled_mo_no
         FROM customer_order_items coi
         INNER JOIN customer_orders co ON co.id = coi.order_id
         WHERE co.deleted_at IS NULL AND LOWER(TRIM(co.order_no)) = LOWER(?)'
    );
    $updItem = $pdo->prepare('UPDATE customer_order_items SET compiled_mo_no = ? WHERE id = ?');

    foreach ($moItems as $mi) {
        $targetFactory = strtolower(trim((string) $mi['factory_name']));
        $targetCode = normalize_product_code((string) $mi['product_code']);
        $targetWeight = (float) $mi['weight'];
        $targetPurity = strtolower(trim((string) $mi['purity']));
        $srcNos = array_filter(array_map('trim', explode(',', (string) $mi['source_order_nos'])));

        foreach ($srcNos as $srcOrderNo) {
            $findCoItems->execute([$srcOrderNo]);
            foreach ($findCoItems->fetchAll() as $ci) {
                $existingMo = trim((string) ($ci['compiled_mo_no'] ?? ''));
                if ($existingMo !== '' && is_manual_override($existingMo)) {
                    continue; // Never overwrite an admin MANUAL exception
                }
                if ($existingMo !== '') {
                    continue; // Already stamped
                }
                if (
                    strtolower(trim((string) $ci['factory'])) === $targetFactory &&
                    normalize_product_code((string) $ci['product_code']) === $targetCode &&
                    abs((float) $ci['weight'] - $targetWeight) < 0.01 &&
                    strtolower(trim((string) $ci['purity'])) === $targetPurity
                ) {
                    $updItem->execute([$moNo, (int) $ci['id']]);
                    $affectedOrderIds[(int) $ci['order_id']] = true;
                    $updatedItems++;
                }
            }
        }
    }

    if (!empty($affectedOrderIds)) {
        $bumpCo = $pdo->prepare('UPDATE customer_orders SET updated_at = ? WHERE id = ?');
        foreach (array_keys($affectedOrderIds) as $coId) {
            $bumpCo->execute([$now, $coId]);
        }
    }

    return $updatedItems;
}

/**
 * After a Manufacturer Order is deleted or edited, clears stale compiled_mo_no references
 * pointing to $moNo (preserving MANUAL* overrides), re-links any item covered by another
 * active MO, and bumps customer_orders.updated_at so devices pull the corrected status.
 */
function reconcile_after_mo_change(PDO $pdo, string $moNo, int $now): int {
    $moNo = trim($moNo);
    if ($moNo === '') return 0;

    $moIndex = build_active_mo_index($pdo);

    $stmt = $pdo->prepare(
        'SELECT coi.id, coi.order_id, co.order_no, coi.product_code, coi.factory, coi.weight, coi.purity, coi.compiled_mo_no
         FROM customer_order_items coi
         INNER JOIN customer_orders co ON co.id = coi.order_id
         WHERE co.deleted_at IS NULL AND LOWER(TRIM(coi.compiled_mo_no)) = LOWER(?)'
    );
    $stmt->execute([$moNo]);
    $rows = $stmt->fetchAll();

    $updItem = $pdo->prepare('UPDATE customer_order_items SET compiled_mo_no = ? WHERE id = ?');
    $affectedOrderIds = [];
    $changed = 0;

    foreach ($rows as $row) {
        $existing = trim((string) $row['compiled_mo_no']);
        if (is_manual_override($existing)) continue;

        $resolved = resolve_item_factory_status((string) $row['order_no'], $row, $moIndex);
        $newMo = $resolved['is_sent'] ? $resolved['mo_no'] : '';
        if ($newMo !== $existing) {
            $updItem->execute([$newMo, (int) $row['id']]);
            $affectedOrderIds[(int) $row['order_id']] = true;
            $changed++;
        }
    }

    // Also stamp any newly added items in this MO if it still exists
    $changed += reconcile_mo_links_for_mo($pdo, $moNo, $now);

    if (!empty($affectedOrderIds)) {
        $bumpCo = $pdo->prepare('UPDATE customer_orders SET updated_at = ? WHERE id = ?');
        foreach (array_keys($affectedOrderIds) as $coId) {
            $bumpCo->execute([$now, $coId]);
        }
    }

    return $changed;
}

function log_exception(
    PDO $pdo,
    string $entityType,
    string $entityRef,
    string $entityUuid,
    string $action,
    array $changes,
    string $reasonNote,
    string $adminUser,
    int $now
): void {
    $stmt = $pdo->prepare(
        'INSERT INTO exception_logs
         (entity_type, entity_ref, entity_uuid, action, changes_json, reason_note, admin_user, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $entityType,
        $entityRef,
        $entityUuid,
        $action,
        json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]',
        trim($reasonNote),
        trim($adminUser) ?: 'Admin',
        $now,
    ]);
}

function compute_preset_dates(string $preset, string $fromDate, string $toDate): array {
    if ($preset === 'today') {
        return [date('Y-m-d'), date('Y-m-d'), 'today'];
    } elseif ($preset === 'week') {
        return [date('Y-m-d', strtotime('-6 days')), date('Y-m-d'), 'week'];
    } elseif ($preset === 'month') {
        return [date('Y-m-01'), date('Y-m-d'), 'month'];
    } elseif ($preset === '30d') {
        return [date('Y-m-d', strtotime('-29 days')), date('Y-m-d'), '30d'];
    } elseif ($preset === 'all') {
        return ['', '', 'all'];
    }
    return [$fromDate, $toDate, ''];
}

function build_url(array $params): string {
    $clean = [];
    foreach ($params as $k => $v) {
        if ($v === null || $v === '' || $v === false) continue;
        $clean[$k] = (string) $v;
    }
    return '?' . http_build_query($clean);
}
