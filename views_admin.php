<?php
declare(strict_types=1);

/**
 * Web Portal Admin Exception handlers, rich filter engine,
 * Factories & Customers pages, Exception Log tab, and Order Editors.
 */

function render_status_badge(array $st, string $orderNo = '', string $productCode = ''): string {
    $status = (string) ($st['status'] ?? 'pending');
    $moNo = (string) ($st['mo_no'] ?? '');
    $staleMo = (string) ($st['stale_mo_no'] ?? '');

    if ($status === 'manual') {
        $label = $moNo !== '' ? $moNo : 'MANUAL';
        return '<span class="badge badge-manual" title="Admin manual exception override">' . h($label) . '</span>';
    }
    if ($status === 'sent_mo') {
        $url = build_url([
            'tab' => 'manufacturer',
            'q' => $moNo,
            'highlight_co' => $orderNo,
            'highlight_code' => $productCode,
        ]);
        return '<a class="badge badge-sent" style="text-decoration:none;" title="Open ' . h($moNo) . ' and highlight this order" href="' . h($url) . '">Sent (' . h($moNo) . ') ↗</a>';
    }
    if ($status === 'discrepancy') {
        return '<span class="badge badge-err" title="Item was linked to ' . h($staleMo) . ' but is missing from that Manufacturer Order">Discrepancy (' . h($staleMo) . ' missing)</span>';
    }
    return '<span class="badge badge-pending">Pending</span>';
}

function handle_exception_post(PDO $pdo, array $cfg, string $act, int $now): ?string {
    $adminUser = trim((string) ($cfg['admin_username'] ?? 'Admin')) ?: 'Admin';

    if ($act === 'quick_item_status_exception') {
        $itemId = (int) ($_POST['item_id'] ?? 0);
        $mode = trim((string) ($_POST['status_mode'] ?? 'pending'));
        $moNoVal = trim((string) ($_POST['mo_no_val'] ?? ''));
        $manualRef = trim((string) ($_POST['manual_ref'] ?? ''));
        $reason = trim((string) ($_POST['reason_note'] ?? ''));

        if ($itemId <= 0) return 'Invalid line item selected.';
        if ($reason === '') return 'An exception reason/note is required to change item status.';

        $stmt = $pdo->prepare(
            'SELECT coi.*, co.order_no, co.order_uuid
             FROM customer_order_items coi
             INNER JOIN customer_orders co ON co.id = coi.order_id
             WHERE coi.id = ? AND co.deleted_at IS NULL'
        );
        $stmt->execute([$itemId]);
        $item = $stmt->fetch();
        if (!$item) return 'Customer order item not found.';

        $newMo = '';
        if ($mode === 'mo') {
            if ($moNoVal === '') return 'Select or enter a Manufacturer Order number.';
            $newMo = $moNoVal;
        } elseif ($mode === 'manual') {
            $newMo = $manualRef !== '' ? ('MANUAL: ' . $manualRef) : 'MANUAL';
        }

        $oldMo = trim((string) ($item['compiled_mo_no'] ?? ''));
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE customer_order_items SET compiled_mo_no = ? WHERE id = ?')->execute([$newMo, $itemId]);
        $pdo->prepare('UPDATE customer_orders SET updated_by = ?, updated_at = ? WHERE id = ?')
            ->execute(['Admin (Web)', $now, (int) $item['order_id']]);

        log_exception(
            $pdo,
            'customer_order_item',
            (string) $item['order_no'],
            (string) $item['order_uuid'],
            'override_status',
            [[
                'field' => 'Item #' . $item['sl_no'] . ' (' . $item['product_code'] . ' ' . $item['weight'] . 'g) factory status',
                'before' => $oldMo !== '' ? $oldMo : 'Pending',
                'after' => $newMo !== '' ? $newMo : 'Pending',
            ]],
            $reason,
            $adminUser,
            $now
        );
        $pdo->commit();
        return 'Exception saved for ' . $item['order_no'] . ' (' . $item['product_code'] . ') — will sync to all devices.';
    }

    if ($act === 'save_customer_order_exception') {
        $uuid = trim((string) ($_POST['order_uuid'] ?? ''));
        $reason = trim((string) ($_POST['reason_note'] ?? ''));
        if ($uuid === '') return 'Missing customer order reference.';
        if ($reason === '') return 'An exception reason/note is required before saving changes.';

        $coStmt = $pdo->prepare('SELECT * FROM customer_orders WHERE order_uuid = ? AND deleted_at IS NULL');
        $coStmt->execute([$uuid]);
        $co = $coStmt->fetch();
        if (!$co) return 'Customer order not found.';
        $orderId = (int) $co['id'];

        $oldItemsStmt = $pdo->prepare('SELECT * FROM customer_order_items WHERE order_id = ? ORDER BY sl_no ASC');
        $oldItemsStmt->execute([$orderId]);
        $oldItems = $oldItemsStmt->fetchAll();

        $newCustomerName = trim((string) ($_POST['customer_name'] ?? $co['customer_name']));
        $newCustomerPhone = trim((string) ($_POST['customer_phone'] ?? $co['customer_phone']));
        $newOrderDate = trim((string) ($_POST['order_date'] ?? $co['order_date']));
        $newOrderTime = trim((string) ($_POST['order_time'] ?? $co['order_time']));
        $newCreatedBy = trim((string) ($_POST['created_by'] ?? $co['created_by']));
        $newNotes = trim((string) ($_POST['notes'] ?? $co['notes']));

        $changes = [];
        $headerFields = [
            ['customer_name', 'Customer name', (string) $co['customer_name'], $newCustomerName],
            ['customer_phone', 'Customer phone', (string) $co['customer_phone'], $newCustomerPhone],
            ['order_date', 'Order date', (string) $co['order_date'], $newOrderDate],
            ['order_time', 'Order time', (string) $co['order_time'], $newOrderTime],
            ['created_by', 'Created by', (string) $co['created_by'], $newCreatedBy],
            ['notes', 'Order notes', (string) $co['notes'], $newNotes],
        ];
        foreach ($headerFields as [$col, $label, $before, $after]) {
            if ($before !== $after) {
                $changes[] = ['field' => $label, 'before' => $before, 'after' => $after];
            }
        }

        // Parse posted line items
        $codes = $_POST['item_code'] ?? [];
        $names = $_POST['item_name'] ?? [];
        $factories = $_POST['item_factory'] ?? [];
        $weights = $_POST['item_weight'] ?? [];
        $qtys = $_POST['item_qty'] ?? [];
        $purities = $_POST['item_purity'] ?? [];
        $remarksList = $_POST['item_remarks'] ?? [];
        $images = $_POST['item_image'] ?? [];
        $statusModes = $_POST['item_status_mode'] ?? [];
        $statusMoVals = $_POST['item_status_mo'] ?? [];
        $statusManualVals = $_POST['item_status_manual'] ?? [];
        $deleteFlags = $_POST['item_delete'] ?? [];

        $newItems = [];
        $count = is_array($codes) ? count($codes) : 0;
        for ($i = 0; $i < $count; $i++) {
            if (!empty($deleteFlags[$i])) continue;
            $code = trim((string) ($codes[$i] ?? ''));
            if ($code === '') continue;
            $wt = (float) ($weights[$i] ?? 0);
            $qty = max(1, (int) ($qtys[$i] ?? 1));
            $mode = trim((string) ($statusModes[$i] ?? 'pending'));
            $moVal = trim((string) ($statusMoVals[$i] ?? ''));
            $manVal = trim((string) ($statusManualVals[$i] ?? ''));

            $compiledMo = '';
            if ($mode === 'mo' && $moVal !== '') {
                $compiledMo = $moVal;
            } elseif ($mode === 'manual') {
                $compiledMo = $manVal !== '' ? (is_manual_override($manVal) ? $manVal : 'MANUAL: ' . $manVal) : 'MANUAL';
            }

            $newItems[] = [
                'product_code' => $code,
                'product_name' => trim((string) ($names[$i] ?? '')),
                'factory' => trim((string) ($factories[$i] ?? 'Unassigned')) ?: 'Unassigned',
                'weight' => $wt,
                'quantity' => $qty,
                'purity' => trim((string) ($purities[$i] ?? '92.5%')) ?: '92.5%',
                'total_weight' => $wt * $qty,
                'image_file' => trim((string) ($images[$i] ?? '')),
                'compiled_mo_no' => $compiledMo,
                'remarks' => trim((string) ($remarksList[$i] ?? '')),
            ];
        }

        if (empty($newItems)) {
            return 'A customer order must keep at least one line item (use Delete Order to remove the entire order).';
        }

        // Diff line items summary
        $oldSummary = array_map(static function ($it): string {
            return $it['product_code'] . ' | ' . $it['factory'] . ' | ' . $it['weight'] . 'g x ' . $it['quantity'] . ' | ' . $it['purity'] . ' | ' . (($it['compiled_mo_no'] ?? '') !== '' ? $it['compiled_mo_no'] : 'Pending') . (($it['remarks'] ?? '') !== '' ? ' | ' . $it['remarks'] : '');
        }, $oldItems);
        $newSummary = array_map(static function ($it): string {
            return $it['product_code'] . ' | ' . $it['factory'] . ' | ' . $it['weight'] . 'g x ' . $it['quantity'] . ' | ' . $it['purity'] . ' | ' . ($it['compiled_mo_no'] !== '' ? $it['compiled_mo_no'] : 'Pending') . ($it['remarks'] !== '' ? ' | ' . $it['remarks'] : '');
        }, $newItems);

        $maxLen = max(count($oldSummary), count($newSummary));
        for ($i = 0; $i < $maxLen; $i++) {
            $b = $oldSummary[$i] ?? '(none)';
            $a = $newSummary[$i] ?? '(removed)';
            if ($b !== $a) {
                $changes[] = ['field' => 'Line #' . ($i + 1), 'before' => $b, 'after' => $a];
            }
        }

        $newTotalWt = 0.0;
        foreach ($newItems as $ni) {
            $newTotalWt += $ni['total_weight'];
        }
        if (abs((float) $co['total_weight'] - $newTotalWt) >= 0.01) {
            $changes[] = ['field' => 'Order total weight', 'before' => fmt_wt((float) $co['total_weight']), 'after' => fmt_wt($newTotalWt)];
        }

        if (empty($changes)) {
            return 'No fields were changed.';
        }

        $pdo->beginTransaction();
        $pdo->prepare(
            'UPDATE customer_orders
             SET customer_name = ?, customer_phone = ?, order_date = ?, order_time = ?,
                 created_by = ?, notes = ?, total_weight = ?, updated_by = ?, updated_at = ?
             WHERE id = ?'
        )->execute([
            $newCustomerName, $newCustomerPhone, $newOrderDate, $newOrderTime,
            $newCreatedBy, $newNotes, $newTotalWt, 'Admin (Web)', $now, $orderId,
        ]);

        $pdo->prepare('DELETE FROM customer_order_items WHERE order_id = ?')->execute([$orderId]);
        $ins = $pdo->prepare(
            'INSERT INTO customer_order_items
             (order_id, sl_no, product_code, product_name, factory, weight, quantity, purity, total_weight, image_file, compiled_mo_no, remarks)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $sl = 1;
        foreach ($newItems as $ni) {
            $ins->execute([
                $orderId, $sl++, $ni['product_code'], $ni['product_name'], $ni['factory'],
                $ni['weight'], $ni['quantity'], $ni['purity'], $ni['total_weight'],
                $ni['image_file'], $ni['compiled_mo_no'], $ni['remarks'],
            ]);
        }

        log_exception(
            $pdo,
            'customer_order',
            (string) $co['order_no'],
            $uuid,
            'edit_customer_order',
            $changes,
            $reason,
            $adminUser,
            $now
        );
        $pdo->commit();
        return 'Exception saved for customer order ' . $co['order_no'] . ' (' . count($changes) . ' change(s)) — will sync to all devices.';
    }

    if ($act === 'save_manufacturer_order_exception') {
        $uuid = trim((string) ($_POST['order_uuid'] ?? ''));
        $reason = trim((string) ($_POST['reason_note'] ?? ''));
        if ($uuid === '') return 'Missing manufacturer order reference.';
        if ($reason === '') return 'An exception reason/note is required before saving changes.';

        $moStmt = $pdo->prepare('SELECT * FROM manufacturer_orders WHERE order_uuid = ? AND deleted_at IS NULL');
        $moStmt->execute([$uuid]);
        $mo = $moStmt->fetch();
        if (!$mo) return 'Manufacturer order not found.';
        $orderId = (int) $mo['id'];

        $oldItemsStmt = $pdo->prepare('SELECT * FROM manufacturer_order_items WHERE order_id = ? ORDER BY sl_no ASC');
        $oldItemsStmt->execute([$orderId]);
        $oldItems = $oldItemsStmt->fetchAll();

        $newFactory = trim((string) ($_POST['factory_name'] ?? $mo['factory_name']));
        $newOrderDate = trim((string) ($_POST['order_date'] ?? $mo['order_date']));
        $newSourceDates = trim((string) ($_POST['source_dates'] ?? $mo['source_dates']));
        $newNotes = trim((string) ($_POST['notes'] ?? $mo['notes']));

        $changes = [];
        foreach ([
            ['Factory', (string) $mo['factory_name'], $newFactory],
            ['Order date', (string) $mo['order_date'], $newOrderDate],
            ['Source dates', (string) $mo['source_dates'], $newSourceDates],
            ['Notes', (string) $mo['notes'], $newNotes],
        ] as [$label, $b, $a]) {
            if ($b !== $a) $changes[] = ['field' => $label, 'before' => $b, 'after' => $a];
        }

        $codes = $_POST['item_code'] ?? [];
        $names = $_POST['item_name'] ?? [];
        $weights = $_POST['item_weight'] ?? [];
        $qtys = $_POST['item_qty'] ?? [];
        $purities = $_POST['item_purity'] ?? [];
        $srcOrders = $_POST['item_source_orders'] ?? [];
        $remarksList = $_POST['item_remarks'] ?? [];
        $images = $_POST['item_image'] ?? [];
        $deleteFlags = $_POST['item_delete'] ?? [];

        $newItems = [];
        $count = is_array($codes) ? count($codes) : 0;
        for ($i = 0; $i < $count; $i++) {
            if (!empty($deleteFlags[$i])) continue;
            $code = trim((string) ($codes[$i] ?? ''));
            if ($code === '') continue;
            $wt = (float) ($weights[$i] ?? 0);
            $qty = max(1, (int) ($qtys[$i] ?? 1));
            $newItems[] = [
                'product_code' => $code,
                'product_name' => trim((string) ($names[$i] ?? '')),
                'weight' => $wt,
                'quantity' => $qty,
                'purity' => trim((string) ($purities[$i] ?? '92.5%')) ?: '92.5%',
                'total_weight' => $wt * $qty,
                'image_file' => trim((string) ($images[$i] ?? '')),
                'source_order_nos' => trim((string) ($srcOrders[$i] ?? '')),
                'remarks' => trim((string) ($remarksList[$i] ?? '')),
            ];
        }

        if (empty($newItems)) {
            return 'A manufacturer order must keep at least one item (use Delete to remove the entire MO).';
        }

        $oldSummary = array_map(static fn($it): string => $it['product_code'] . ' | ' . $it['weight'] . 'g x ' . $it['quantity'] . ' | ' . $it['purity'] . ' | src: ' . $it['source_order_nos'], $oldItems);
        $newSummary = array_map(static fn($it): string => $it['product_code'] . ' | ' . $it['weight'] . 'g x ' . $it['quantity'] . ' | ' . $it['purity'] . ' | src: ' . $it['source_order_nos'], $newItems);
        $maxLen = max(count($oldSummary), count($newSummary));
        for ($i = 0; $i < $maxLen; $i++) {
            $b = $oldSummary[$i] ?? '(none)';
            $a = $newSummary[$i] ?? '(removed)';
            if ($b !== $a) $changes[] = ['field' => 'MO Line #' . ($i + 1), 'before' => $b, 'after' => $a];
        }

        $newTotalWt = 0.0;
        foreach ($newItems as $ni) $newTotalWt += $ni['total_weight'];
        if (abs((float) $mo['total_weight'] - $newTotalWt) >= 0.01) {
            $changes[] = ['field' => 'MO total weight', 'before' => fmt_wt((float) $mo['total_weight']), 'after' => fmt_wt($newTotalWt)];
        }

        if (empty($changes)) return 'No fields were changed.';

        $pdo->beginTransaction();
        $pdo->prepare(
            'UPDATE manufacturer_orders
             SET factory_name = ?, order_date = ?, source_dates = ?, notes = ?,
                 total_weight = ?, updated_by = ?, updated_at = ?
             WHERE id = ?'
        )->execute([$newFactory, $newOrderDate, $newSourceDates, $newNotes, $newTotalWt, 'Admin (Web)', $now, $orderId]);

        $pdo->prepare('DELETE FROM manufacturer_order_items WHERE order_id = ?')->execute([$orderId]);
        $ins = $pdo->prepare(
            'INSERT INTO manufacturer_order_items
             (order_id, sl_no, product_code, product_name, weight, quantity, purity, total_weight, image_file, source_order_nos, remarks)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $sl = 1;
        foreach ($newItems as $ni) {
            $ins->execute([
                $orderId, $sl++, $ni['product_code'], $ni['product_name'], $ni['weight'],
                $ni['quantity'], $ni['purity'], $ni['total_weight'], $ni['image_file'],
                $ni['source_order_nos'], $ni['remarks'],
            ]);
        }

        reconcile_after_mo_change($pdo, (string) $mo['order_no'], $now);

        log_exception(
            $pdo,
            'manufacturer_order',
            (string) $mo['order_no'],
            $uuid,
            'edit_manufacturer_order',
            $changes,
            $reason,
            $adminUser,
            $now
        );
        $pdo->commit();
        return 'Exception saved for manufacturer order ' . $mo['order_no'] . ' and linked customer items reconciled.';
    }

    return null;
}

/**
 * Loads and filters customer orders + line items with full verified factory status.
 */
function load_filtered_customer_orders(PDO $pdo, array $f, array $moIndex): array {
    $where = ['deleted_at IS NULL'];
    $params = [];

    if (($f['from'] ?? '') !== '') {
        $where[] = 'order_date >= ?';
        $params[] = $f['from'];
    }
    if (($f['to'] ?? '') !== '') {
        $where[] = 'order_date <= ?';
        $params[] = $f['to'];
    }
    if (($f['customer'] ?? '') !== '') {
        $where[] = 'LOWER(TRIM(customer_name)) = LOWER(?)';
        $params[] = trim((string) $f['customer']);
    }
    if (($f['employee'] ?? '') !== '') {
        if (strcasecmp((string) $f['employee'], 'Unassigned') === 0) {
            $where[] = "TRIM(created_by) = ''";
        } else {
            $where[] = 'LOWER(TRIM(created_by)) = LOWER(?)';
            $params[] = trim((string) $f['employee']);
        }
    }
    if (($f['device'] ?? '') !== '') {
        $where[] = 'LOWER(TRIM(device_code)) = LOWER(?)';
        $params[] = trim((string) $f['device']);
    }

    $orderBy = match ($f['sort'] ?? 'newest') {
        'oldest' => 'order_date ASC, order_time ASC, id ASC',
        'heaviest' => 'total_weight DESC, id DESC',
        'lightest' => 'total_weight ASC, id DESC',
        'order_no' => 'order_no ASC',
        default => 'order_date DESC, order_time DESC, id DESC',
    };

    $stmt = $pdo->prepare('SELECT * FROM customer_orders WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . $orderBy . ' LIMIT 500');
    $stmt->execute($params);
    $allOrders = $stmt->fetchAll();

    if (empty($allOrders)) {
        return [
            'orders' => [],
            'flat_items' => [],
            'summary' => ['orders' => 0, 'items' => 0, 'qty' => 0, 'total_wt' => 0.0, 'wt925' => 0.0, 'wt80' => 0.0, 'sent_wt' => 0.0, 'pending_wt' => 0.0, 'manual_wt' => 0.0, 'discrepancy_cnt' => 0],
        ];
    }

    $orderIds = array_map(static fn($r): int => (int) $r['id'], $allOrders);
    $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
    $itemStmt = $pdo->prepare("SELECT * FROM customer_order_items WHERE order_id IN ({$placeholders}) ORDER BY order_id ASC, sl_no ASC");
    $itemStmt->execute($orderIds);
    $itemsByOrder = [];
    foreach ($itemStmt->fetchAll() as $it) {
        $itemsByOrder[(int) $it['order_id']][] = $it;
    }

    $q = strtolower(trim((string) ($f['q'] ?? '')));
    $statusFilter = (string) ($f['status'] ?? 'all');
    $factoryFilter = strtolower(trim((string) ($f['factory'] ?? '')));
    $productFilter = normalize_product_code((string) ($f['product'] ?? ''));
    $purityFilter = strtolower(trim((string) ($f['purity'] ?? '')));
    $moFilter = strtolower(trim((string) ($f['mo_no'] ?? '')));
    $minWt = ($f['min_wt'] ?? '') !== '' ? (float) $f['min_wt'] : null;
    $maxWt = ($f['max_wt'] ?? '') !== '' ? (float) $f['max_wt'] : null;
    $remarksFilter = (string) ($f['remarks'] ?? 'all');
    $matchingOnly = !empty($f['matching_items']);

    $hasItemLevelFilter = ($statusFilter !== 'all' && $statusFilter !== 'fully_sent' && $statusFilter !== 'all_pending')
        || $factoryFilter !== '' || $productFilter !== '' || $purityFilter !== ''
        || $moFilter !== '' || $minWt !== null || $maxWt !== null || $remarksFilter !== 'all';

    $filteredOrders = [];
    $flatItems = [];
    $summary = ['orders' => 0, 'items' => 0, 'qty' => 0, 'total_wt' => 0.0, 'wt925' => 0.0, 'wt80' => 0.0, 'sent_wt' => 0.0, 'pending_wt' => 0.0, 'manual_wt' => 0.0, 'discrepancy_cnt' => 0];

    foreach ($allOrders as $co) {
        $rawItems = $itemsByOrder[(int) $co['id']] ?? [];
        $orderHeaderMatchesQ = $q === '' || (
            str_contains(strtolower((string) $co['order_no']), $q) ||
            str_contains(strtolower((string) $co['customer_name']), $q) ||
            str_contains(strtolower((string) $co['customer_phone']), $q) ||
            str_contains(strtolower((string) $co['created_by']), $q) ||
            str_contains(strtolower((string) $co['notes']), $q)
        );

        $enrichedItems = [];
        $matchingItems = [];
        $orderSentCount = 0;
        $orderPendingCount = 0;
        $orderDiscrepancyCount = 0;

        foreach ($rawItems as $it) {
            $st = resolve_item_factory_status((string) $co['order_no'], $it, $moIndex);
            $it['_status'] = $st;
            if ($st['is_sent']) $orderSentCount++;
            else $orderPendingCount++;
            if ($st['status'] === 'discrepancy') $orderDiscrepancyCount++;

            $enrichedItems[] = $it;

            // Check item-level criteria
            $itemMatches = true;
            if ($factoryFilter !== '' && strtolower(trim((string) $it['factory'])) !== $factoryFilter) $itemMatches = false;
            if ($productFilter !== '' && !str_contains(normalize_product_code((string) $it['product_code']), $productFilter)) $itemMatches = false;
            if ($purityFilter !== '' && !str_starts_with(strtolower(trim((string) $it['purity'])), rtrim($purityFilter, '%'))) $itemMatches = false;
            if ($moFilter !== '') {
                $moStr = strtolower($st['mo_no'] !== '' ? $st['mo_no'] : $st['stale_mo_no']);
                if (!str_contains($moStr, $moFilter)) $itemMatches = false;
            }
            if ($minWt !== null && (float) $it['total_weight'] < $minWt) $itemMatches = false;
            if ($maxWt !== null && (float) $it['total_weight'] > $maxWt) $itemMatches = false;
            if ($remarksFilter === 'yes' && trim((string) ($it['remarks'] ?? '')) === '') $itemMatches = false;
            if ($remarksFilter === 'no' && trim((string) ($it['remarks'] ?? '')) !== '') $itemMatches = false;

            if ($statusFilter === 'pending' && $st['is_sent']) $itemMatches = false;
            elseif ($statusFilter === 'sent' && !$st['is_sent']) $itemMatches = false;
            elseif ($statusFilter === 'sent_mo' && $st['status'] !== 'sent_mo') $itemMatches = false;
            elseif ($statusFilter === 'manual' && $st['status'] !== 'manual') $itemMatches = false;
            elseif ($statusFilter === 'discrepancy' && $st['status'] !== 'discrepancy') $itemMatches = false;

            if ($q !== '' && !$orderHeaderMatchesQ) {
                $itemQMatch = str_contains(strtolower((string) $it['product_code']), $q) ||
                    str_contains(strtolower((string) $it['product_name']), $q) ||
                    str_contains(strtolower((string) $it['factory']), $q) ||
                    str_contains(strtolower((string) ($it['remarks'] ?? '')), $q) ||
                    str_contains(strtolower($st['mo_no']), $q) ||
                    str_contains(strtolower($st['stale_mo_no']), $q);
                if (!$itemQMatch) $itemMatches = false;
            }

            if ($itemMatches) {
                $matchingItems[] = $it;
            }
        }

        // Order-level status filters
        if ($statusFilter === 'fully_sent' && ($orderPendingCount > 0 || empty($enrichedItems))) continue;
        if ($statusFilter === 'all_pending' && ($orderSentCount > 0 || empty($enrichedItems))) continue;
        if ($statusFilter === 'discrepancy' && $orderDiscrepancyCount === 0) continue;

        if (($hasItemLevelFilter || ($q !== '' && !$orderHeaderMatchesQ)) && empty($matchingItems)) {
            continue;
        }

        $displayItems = ($matchingOnly && ($hasItemLevelFilter || $q !== '')) ? $matchingItems : $enrichedItems;
        $co['items'] = $displayItems;
        $co['_total_items_count'] = count($enrichedItems);
        $co['_matching_items_count'] = count($matchingItems);
        $co['_pending_count'] = $orderPendingCount;
        $co['_discrepancy_count'] = $orderDiscrepancyCount;

        $filteredOrders[] = $co;
        $summary['orders']++;

        $statItems = ($hasItemLevelFilter || $matchingOnly) ? $matchingItems : $enrichedItems;
        foreach ($statItems as $it) {
            $wt = (float) $it['total_weight'];
            $summary['items']++;
            $summary['qty'] += (int) $it['quantity'];
            $summary['total_wt'] += $wt;
            if (str_starts_with((string) $it['purity'], '92.5')) $summary['wt925'] += $wt;
            elseif (str_starts_with((string) $it['purity'], '80')) $summary['wt80'] += $wt;

            $st = $it['_status'];
            if ($st['is_sent']) {
                $summary['sent_wt'] += $wt;
                if ($st['status'] === 'manual') $summary['manual_wt'] += $wt;
            } else {
                $summary['pending_wt'] += $wt;
            }
            if ($st['status'] === 'discrepancy') $summary['discrepancy_cnt']++;

            $flatItems[] = [
                'order' => $co,
                'item' => $it,
            ];
        }
    }

    return [
        'orders' => $filteredOrders,
        'flat_items' => $flatItems,
        'summary' => $summary,
    ];
}

function export_filtered_items_csv(array $flatItems, string $filenamePrefix): void {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filenamePrefix . '_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, [
        'Order No', 'Order Date', 'Order Time', 'Customer Name', 'Phone',
        'Created By', 'Last Edited By', 'Device', 'SL No', 'Code', 'Product Name',
        'Factory', 'Weight (g)', 'Qty', 'Purity', 'Total Wt (g)',
        'Factory Status', 'MO / Override Ref', 'Item Remark',
    ]);
    foreach ($flatItems as $row) {
        $co = $row['order'];
        $it = $row['item'];
        $st = $it['_status'];
        $statusLabel = match ($st['status']) {
            'sent_mo' => 'Sent to factory',
            'manual' => 'Manual exception',
            'discrepancy' => 'Discrepancy (missing from ' . $st['stale_mo_no'] . ')',
            default => 'Pending',
        };
        fputcsv($out, [
            $co['order_no'], $co['order_date'], $co['order_time'], $co['customer_name'], $co['customer_phone'],
            $co['created_by'], $co['updated_by'] ?? '', $co['device_code'], $it['sl_no'],
            $it['product_code'], $it['product_name'], $it['factory'], $it['weight'],
            $it['quantity'], $it['purity'], $it['total_weight'],
            $statusLabel, $st['mo_no'] !== '' ? $st['mo_no'] : $st['stale_mo_no'], $it['remarks'] ?? '',
        ]);
    }
    fclose($out);
    exit;
}

function render_quick_status_popover(array $it, array $allMoNos, string $returnUrl): void {
    $st = $it['_status'];
    $curMode = $st['status'] === 'manual' ? 'manual' : ($st['status'] === 'sent_mo' ? 'mo' : 'pending');
    $curMo = $st['status'] === 'sent_mo' ? $st['mo_no'] : '';
    $curManual = $st['status'] === 'manual' ? trim((string) preg_replace('/^MANUAL:?\s*/i', '', $st['mo_no'])) : '';
    ?>
    <details class="inline-exc">
      <summary class="btn-mini">Override</summary>
      <form method="post" action="<?= h($returnUrl) ?>" class="exc-pop">
        <input type="hidden" name="form_action" value="quick_item_status_exception" />
        <input type="hidden" name="item_id" value="<?= (int) $it['id'] ?>" />
        <div class="overline" style="margin-bottom:6px;">Admin status exception</div>
        <label class="mini-lbl">Status
          <select name="status_mode" class="mini-inp">
            <option value="pending" <?= $curMode === 'pending' ? 'selected' : '' ?>>Pending (Not sent)</option>
            <option value="mo" <?= $curMode === 'mo' ? 'selected' : '' ?>>Sent via MO #</option>
            <option value="manual" <?= $curMode === 'manual' ? 'selected' : '' ?>>Sent (Manual Exception)</option>
          </select>
        </label>
        <label class="mini-lbl">MO # (if Sent via MO)
          <input type="text" name="mo_no_val" list="active-mo-list" value="<?= h($curMo) ?>" placeholder="e.g. MO-0002" class="mini-inp" />
        </label>
        <label class="mini-lbl">Manual ref (if Manual Exception)
          <input type="text" name="manual_ref" value="<?= h($curManual) ?>" placeholder="e.g. Sent separately on 26 Dec" class="mini-inp" />
        </label>
        <label class="mini-lbl">Reason / Exception note (required)
          <input type="text" name="reason_note" required placeholder="Why is this being changed?" class="mini-inp" />
        </label>
        <button class="btn primary" type="submit" style="width:100%;padding:7px 10px;font-size:12px;">Save exception</button>
      </form>
    </details>
    <?php
}

function render_customer_order_editor(PDO $pdo, string $uuid, array $allFactories, array $allMoNos, string $returnUrl): void {
    $stmt = $pdo->prepare('SELECT * FROM customer_orders WHERE order_uuid = ? AND deleted_at IS NULL');
    $stmt->execute([$uuid]);
    $co = $stmt->fetch();
    if (!$co) {
        echo '<div class="order-row">Customer order not found. <a class="btn" href="' . h($returnUrl) . '">Back</a></div>';
        return;
    }
    $itemStmt = $pdo->prepare('SELECT * FROM customer_order_items WHERE order_id = ? ORDER BY sl_no ASC');
    $itemStmt->execute([(int) $co['id']]);
    $items = $itemStmt->fetchAll();
    ?>
    <div class="order-row">
      <div class="order-head" style="margin-bottom:14px;">
        <div>
          <span class="tag">ADMIN EXCEPTION EDITOR</span>
          <strong style="margin-left:8px;font-size:18px;font-family:'Cormorant Garamond',serif;">Edit Customer Order <?= h($co['order_no']) ?></strong>
          <div class="meta">All changes are logged in the Exception Log and synced to all employee phones on next sync.</div>
        </div>
        <a class="btn" href="<?= h($returnUrl) ?>">← Back</a>
      </div>

      <form method="post" action="<?= h($returnUrl) ?>">
        <input type="hidden" name="form_action" value="save_customer_order_exception" />
        <input type="hidden" name="order_uuid" value="<?= h($uuid) ?>" />

        <div class="grid-form">
          <label>Customer name<input type="text" name="customer_name" value="<?= h($co['customer_name']) ?>" required /></label>
          <label>Phone<input type="text" name="customer_phone" value="<?= h($co['customer_phone']) ?>" /></label>
          <label>Order date<input type="date" name="order_date" value="<?= h($co['order_date']) ?>" required /></label>
          <label>Order time<input type="text" name="order_time" value="<?= h($co['order_time']) ?>" placeholder="HH:MM" /></label>
          <label>Created by<input type="text" name="created_by" value="<?= h($co['created_by']) ?>" /></label>
          <label style="grid-column:1/-1;">Order notes<input type="text" name="notes" value="<?= h($co['notes']) ?>" /></label>
        </div>

        <div class="overline" style="margin:18px 0 6px;">Line items (<?= count($items) ?>)</div>
        <div style="overflow-x:auto;">
          <table id="co-edit-table">
            <thead>
              <tr>
                <th>Code</th><th>Design</th><th>Factory</th><th>Wt (g)</th><th>Qty</th>
                <th>Purity</th><th>Status Mode</th><th>MO #</th><th>Manual Ref</th><th>Remarks</th><th>Remove</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($items as $idx => $it):
                $rawMo = trim((string) ($it['compiled_mo_no'] ?? ''));
                $isMan = $rawMo !== '' && is_manual_override($rawMo);
                $mode = $isMan ? 'manual' : ($rawMo !== '' ? 'mo' : 'pending');
                $manVal = $isMan ? trim((string) preg_replace('/^MANUAL:?\s*/i', '', $rawMo)) : '';
                $moVal = (!$isMan && $rawMo !== '') ? $rawMo : '';
              ?>
                <tr>
                  <td><input type="hidden" name="item_image[]" value="<?= h((string) ($it['image_file'] ?? '')) ?>" /><input type="text" name="item_code[]" value="<?= h($it['product_code']) ?>" style="width:82px;" required /></td>
                  <td><input type="text" name="item_name[]" value="<?= h($it['product_name']) ?>" style="width:140px;" /></td>
                  <td><input type="text" name="item_factory[]" list="factory-suggestions" value="<?= h($it['factory']) ?>" style="width:96px;" /></td>
                  <td><input type="number" step="any" name="item_weight[]" value="<?= h((string) $it['weight']) ?>" style="width:76px;" required /></td>
                  <td><input type="number" min="1" name="item_qty[]" value="<?= (int) $it['quantity'] ?>" style="width:58px;" required /></td>
                  <td>
                    <select name="item_purity[]" style="width:78px;">
                      <option value="92.5%" <?= str_starts_with((string) $it['purity'], '92.5') ? 'selected' : '' ?>>92.5%</option>
                      <option value="80%" <?= str_starts_with((string) $it['purity'], '80') ? 'selected' : '' ?>>80%</option>
                    </select>
                  </td>
                  <td>
                    <select name="item_status_mode[]" style="width:110px;">
                      <option value="pending" <?= $mode === 'pending' ? 'selected' : '' ?>>Pending</option>
                      <option value="mo" <?= $mode === 'mo' ? 'selected' : '' ?>>Sent (MO)</option>
                      <option value="manual" <?= $mode === 'manual' ? 'selected' : '' ?>>Manual Exc.</option>
                    </select>
                  </td>
                  <td><input type="text" name="item_status_mo[]" list="active-mo-list" value="<?= h($moVal) ?>" placeholder="MO-0001" style="width:88px;" /></td>
                  <td><input type="text" name="item_status_manual[]" value="<?= h($manVal) ?>" placeholder="Sent ref" style="width:110px;" /></td>
                  <td><input type="text" name="item_remarks[]" value="<?= h((string) ($it['remarks'] ?? '')) ?>" style="width:120px;" /></td>
                  <td style="text-align:center;"><input type="checkbox" name="item_delete[<?= $idx ?>]" value="1" title="Remove this line" /></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <div style="margin-top:10px;">
          <button type="button" class="btn" onclick="addCoEditRow()">+ Add new line item</button>
        </div>

        <div class="exc-reason-box">
          <label style="display:block;font-weight:600;margin-bottom:6px;">Exception reason / admin note (required)</label>
          <textarea name="reason_note" required rows="2" placeholder="Explain why this order is being modified (e.g. AV63 & AV64 were missing from MO-0002, sent separately via WhatsApp on 26 Dec)..." style="width:100%;padding:10px;border:1px solid var(--hairline);border-radius:8px;font-family:inherit;font-size:13.5px;"></textarea>
          <div style="margin-top:12px;display:flex;gap:10px;align-items:center;">
            <button type="submit" class="btn primary">Save Exception &amp; Sync to Devices</button>
            <a class="btn" href="<?= h($returnUrl) ?>">Cancel</a>
          </div>
        </div>
      </form>
    </div>
    <script>
      function addCoEditRow() {
        const tb = document.querySelector('#co-edit-table tbody');
        const idx = tb.children.length;
        const tr = document.createElement('tr');
        tr.innerHTML = `
          <td><input type="hidden" name="item_image[]" value="" /><input type="text" name="item_code[]" placeholder="Code" style="width:82px;" required /></td>
          <td><input type="text" name="item_name[]" placeholder="Design" style="width:140px;" /></td>
          <td><input type="text" name="item_factory[]" list="factory-suggestions" placeholder="Factory" style="width:96px;" /></td>
          <td><input type="number" step="any" name="item_weight[]" value="0" style="width:76px;" required /></td>
          <td><input type="number" min="1" name="item_qty[]" value="1" style="width:58px;" required /></td>
          <td><select name="item_purity[]" style="width:78px;"><option value="92.5%">92.5%</option><option value="80%">80%</option></select></td>
          <td><select name="item_status_mode[]" style="width:110px;"><option value="pending">Pending</option><option value="mo">Sent (MO)</option><option value="manual">Manual Exc.</option></select></td>
          <td><input type="text" name="item_status_mo[]" list="active-mo-list" placeholder="MO-0001" style="width:88px;" /></td>
          <td><input type="text" name="item_status_manual[]" placeholder="Sent ref" style="width:110px;" /></td>
          <td><input type="text" name="item_remarks[]" placeholder="Remark" style="width:120px;" /></td>
          <td style="text-align:center;"><input type="checkbox" name="item_delete[${idx}]" value="1" /></td>
        `;
        tb.appendChild(tr);
      }
    </script>
    <?php
}

function render_manufacturer_order_editor(PDO $pdo, string $uuid, array $allFactories, string $returnUrl): void {
    $stmt = $pdo->prepare('SELECT * FROM manufacturer_orders WHERE order_uuid = ? AND deleted_at IS NULL');
    $stmt->execute([$uuid]);
    $mo = $stmt->fetch();
    if (!$mo) {
        echo '<div class="order-row">Manufacturer order not found. <a class="btn" href="' . h($returnUrl) . '">Back</a></div>';
        return;
    }
    $itemStmt = $pdo->prepare('SELECT * FROM manufacturer_order_items WHERE order_id = ? ORDER BY sl_no ASC');
    $itemStmt->execute([(int) $mo['id']]);
    $items = $itemStmt->fetchAll();
    ?>
    <div class="order-row">
      <div class="order-head" style="margin-bottom:14px;">
        <div>
          <span class="tag">ADMIN EXCEPTION EDITOR</span>
          <strong style="margin-left:8px;font-size:18px;font-family:'Cormorant Garamond',serif;">Edit Manufacturer Order <?= h($mo['order_no']) ?></strong>
          <div class="meta">Saving will also reconcile linked customer order items and sync updates to all devices.</div>
        </div>
        <a class="btn" href="<?= h($returnUrl) ?>">← Back</a>
      </div>

      <form method="post" action="<?= h($returnUrl) ?>">
        <input type="hidden" name="form_action" value="save_manufacturer_order_exception" />
        <input type="hidden" name="order_uuid" value="<?= h($uuid) ?>" />

        <div class="grid-form">
          <label>Factory name<input type="text" name="factory_name" list="factory-suggestions" value="<?= h($mo['factory_name']) ?>" required /></label>
          <label>Order date<input type="date" name="order_date" value="<?= h($mo['order_date']) ?>" required /></label>
          <label>Source dates<input type="text" name="source_dates" value="<?= h($mo['source_dates']) ?>" /></label>
          <label style="grid-column:1/-1;">Notes<input type="text" name="notes" value="<?= h($mo['notes']) ?>" /></label>
        </div>

        <div class="overline" style="margin:18px 0 6px;">Manufacturer order items (<?= count($items) ?>)</div>
        <div style="overflow-x:auto;">
          <table id="mo-edit-table">
            <thead>
              <tr><th>Code</th><th>Design</th><th>Wt (g)</th><th>Qty</th><th>Purity</th><th>Source Customer Orders</th><th>Remarks</th><th>Remove</th></tr>
            </thead>
            <tbody>
              <?php foreach ($items as $idx => $it): ?>
                <tr>
                  <td><input type="hidden" name="item_image[]" value="<?= h((string) ($it['image_file'] ?? '')) ?>" /><input type="text" name="item_code[]" value="<?= h($it['product_code']) ?>" style="width:90px;" required /></td>
                  <td><input type="text" name="item_name[]" value="<?= h($it['product_name']) ?>" style="width:160px;" /></td>
                  <td><input type="number" step="any" name="item_weight[]" value="<?= h((string) $it['weight']) ?>" style="width:82px;" required /></td>
                  <td><input type="number" min="1" name="item_qty[]" value="<?= (int) $it['quantity'] ?>" style="width:62px;" required /></td>
                  <td>
                    <select name="item_purity[]" style="width:82px;">
                      <option value="92.5%" <?= str_starts_with((string) $it['purity'], '92.5') ? 'selected' : '' ?>>92.5%</option>
                      <option value="80%" <?= str_starts_with((string) $it['purity'], '80') ? 'selected' : '' ?>>80%</option>
                    </select>
                  </td>
                  <td><input type="text" name="item_source_orders[]" value="<?= h($it['source_order_nos']) ?>" placeholder="SO-0001, SO-0003" style="width:160px;" /></td>
                  <td><input type="text" name="item_remarks[]" value="<?= h((string) ($it['remarks'] ?? '')) ?>" style="width:140px;" /></td>
                  <td style="text-align:center;"><input type="checkbox" name="item_delete[<?= $idx ?>]" value="1" /></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <div style="margin-top:10px;">
          <button type="button" class="btn" onclick="addMoEditRow()">+ Add new MO item</button>
        </div>

        <div class="exc-reason-box">
          <label style="display:block;font-weight:600;margin-bottom:6px;">Exception reason / admin note (required)</label>
          <textarea name="reason_note" required rows="2" placeholder="Explain why this manufacturer order is being modified..." style="width:100%;padding:10px;border:1px solid var(--hairline);border-radius:8px;font-family:inherit;font-size:13.5px;"></textarea>
          <div style="margin-top:12px;display:flex;gap:10px;align-items:center;">
            <button type="submit" class="btn primary">Save MO Exception &amp; Reconcile</button>
            <a class="btn" href="<?= h($returnUrl) ?>">Cancel</a>
          </div>
        </div>
      </form>
    </div>
    <script>
      function addMoEditRow() {
        const tb = document.querySelector('#mo-edit-table tbody');
        const idx = tb.children.length;
        const tr = document.createElement('tr');
        tr.innerHTML = `
          <td><input type="hidden" name="item_image[]" value="" /><input type="text" name="item_code[]" placeholder="Code" style="width:90px;" required /></td>
          <td><input type="text" name="item_name[]" placeholder="Design" style="width:160px;" /></td>
          <td><input type="number" step="any" name="item_weight[]" value="0" style="width:82px;" required /></td>
          <td><input type="number" min="1" name="item_qty[]" value="1" style="width:62px;" required /></td>
          <td><select name="item_purity[]" style="width:82px;"><option value="92.5%">92.5%</option><option value="80%">80%</option></select></td>
          <td><input type="text" name="item_source_orders[]" placeholder="SO-0003" style="width:160px;" /></td>
          <td><input type="text" name="item_remarks[]" placeholder="Remark" style="width:140px;" /></td>
          <td style="text-align:center;"><input type="checkbox" name="item_delete[${idx}]" value="1" /></td>
        `;
        tb.appendChild(tr);
      }
    </script>
    <?php
}

function render_exceptions_tab(PDO $pdo): void {
    $q = trim((string) ($_GET['q'] ?? ''));
    $etype = trim((string) ($_GET['entity_type'] ?? ''));
    $fromDate = trim((string) ($_GET['from'] ?? ''));
    $toDate = trim((string) ($_GET['to'] ?? ''));

    $where = ['1=1'];
    $params = [];
    if ($q !== '') {
        $where[] = '(entity_ref LIKE ? OR reason_note LIKE ? OR changes_json LIKE ? OR admin_user LIKE ?)';
        $like = '%' . $q . '%';
        array_push($params, $like, $like, $like, $like);
    }
    if ($etype !== '') {
        $where[] = 'entity_type = ?';
        $params[] = $etype;
    }
    if ($fromDate !== '') {
        $ts = strtotime($fromDate . ' 00:00:00');
        if ($ts !== false) { $where[] = 'created_at >= ?'; $params[] = $ts * 1000; }
    }
    if ($toDate !== '') {
        $ts = strtotime($toDate . ' 23:59:59');
        if ($ts !== false) { $where[] = 'created_at <= ?'; $params[] = ($ts * 1000) + 999; }
    }

    $stmt = $pdo->prepare('SELECT * FROM exception_logs WHERE ' . implode(' AND ', $where) . ' ORDER BY created_at DESC, id DESC LIMIT 200');
    $stmt->execute($params);
    $logs = $stmt->fetchAll();

    if (empty($logs)) {
        echo '<div class="order-row" style="color:var(--muted);">No admin exceptions recorded yet. Use "Edit / Exception" or "Override" on any order to log one.</div>';
        return;
    }
    ?>
    <table>
      <thead>
        <tr><th>Date &amp; Time</th><th>Admin</th><th>Order / Ref</th><th>Action</th><th>Changes (Before → After)</th><th>Admin Note</th></tr>
      </thead>
      <tbody>
        <?php foreach ($logs as $lg):
          $ts = (int) floor(((int) $lg['created_at']) / 1000);
          $when = $ts > 0 ? date('d M Y, h:i A', $ts) : '—';
          $diffs = json_decode((string) $lg['changes_json'], true) ?: [];
          $isMo = str_starts_with((string) $lg['entity_type'], 'manufacturer');
          $refUrl = $isMo
            ? build_url(['tab' => 'manufacturer', 'q' => $lg['entity_ref']])
            : build_url(['tab' => 'customer', 'q' => $lg['entity_ref']]);
        ?>
          <tr>
            <td style="white-space:nowrap;"><?= h($when) ?></td>
            <td><strong><?= h($lg['admin_user']) ?></strong></td>
            <td><a class="tag" style="text-decoration:none;" href="<?= h($refUrl) ?>"><?= h($lg['entity_ref']) ?></a></td>
            <td><span class="badge badge-manual"><?= h(str_replace('_', ' ', (string) $lg['action'])) ?></span></td>
            <td>
              <?php foreach ($diffs as $df): ?>
                <div style="font-size:12px;margin-bottom:3px;">
                  <strong><?= h((string) ($df['field'] ?? '')) ?>:</strong>
                  <span style="color:var(--err);text-decoration:line-through;"><?= h((string) ($df['before'] ?? '')) ?></span>
                  → <span style="color:#2D6A4F;font-weight:600;"><?= h((string) ($df['after'] ?? '')) ?></span>
                </div>
              <?php endforeach; ?>
            </td>
            <td style="max-width:260px;"><?= h($lg['reason_note']) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php
}
