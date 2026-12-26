<?php
declare(strict_types=1);

session_start();
header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet');
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/views_admin.php';
require_once __DIR__ . '/views_pages.php';
if (resolve_config_path() === null) {
    header('Location: setup.php');
    exit;
}

$cfg = load_config();
$error = '';
$flash = '';

// Handle Logout
if (isset($_GET['logout'])) {
    session_destroy();
    header('Location: index.php');
    exit;
}

// Handle Login
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form_action'] ?? '') === 'login') {
    $u = trim((string) ($_POST['username'] ?? ''));
    $p = (string) ($_POST['password'] ?? '');
    if (hash_equals((string) $cfg['admin_username'], $u) && hash_equals((string) $cfg['admin_password'], $p)) {
        $_SESSION['smj_admin'] = true;
        header('Location: index.php');
        exit;
    } else {
        $error = 'Invalid username or password.';
    }
}

$isLoggedIn = !empty($_SESSION['smj_admin']);

if (!$isLoggedIn) {
    render_login($error);
    exit;
}

$pdo = get_pdo();
ensure_schema_migrations($pdo);

function web_uploads_dir(): string {
    $outside = dirname(__DIR__) . '/mandoth_uploads/product_images';
    if (!is_dir($outside)) {
        @mkdir($outside, 0755, true);
    }
    if (is_dir($outside) && is_writable($outside)) {
        return $outside;
    }
    $fallback = __DIR__ . '/uploads/product_images';
    if (!is_dir($fallback)) {
        @mkdir($fallback, 0755, true);
    }
    return $fallback;
}

function save_uploaded_product_photo(string $code, array $file): ?string {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) return null;
    $tmp = (string) ($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) return null;
    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0 || $size > 3_000_000) return null;
    $info = @getimagesize($tmp);
    if ($info === false) return null;
    $safeCode = preg_replace('/[^A-Za-z0-9._-]/', '-', strtoupper(trim($code))) ?: 'IMG';
    $destName = $safeCode . '.jpg';
    $destPath = web_uploads_dir() . '/' . $destName;
    if (function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {
        $raw = @file_get_contents($tmp);
        $img = $raw !== false ? @imagecreatefromstring($raw) : false;
        if ($img !== false) {
            @imagejpeg($img, $destPath, 86);
            @imagedestroy($img);
            return $destName;
        }
    }
    if (@move_uploaded_file($tmp, $destPath)) {
        return $destName;
    }
    return null;
}

// Serve authenticated product thumbnails for the web admin panel
if (isset($_GET['product_img'])) {
    $fname = basename(trim((string) $_GET['product_img']));
    if ($fname !== '' && preg_match('/^[A-Za-z0-9._-]+$/', $fname)) {
        $path = web_uploads_dir() . '/' . $fname;
        if (file_exists($path)) {
            header('Content-Type: image/jpeg');
            header('Content-Length: ' . filesize($path));
            readfile($path);
            exit;
        }
    }
    http_response_code(404);
    exit;
}

$tab = $_GET['tab'] ?? 'customer';
$search = trim((string) ($_GET['q'] ?? ''));
$fromDate = trim((string) ($_GET['from'] ?? ''));
$toDate = trim((string) ($_GET['to'] ?? ''));

// Handle Management POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = $_POST['form_action'] ?? '';
    $now = now_ms();
    if ($act === 'delete_customer_order') {
        $uuid = trim((string) ($_POST['order_uuid'] ?? ''));
        if ($uuid !== '') {
            $pdo->beginTransaction();
            $pdo->prepare('DELETE coi FROM customer_order_items coi INNER JOIN customer_orders co ON co.id = coi.order_id WHERE co.order_uuid = ?')->execute([$uuid]);
            $pdo->prepare('UPDATE customer_orders SET deleted_at = ?, updated_at = ? WHERE order_uuid = ?')->execute([$now, $now, $uuid]);
            $pdo->commit();
            $flash = 'Customer order deleted (will sync deletion to employee devices).';
        }
    } elseif ($act === 'delete_manufacturer_order') {
        $uuid = trim((string) ($_POST['order_uuid'] ?? ''));
        if ($uuid !== '') {
            $pdo->beginTransaction();
            $moNoStmt = $pdo->prepare('SELECT order_no FROM manufacturer_orders WHERE order_uuid = ?');
            $moNoStmt->execute([$uuid]);
            $moNo = (string) ($moNoStmt->fetchColumn() ?: '');
            $pdo->prepare('DELETE moi FROM manufacturer_order_items moi INNER JOIN manufacturer_orders mo ON mo.id = moi.order_id WHERE mo.order_uuid = ?')->execute([$uuid]);
            $pdo->prepare('UPDATE manufacturer_orders SET deleted_at = ?, updated_at = ? WHERE order_uuid = ?')->execute([$now, $now, $uuid]);
            if ($moNo !== '') {
                reconcile_after_mo_change($pdo, $moNo, $now);
            }
            $pdo->commit();
            $flash = 'Manufacturer order deleted (linked customer items reconciled and synced).';
        }
    } elseif (($excFlash = handle_exception_post($pdo, $cfg, $act, $now)) !== null) {
        $flash = $excFlash;
    } elseif ($act === 'save_product') {
        $code = trim((string) ($_POST['code'] ?? ''));
        $name = trim((string) ($_POST['name'] ?? ''));
        $factory = trim((string) ($_POST['factory'] ?? 'Unassigned')) ?: 'Unassigned';
        $weightsRaw = trim((string) ($_POST['weights'] ?? ''));
        $weights = [];
        foreach (preg_split('/[\s,;]+/', $weightsRaw) ?: [] as $tok) {
            $v = (float) trim($tok);
            if ($v > 0) $weights[] = $v;
        }
        $weights = array_values(array_unique($weights));
        sort($weights, SORT_NUMERIC);
        if ($code === '' || $name === '') {
            $flash = 'Product code and design name are required.';
        } else {
            $existingStmt = $pdo->prepare('SELECT image_file FROM products WHERE code = ?');
            $existingStmt->execute([$code]);
            $existingImg = (string) ($existingStmt->fetchColumn() ?: '');
            $uploadedImg = isset($_FILES['photo']) ? save_uploaded_product_photo($code, $_FILES['photo']) : null;
            $finalImg = $uploadedImg ?: $existingImg;
            $pdo->prepare(
                'INSERT INTO products (code, name, factory, weights_json, image_file, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    name = VALUES(name),
                    factory = VALUES(factory),
                    weights_json = VALUES(weights_json),
                    image_file = IF(VALUES(image_file) != "", VALUES(image_file), image_file),
                    updated_at = VALUES(updated_at)'
            )->execute([$code, $name, $factory, json_encode($weights), $finalImg, $now]);
            $flash = "Saved design '{$code}' ({$name}) — will sync to employee apps.";
        }
    } elseif ($act === 'add_weight') {
        $code = trim((string) ($_POST['code'] ?? ''));
        $newWt = (float) ($_POST['weight'] ?? 0);
        if ($code !== '' && $newWt > 0) {
            $stmt = $pdo->prepare('SELECT weights_json FROM products WHERE code = ?');
            $stmt->execute([$code]);
            $row = $stmt->fetch();
            if ($row) {
                $weights = json_decode((string) $row['weights_json'], true) ?: [];
                if (!in_array($newWt, $weights, true)) {
                    $weights[] = $newWt;
                    sort($weights, SORT_NUMERIC);
                }
                $pdo->prepare('UPDATE products SET weights_json = ?, updated_at = ? WHERE code = ?')
                    ->execute([json_encode(array_values($weights)), $now, $code]);
                $flash = "Added {$newWt} g to {$code} (will sync to employee apps).";
            }
        }
    } elseif ($act === 'create_user') {
        $uname = strtolower(trim((string) ($_POST['new_username'] ?? '')));
        $dname = trim((string) ($_POST['display_name'] ?? '')) ?: $uname;
        $pass = (string) ($_POST['new_password'] ?? '');
        $role = strtoupper(trim((string) ($_POST['role'] ?? 'EMPLOYEE'))) === 'ADMIN' ? 'ADMIN' : 'EMPLOYEE';
        $dev = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) ($_POST['device_code'] ?? '')));
        $cCust = ($role === 'ADMIN' || !empty($_POST['can_customer_order'])) ? 1 : 0;
        $cMfg = ($role === 'ADMIN' || !empty($_POST['can_manufacturer_order'])) ? 1 : 0;
        $cLogs = ($role === 'ADMIN' || !empty($_POST['can_order_logs'])) ? 1 : 0;
        $cEst = ($role === 'ADMIN' || !empty($_POST['can_customer_estimate'])) ? 1 : 0;
        $cCat = ($role === 'ADMIN' || !empty($_POST['can_edit_catalog'])) ? 1 : 0;
        if ($uname !== '' && strlen($pass) >= 4) {
            $hash = hash('sha256', 'SMJ_AUTH_V1:' . $uname . ':' . $pass);
            $pdo->prepare(
                'INSERT INTO users (username, display_name, role, password_hash, password_version, can_customer_order, can_manufacturer_order, can_order_logs, can_customer_estimate, can_edit_catalog, device_code, updated_at, deleted_at)
                 VALUES (?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?, NULL)
                 ON DUPLICATE KEY UPDATE
                    display_name = VALUES(display_name), role = VALUES(role), password_hash = VALUES(password_hash),
                    password_version = password_version + 1, can_customer_order = VALUES(can_customer_order),
                    can_manufacturer_order = VALUES(can_manufacturer_order), can_order_logs = VALUES(can_order_logs),
                    can_customer_estimate = VALUES(can_customer_estimate), can_edit_catalog = VALUES(can_edit_catalog),
                    device_code = VALUES(device_code), updated_at = VALUES(updated_at), deleted_at = NULL'
            )->execute([$uname, $dname, $role, $hash, $cCust, $cMfg, $cLogs, $cEst, $cCat, $dev, $now]);
            $flash = "Saved login '{$uname}' ({$role}).";
        } else {
            $flash = 'Username is required and password must be at least 4 characters.';
        }
    } elseif ($act === 'update_user_permissions') {
        $uname = strtolower(trim((string) ($_POST['username'] ?? '')));
        if ($uname !== '') {
            $cCust = !empty($_POST['can_customer_order']) ? 1 : 0;
            $cMfg = !empty($_POST['can_manufacturer_order']) ? 1 : 0;
            $cLogs = !empty($_POST['can_order_logs']) ? 1 : 0;
            $cEst = !empty($_POST['can_customer_estimate']) ? 1 : 0;
            $cCat = !empty($_POST['can_edit_catalog']) ? 1 : 0;
            $pdo->prepare(
                'UPDATE users SET can_customer_order = ?, can_manufacturer_order = ?, can_order_logs = ?, can_customer_estimate = ?, can_edit_catalog = ?, updated_at = ? WHERE username = ?'
            )->execute([$cCust, $cMfg, $cLogs, $cEst, $cCat, $now, $uname]);
            $flash = "Updated permissions for '{$uname}'.";
        }
    } elseif ($act === 'change_user_password') {
        $uname = strtolower(trim((string) ($_POST['username'] ?? '')));
        $pass = (string) ($_POST['new_password'] ?? '');
        if ($uname !== '' && strlen($pass) >= 4) {
            $hash = hash('sha256', 'SMJ_AUTH_V1:' . $uname . ':' . $pass);
            $pdo->prepare('UPDATE users SET password_hash = ?, password_version = password_version + 1, updated_at = ? WHERE username = ?')
                ->execute([$hash, $now, $uname]);
            $flash = "Password updated for '{$uname}'. Existing app sessions will be signed out on next sync.";
        }
    } elseif ($act === 'delete_user') {
        $uname = strtolower(trim((string) ($_POST['username'] ?? '')));
        if ($uname !== '' && $uname !== 'admin') {
            $pdo->prepare('UPDATE users SET deleted_at = ?, updated_at = ? WHERE username = ?')->execute([$now, $now, $uname]);
            $flash = "Deleted login '{$uname}'.";
        }
    }
}

// Handle CSV Export
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="SriMandoth_CustomerOrders_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Order No', 'Order Date', 'Order Time', 'Customer Name', 'Phone', 'Created By', 'Last Edited By', 'Device', 'SL No', 'Code', 'Product Name', 'Factory', 'Weight (g)', 'Qty', 'Purity', 'Total Wt (g)', 'Item Remark']);
    $sql = 'SELECT co.*, coi.sl_no, coi.product_code, coi.product_name, coi.factory, coi.weight, coi.quantity, coi.purity, coi.total_weight AS item_total, coi.remarks AS item_remarks
            FROM customer_orders co
            LEFT JOIN customer_order_items coi ON coi.order_id = co.id
            WHERE co.deleted_at IS NULL
            ORDER BY co.order_date DESC, co.order_time DESC, coi.sl_no ASC';
    foreach ($pdo->query($sql) as $r) {
        fputcsv($out, [
            $r['order_no'], $r['order_date'], $r['order_time'], $r['customer_name'], $r['customer_phone'],
            $r['created_by'], $r['updated_by'] ?? '', $r['device_code'], $r['sl_no'], $r['product_code'], $r['product_name'],
            $r['factory'], $r['weight'], $r['quantity'], $r['purity'], $r['item_total'], $r['item_remarks'] ?? '',
        ]);
    }
    fclose($out);
    exit;
}

// Summary stats
$today = date('Y-m-d');
$todayStmt = $pdo->prepare('SELECT COUNT(*) AS cnt, COALESCE(SUM(total_weight), 0) AS wt FROM customer_orders WHERE deleted_at IS NULL AND order_date = ?');
$todayStmt->execute([$today]);
$todayStats = $todayStmt->fetch();

$totalCo = (int) $pdo->query('SELECT COUNT(*) FROM customer_orders WHERE deleted_at IS NULL')->fetchColumn();
$totalMo = (int) $pdo->query('SELECT COUNT(*) FROM manufacturer_orders WHERE deleted_at IS NULL')->fetchColumn();
$totalProd = (int) $pdo->query('SELECT COUNT(*) FROM products')->fetchColumn();
$totalUsers = (int) $pdo->query('SELECT COUNT(*) FROM users WHERE deleted_at IS NULL')->fetchColumn();
$totalSyncLogs = (int) $pdo->query('SELECT COUNT(*) FROM sync_logs')->fetchColumn();
$totalExceptions = (int) $pdo->query('SELECT COUNT(*) FROM exception_logs')->fetchColumn();

// Active MO index for verified factory status & discrepancy checks
$moIndex = build_active_mo_index($pdo);

// Load filter dropdown options
$allFactories = $pdo->query(
    'SELECT DISTINCT factory FROM (
        SELECT factory FROM products WHERE factory != ""
        UNION
        SELECT factory FROM customer_order_items WHERE factory != ""
        UNION
        SELECT factory_name AS factory FROM manufacturer_orders WHERE deleted_at IS NULL AND factory_name != ""
    ) f ORDER BY factory ASC'
)->fetchAll(PDO::FETCH_COLUMN);
$allCustomers = $pdo->query('SELECT DISTINCT TRIM(customer_name) AS c FROM customer_orders WHERE deleted_at IS NULL AND TRIM(customer_name) != "" ORDER BY c ASC')->fetchAll(PDO::FETCH_COLUMN);
$allEmployees = $pdo->query("SELECT DISTINCT IF(TRIM(created_by) = '', 'Unassigned', TRIM(created_by)) AS e FROM customer_orders WHERE deleted_at IS NULL ORDER BY e ASC")->fetchAll(PDO::FETCH_COLUMN);
$allDevices = $pdo->query('SELECT DISTINCT TRIM(device_code) AS d FROM customer_orders WHERE deleted_at IS NULL AND TRIM(device_code) != "" ORDER BY d ASC')->fetchAll(PDO::FETCH_COLUMN);
$allMoNos = $pdo->query('SELECT DISTINCT order_no FROM manufacturer_orders WHERE deleted_at IS NULL AND order_no != "" ORDER BY order_no DESC')->fetchAll(PDO::FETCH_COLUMN);

$filterOptions = [
    'factories' => $allFactories,
    'customers' => $allCustomers,
    'employees' => $allEmployees,
    'devices' => $allDevices,
    'mo_nos' => $allMoNos,
];

$editCoUuid = trim((string) ($_GET['edit_co'] ?? ''));
$editMoUuid = trim((string) ($_GET['edit_mo'] ?? ''));
$returnUrl = trim((string) ($_GET['return_url'] ?? ''));
if ($returnUrl === '' || !str_starts_with($returnUrl, '?')) {
    $returnUrl = '?tab=' . urlencode($tab);
}

// Load tab data
$customerOrdersData = ['orders' => [], 'flat_items' => [], 'summary' => []];
$customerFilters = [];
$customerActivePreset = '';
$customerViewMode = 'grouped';
$manufacturerOrders = [];
$moActivePreset = '';
$products = [];
$usersList = [];
$syncLogs = [];
$reportActivePreset = '';
$reportData = [
    'kpi' => ['orders' => 0, 'weight' => 0.0, 'wt925' => 0.0, 'wt80' => 0.0, 'sentWt' => 0.0, 'pendingWt' => 0.0, 'manualWt' => 0.0, 'discrepancyCnt' => 0, 'customers' => 0],
    'topDesigns' => [],
    'factoryWorkload' => [],
    'topCustomers' => [],
    'employeeSummary' => [],
];

if ($editCoUuid === '' && $editMoUuid === '') {
    if ($tab === 'customer') {
        $preset = trim((string) ($_GET['preset'] ?? ''));
        [$fromDate, $toDate, $customerActivePreset] = compute_preset_dates($preset, $fromDate, $toDate);
        $customerFilters = [
            'q' => $search,
            'from' => $fromDate,
            'to' => $toDate,
            'status' => trim((string) ($_GET['status'] ?? 'all')) ?: 'all',
            'factory' => trim((string) ($_GET['factory'] ?? '')),
            'customer' => trim((string) ($_GET['customer'] ?? '')),
            'product' => trim((string) ($_GET['product'] ?? '')),
            'purity' => trim((string) ($_GET['purity'] ?? '')),
            'employee' => trim((string) ($_GET['employee'] ?? '')),
            'device' => trim((string) ($_GET['device'] ?? '')),
            'mo_no' => trim((string) ($_GET['mo_no'] ?? '')),
            'min_wt' => trim((string) ($_GET['min_wt'] ?? '')),
            'max_wt' => trim((string) ($_GET['max_wt'] ?? '')),
            'remarks' => trim((string) ($_GET['remarks'] ?? 'all')) ?: 'all',
            'sort' => trim((string) ($_GET['sort'] ?? 'newest')) ?: 'newest',
            'matching_items' => !empty($_GET['matching_items']) ? 1 : 0,
        ];
        $customerViewMode = ($_GET['view'] ?? 'grouped') === 'flat' ? 'flat' : 'grouped';
        $customerOrdersData = load_filtered_customer_orders($pdo, $customerFilters, $moIndex);
        if (($_GET['export'] ?? '') === 'filtered_csv') {
            export_filtered_items_csv($customerOrdersData['flat_items'], 'SriMandoth_FilteredOrders');
        }
    } elseif ($tab === 'manufacturer') {
        $preset = trim((string) ($_GET['preset'] ?? ''));
        [$fromDate, $toDate, $moActivePreset] = compute_preset_dates($preset, $fromDate, $toDate);
        $moFactory = trim((string) ($_GET['factory'] ?? ''));
        $moEmployee = trim((string) ($_GET['employee'] ?? ''));
        $moProduct = normalize_product_code((string) ($_GET['product'] ?? ''));
        $moPurity = strtolower(trim((string) ($_GET['purity'] ?? '')));
        $moSourceCo = strtolower(trim((string) ($_GET['source_order'] ?? '')));
        $moMinWt = trim((string) ($_GET['min_wt'] ?? ''));
        $moMaxWt = trim((string) ($_GET['max_wt'] ?? ''));
        $moRemarks = trim((string) ($_GET['remarks'] ?? 'all')) ?: 'all';
        $moSort = trim((string) ($_GET['sort'] ?? 'newest')) ?: 'newest';

        $where = ['deleted_at IS NULL'];
        $params = [];
        if ($fromDate !== '') { $where[] = 'order_date >= ?'; $params[] = $fromDate; }
        if ($toDate !== '') { $where[] = 'order_date <= ?'; $params[] = $toDate; }
        if ($moFactory !== '') { $where[] = 'LOWER(TRIM(factory_name)) = LOWER(?)'; $params[] = $moFactory; }
        if ($moEmployee !== '') { $where[] = 'LOWER(TRIM(created_by)) = LOWER(?)'; $params[] = $moEmployee; }
        $orderBy = match ($moSort) {
            'oldest' => 'order_date ASC, id ASC',
            'heaviest' => 'total_weight DESC, id DESC',
            'lightest' => 'total_weight ASC, id DESC',
            'order_no' => 'order_no ASC',
            default => 'order_date DESC, id DESC',
        };
        $stmt = $pdo->prepare('SELECT * FROM manufacturer_orders WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . $orderBy . ' LIMIT 300');
        $stmt->execute($params);
        $rawMos = $stmt->fetchAll();

        $itemStmt = $pdo->prepare('SELECT * FROM manufacturer_order_items WHERE order_id = ? ORDER BY sl_no ASC');
        $qLow = strtolower($search);
        foreach ($rawMos as $mo) {
            $itemStmt->execute([(int) $mo['id']]);
            $moItems = $itemStmt->fetchAll();
            $headerMatchesQ = $qLow === '' || str_contains(strtolower((string) $mo['order_no']), $qLow)
                || str_contains(strtolower((string) $mo['factory_name']), $qLow)
                || str_contains(strtolower((string) $mo['created_by']), $qLow)
                || str_contains(strtolower((string) $mo['notes']), $qLow);

            $hasItemFilter = $moProduct !== '' || $moPurity !== '' || $moSourceCo !== '' || $moMinWt !== '' || $moMaxWt !== '' || $moRemarks !== 'all' || ($qLow !== '' && !$headerMatchesQ);
            $matchedItems = [];
            foreach ($moItems as $it) {
                $ok = true;
                if ($moProduct !== '' && !str_contains(normalize_product_code((string) $it['product_code']), $moProduct)) $ok = false;
                if ($moPurity !== '' && !str_starts_with(strtolower((string) $it['purity']), rtrim($moPurity, '%'))) $ok = false;
                if ($moSourceCo !== '' && !str_contains(strtolower((string) $it['source_order_nos']), $moSourceCo)) $ok = false;
                if ($moMinWt !== '' && (float) $it['total_weight'] < (float) $moMinWt) $ok = false;
                if ($moMaxWt !== '' && (float) $it['total_weight'] > (float) $moMaxWt) $ok = false;
                if ($moRemarks === 'yes' && trim((string) ($it['remarks'] ?? '')) === '') $ok = false;
                if ($moRemarks === 'no' && trim((string) ($it['remarks'] ?? '')) !== '') $ok = false;
                if ($qLow !== '' && !$headerMatchesQ) {
                    $iq = str_contains(strtolower((string) $it['product_code']), $qLow)
                        || str_contains(strtolower((string) $it['product_name']), $qLow)
                        || str_contains(strtolower((string) $it['source_order_nos']), $qLow)
                        || str_contains(strtolower((string) ($it['remarks'] ?? '')), $qLow);
                    if (!$iq) $ok = false;
                }
                if ($ok) $matchedItems[] = $it;
            }
            if ($hasItemFilter && empty($matchedItems)) continue;
            $mo['items'] = $moItems;
            $manufacturerOrders[] = $mo;
        }
    } elseif ($tab === 'users') {
        $usersList = $pdo->query('SELECT * FROM users WHERE deleted_at IS NULL ORDER BY role ASC, username ASC')->fetchAll();
    } elseif ($tab === 'sync_logs') {
        $syncLogs = $pdo->query('SELECT * FROM sync_logs ORDER BY id DESC LIMIT 50')->fetchAll();
    } elseif ($tab === 'reports') {
        $preset = trim((string) ($_GET['preset'] ?? ''));
        [$fromDate, $toDate, $reportActivePreset] = compute_preset_dates($preset, $fromDate, $toDate);
        $repData = load_filtered_customer_orders($pdo, ['from' => $fromDate, 'to' => $toDate], $moIndex);

        $custSet = [];
        $designMap = [];
        $facMap = [];
        $custMap = [];
        $empMap = [];

        foreach ($repData['orders'] as $co) {
            $cname = trim((string) $co['customer_name']);
            $ck = strtolower($cname);
            if ($ck !== '') {
                $custSet[$ck] = true;
                if (!isset($custMap[$ck])) {
                    $custMap[$ck] = ['customer_name' => $cname, 'customer_phone' => (string) $co['customer_phone'], 'order_cnt' => 0, 'total_wt' => 0.0, 'last_date' => ''];
                }
                $custMap[$ck]['order_cnt']++;
                $custMap[$ck]['total_wt'] += (float) $co['total_weight'];
                if ((string) $co['order_date'] > $custMap[$ck]['last_date']) $custMap[$ck]['last_date'] = (string) $co['order_date'];
            }

            $emp = trim((string) $co['created_by']) ?: 'Unassigned';
            $ek = strtolower($emp);
            if (!isset($empMap[$ek])) {
                $empMap[$ek] = ['employee' => $emp, 'order_cnt' => 0, 'total_wt' => 0.0];
            }
            $empMap[$ek]['order_cnt']++;
            $empMap[$ek]['total_wt'] += (float) $co['total_weight'];

            foreach ($co['items'] as $it) {
                $wt = (float) $it['total_weight'];
                $qty = (int) $it['quantity'];
                $st = $it['_status'];

                $dk = normalize_product_code((string) $it['product_code']) ?: strtoupper((string) $it['product_code']);
                if (!isset($designMap[$dk])) {
                    $designMap[$dk] = ['product_code' => (string) $it['product_code'], 'product_name' => (string) $it['product_name'], 'factory' => (string) $it['factory'], 'total_qty' => 0, 'total_wt' => 0.0, 'orders' => []];
                }
                $designMap[$dk]['total_qty'] += $qty;
                $designMap[$dk]['total_wt'] += $wt;
                $designMap[$dk]['orders'][$co['order_no']] = true;

                $fac = trim((string) $it['factory']) ?: 'Unassigned';
                $fk = strtolower($fac);
                if (!isset($facMap[$fk])) {
                    $facMap[$fk] = ['factory' => $fac, 'orders' => [], 'total_qty' => 0, 'total_wt' => 0.0, 'sent_wt' => 0.0, 'pending_wt' => 0.0, 'disc_cnt' => 0];
                }
                $facMap[$fk]['orders'][$co['order_no']] = true;
                $facMap[$fk]['total_qty'] += $qty;
                $facMap[$fk]['total_wt'] += $wt;
                if ($st['is_sent']) $facMap[$fk]['sent_wt'] += $wt;
                else $facMap[$fk]['pending_wt'] += $wt;
                if ($st['status'] === 'discrepancy') $facMap[$fk]['disc_cnt']++;
            }
        }

        usort($designMap, static fn($a, $b): int => $b['total_wt'] <=> $a['total_wt']);
        foreach ($designMap as &$dm) $dm['order_cnt'] = count($dm['orders']);
        unset($dm);

        usort($facMap, static fn($a, $b): int => $b['total_wt'] <=> $a['total_wt']);
        foreach ($facMap as &$fm) $fm['order_cnt'] = count($fm['orders']);
        unset($fm);

        usort($custMap, static fn($a, $b): int => $b['total_wt'] <=> $a['total_wt']);
        usort($empMap, static fn($a, $b): int => $b['total_wt'] <=> $a['total_wt']);
        foreach ($empMap as &$em) $em['avg_wt'] = $em['order_cnt'] > 0 ? ($em['total_wt'] / $em['order_cnt']) : 0.0;
        unset($em);

        $s = $repData['summary'];
        $reportData = [
            'kpi' => [
                'orders' => $s['orders'],
                'weight' => $s['total_wt'],
                'customers' => count($custSet),
                'wt925' => $s['wt925'],
                'wt80' => $s['wt80'],
                'sentWt' => $s['sent_wt'],
                'pendingWt' => $s['pending_wt'],
                'manualWt' => $s['manual_wt'],
                'discrepancyCnt' => $s['discrepancy_cnt'],
            ],
            'topDesigns' => array_slice($designMap, 0, 25),
            'factoryWorkload' => $facMap,
            'topCustomers' => array_slice($custMap, 0, 25),
            'employeeSummary' => $empMap,
        ];
    } elseif ($tab === 'products') {
        $params = [];
        $sql = 'SELECT * FROM products';
        if ($search !== '') {
            $sql .= ' WHERE code LIKE ? OR name LIKE ? OR factory LIKE ?';
            $like = '%' . $search . '%';
            $params = [$like, $like, $like];
        }
        $sql .= ' ORDER BY code ASC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $products = $stmt->fetchAll();
    }
}

function h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

function fmt_wt(float $wt): string {
    $r = round($wt, 2);
    return (abs($r - round($r)) < 0.001 ? (string) (int) round($r) : number_format($r, 2)) . ' g';
}

function render_login(string $error): void {
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<meta name="robots" content="noindex, nofollow, noarchive, nosnippet" />
<title>Sri Mandoth Jewellers — Management Sign In</title>
<link rel="preconnect" href="https://fonts.googleapis.com" />
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@600;700&family=Plus+Jakarta+Sans:wght@400;500;600&display=swap" rel="stylesheet" />
<style>
  body { margin:0; font-family:'Plus Jakarta Sans', sans-serif; background:#F7F4EE; color:#1C1917; min-height:100vh; display:flex; align-items:center; justify-content:center; padding:24px; }
  .panel { width:100%; max-width:380px; background:#FFFDF9; border:1px solid #E2DACB; border-radius:12px; padding:32px; }
  .logo { display:block; height:64px; margin:0 auto 12px; object-fit:contain; }
  h1 { font-family:'Cormorant Garamond', serif; font-size:26px; margin:0 0 6px; text-align:center; }
  p.sub { color:#6B655D; font-size:13px; text-align:center; margin:0 0 24px; }
  label { display:block; font-size:12px; font-weight:600; color:#6B655D; margin:14px 0 6px; text-transform:uppercase; letter-spacing:0.08em; }
  input { width:100%; box-sizing:border-box; padding:11px 12px; border:1px solid #E2DACB; border-radius:8px; background:#FFFDF9; font-size:14px; font-family:inherit; }
  button { width:100%; margin-top:20px; padding:12px; border:none; border-radius:8px; background:#1C1917; color:#FFFDF9; font-weight:600; font-size:14px; cursor:pointer; }
  button:hover { background:#2A2521; }
  .err { background:#FCEEEB; color:#A63A2B; border:1px solid #A63A2B33; padding:10px 12px; border-radius:8px; font-size:13px; margin-bottom:14px; }
</style>
</head>
<body>
  <form class="panel" method="post">
    <input type="hidden" name="form_action" value="login" />
    <?php if (file_exists(__DIR__ . '/logo.png')): ?>
      <img src="logo.png" alt="Sri Mandoth Jewellers" class="logo" />
    <?php endif; ?>
    <h1>Management ledger</h1>
    <p class="sub">Sign in to view synced customer and factory orders.</p>
    <?php if ($error !== ''): ?><div class="err"><?= h($error) ?></div><?php endif; ?>
    <label for="username">Username</label>
    <input id="username" name="username" required autofocus />
    <label for="password">Password</label>
    <input id="password" name="password" type="password" required />
    <button type="submit">Sign in</button>
  </form>
</body>
</html>
    <?php
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<meta name="robots" content="noindex, nofollow, noarchive, nosnippet" />
<title>Sri Mandoth Jewellers — Order Management</title>
<link rel="preconnect" href="https://fonts.googleapis.com" />
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@600;700&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet" />
<style>
  :root { --canvas:#F7F4EE; --linen:#EFEAE0; --paper:#FFFDF9; --hairline:#E2DACB; --ink:#1C1917; --muted:#6B655D; --gold:#8F6B29; --gold-wash:#F3EAD8; --err:#A63A2B; }
  * { box-sizing:border-box; }
  body { margin:0; font-family:'Plus Jakarta Sans', sans-serif; background:var(--canvas); color:var(--ink); font-variant-numeric:tabular-nums; }
  header { background:var(--paper); border-bottom:1px solid var(--hairline); padding:14px 24px; display:flex; align-items:center; justify-content:space-between; gap:16px; flex-wrap:wrap; }
  .brand { display:flex; align-items:center; gap:14px; }
  .brand img { height:44px; object-fit:contain; }
  .brand h1 { font-family:'Cormorant Garamond', serif; font-size:24px; margin:0; font-weight:600; }
  .wrap { max-width:1180px; margin:0 auto; padding:24px 20px 48px; }
  .summary { display:flex; justify-content:space-between; align-items:flex-end; flex-wrap:wrap; gap:16px; background:var(--paper); border:1px solid var(--hairline); border-radius:12px; padding:18px 22px; margin-bottom:22px; }
  .summary .big { font-family:'Cormorant Garamond', serif; font-size:32px; font-weight:600; line-height:1.1; }
  .overline { font-size:11px; font-weight:600; text-transform:uppercase; letter-spacing:0.1em; color:var(--muted); }
  .tabs { display:flex; gap:8px; margin-bottom:18px; flex-wrap:wrap; }
  .tab { text-decoration:none; padding:9px 16px; border-radius:8px; border:1px solid var(--hairline); background:var(--paper); color:var(--ink); font-size:13.5px; font-weight:600; }
  .tab.active { background:var(--ink); color:var(--paper); border-color:var(--ink); }
  .toolbar { display:flex; gap:10px; flex-wrap:wrap; align-items:center; margin-bottom:16px; }
  input[type=text], input[type=date], input[type=number], select { padding:8px 11px; border:1px solid var(--hairline); border-radius:8px; background:var(--paper); font-family:inherit; font-size:13px; color:var(--ink); }
  .btn { padding:9px 14px; border-radius:8px; border:1px solid var(--hairline); background:var(--paper); color:var(--ink); font-size:13px; font-weight:600; cursor:pointer; text-decoration:none; display:inline-block; }
  .btn.primary { background:var(--ink); color:var(--paper); border-color:var(--ink); }
  .btn.danger { color:var(--err); }
  .btn-mini { padding:4px 9px; border-radius:6px; border:1px solid var(--hairline); background:var(--paper); color:var(--ink); font-size:11.5px; font-weight:600; cursor:pointer; text-decoration:none; display:inline-block; list-style:none; }
  .btn-mini:hover { background:var(--linen); }
  .flash { background:var(--gold-wash); border:1px solid #8F6B2944; color:var(--ink); padding:11px 14px; border-radius:8px; margin-bottom:16px; font-size:13.5px; }
  .ledger { background:var(--paper); border:1px solid var(--hairline); border-radius:12px; overflow:visible; }
  .order-row { border-bottom:1px solid var(--hairline); padding:14px 18px; }
  .order-row:last-child { border-bottom:none; }
  .order-head { display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; }
  .tag { display:inline-block; background:var(--gold-wash); color:var(--gold); border:1px solid #8F6B2944; padding:2px 8px; border-radius:4px; font-size:12px; font-weight:600; }
  .meta { font-size:12.5px; color:var(--muted); margin-top:4px; }
  .badge { display:inline-block; padding:2px 8px; border-radius:4px; font-size:11.5px; font-weight:600; white-space:nowrap; }
  .badge-sent { background:#E8F4EC; color:#2D6A4F; border:1px solid #2D6A4F33; }
  .badge-pending { background:var(--gold-wash); color:var(--gold); border:1px solid #8F6B2933; }
  .badge-manual { background:#E6F0FA; color:#1E5288; border:1px solid #1E528833; }
  .badge-err { background:#FCEEEB; color:var(--err); border:1px solid #A63A2B33; }
  .filter-grid { display:grid; grid-template-columns:repeat(auto-fill, minmax(155px, 1fr)); gap:8px; align-items:center; }
  .kpi-grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(185px, 1fr)); gap:14px; }
  .kpi-num { font-family:'Cormorant Garamond',serif; font-size:28px; font-weight:600; line-height:1.15; }
  .kpi-card { display:block; text-decoration:none; color:inherit; padding:12px 14px; border-radius:10px; border:1px solid var(--hairline); background:var(--paper); transition:border-color .15s, background .15s; }
  .kpi-card:hover { border-color:var(--gold); background:var(--canvas); }
  .link-clean { color:inherit; text-decoration:none; }
  .link-clean:hover { color:var(--gold); text-decoration:underline; }
  .clickable-row { cursor:pointer; }
  .clickable-row:hover td { background:var(--canvas); }
  .inline-exc { position:relative; display:inline-block; }
  .exc-pop { position:absolute; right:0; top:28px; z-index:40; width:240px; background:var(--paper); border:1px solid var(--hairline); border-radius:10px; padding:12px; box-shadow:0 10px 28px rgba(28,25,23,0.14); }
  .mini-lbl { display:block; font-size:11px; font-weight:600; color:var(--muted); margin-bottom:7px; }
  .mini-inp { width:100%; margin-top:3px; padding:6px 8px; font-size:12px; }
  .grid-form { display:grid; grid-template-columns:repeat(auto-fit, minmax(180px, 1fr)); gap:10px; }
  .grid-form label { display:flex; flex-direction:column; gap:4px; font-size:11.5px; font-weight:600; color:var(--muted); text-transform:uppercase; letter-spacing:0.06em; }
  .exc-reason-box { margin-top:18px; padding:14px; background:var(--canvas); border:1px solid var(--hairline); border-radius:10px; }
  .sub-filter-bar { display:flex; gap:8px; flex-wrap:wrap; align-items:center; margin-top:10px; padding:8px 10px; background:var(--canvas); border:1px solid var(--hairline); border-radius:8px; }
  .sub-filter-bar input[type=text] { flex:1; min-width:190px; padding:6px 10px; font-size:12.5px; }
  .sub-filter-bar select { padding:6px 9px; font-size:12.5px; }
  @keyframes hlPulse { 0% { background:#F5D98B; } 35% { background:#F9E7B3; } 100% { background:transparent; } }
  tr.hl-flash td { animation:hlPulse 3.2s ease-out 1; }
  .ref-pill { display:inline-block; padding:2px 7px; margin:1px 3px 1px 0; border-radius:4px; background:var(--gold-wash); color:var(--gold); border:1px solid #8F6B2933; font-size:11.5px; font-weight:600; text-decoration:none; }
  .ref-pill:hover { background:var(--gold); color:var(--paper); }
  table { width:100%; border-collapse:collapse; margin-top:10px; font-size:13px; }
  th, td { text-align:left; padding:7px 8px; border-top:1px solid var(--hairline); vertical-align:top; }
  th { color:var(--muted); font-size:11px; text-transform:uppercase; letter-spacing:0.06em; background:var(--canvas); }
</style>
</head>
<body>
<header>
  <div class="brand">
    <?php if (file_exists(__DIR__ . '/logo.png')): ?>
      <img src="logo.png" alt="Sri Mandoth Jewellers" />
    <?php endif; ?>
    <div>
      <h1>Management ledger</h1>
      <div style="font-size:12px;color:var(--muted);">Central synced orders &amp; catalog</div>
    </div>
  </div>
  <div style="display:flex;gap:10px;align-items:center;">
    <a class="btn" href="?export=csv">Export CSV</a>
    <a class="btn" href="?logout=1">Sign out</a>
  </div>
</header>

<div class="wrap">
  <?php if ($flash !== ''): ?><div class="flash"><?= h($flash) ?></div><?php endif; ?>

  <div class="summary">
    <div>
      <div class="overline">Booked today (<?= h($today) ?>)</div>
      <div class="big"><?= h(fmt_wt((float) $todayStats['wt'])) ?></div>
      <div class="meta"><?= (int) $todayStats['cnt'] ?> customer orders today</div>
    </div>
    <div style="display:flex;gap:28px;flex-wrap:wrap;">
      <div><div class="overline">Customer orders</div><div class="big"><?= $totalCo ?></div></div>
      <div><div class="overline">Factory orders</div><div class="big"><?= $totalMo ?></div></div>
      <div><div class="overline">Catalog designs</div><div class="big"><?= $totalProd ?></div></div>
    </div>
  </div>

  <datalist id="factory-suggestions">
    <?php foreach ($allFactories as $fac): ?>
      <option value="<?= h((string) $fac) ?>"></option>
    <?php endforeach; ?>
  </datalist>
  <datalist id="active-mo-list">
    <?php foreach ($allMoNos as $mNo): ?>
      <option value="<?= h((string) $mNo) ?>"></option>
    <?php endforeach; ?>
  </datalist>

  <div class="tabs">
    <a class="tab <?= ($tab === 'customer' && $editCoUuid === '' && $editMoUuid === '') ? 'active' : '' ?>" href="?tab=customer">Customer orders (<?= $totalCo ?>)</a>
    <a class="tab <?= ($tab === 'manufacturer' && $editCoUuid === '' && $editMoUuid === '') ? 'active' : '' ?>" href="?tab=manufacturer">Manufacturer orders (<?= $totalMo ?>)</a>
    <a class="tab <?= $tab === 'factories' ? 'active' : '' ?>" href="?tab=factories">Factories</a>
    <a class="tab <?= $tab === 'customers' ? 'active' : '' ?>" href="?tab=customers">Customers</a>
    <a class="tab <?= $tab === 'reports' ? 'active' : '' ?>" href="?tab=reports&preset=month">Reports &amp; analytics</a>
    <a class="tab <?= $tab === 'exceptions' ? 'active' : '' ?>" href="?tab=exceptions">Exception log (<?= $totalExceptions ?>)</a>
    <a class="tab <?= $tab === 'products' ? 'active' : '' ?>" href="?tab=products">Catalog &amp; weights (<?= $totalProd ?>)</a>
    <a class="tab <?= $tab === 'users' ? 'active' : '' ?>" href="?tab=users">Users &amp; logins (<?= $totalUsers ?>)</a>
    <a class="tab <?= $tab === 'sync_logs' ? 'active' : '' ?>" href="?tab=sync_logs">Sync history (<?= $totalSyncLogs ?>/50)</a>
  </div>

  <?php if ($editCoUuid !== ''): ?>
    <div class="ledger">
      <?php render_customer_order_editor($pdo, $editCoUuid, $allFactories, $allMoNos, $returnUrl); ?>
    </div>
  <?php elseif ($editMoUuid !== ''): ?>
    <div class="ledger">
      <?php render_manufacturer_order_editor($pdo, $editMoUuid, $allFactories, $returnUrl); ?>
    </div>
  <?php else: ?>

  <?php if ($tab === 'reports'): ?>
  <form class="toolbar" method="get">
    <input type="hidden" name="tab" value="reports" />
    <a class="btn <?= $reportActivePreset === 'today' ? 'primary' : '' ?>" href="?tab=reports&preset=today">Today</a>
    <a class="btn <?= $reportActivePreset === 'week' ? 'primary' : '' ?>" href="?tab=reports&preset=week">This week</a>
    <a class="btn <?= $reportActivePreset === 'month' ? 'primary' : '' ?>" href="?tab=reports&preset=month">This month</a>
    <a class="btn <?= $reportActivePreset === '30d' ? 'primary' : '' ?>" href="?tab=reports&preset=30d">Last 30 days</a>
    <a class="btn <?= $reportActivePreset === 'all' ? 'primary' : '' ?>" href="?tab=reports&preset=all">All time</a>
    <input type="date" name="from" value="<?= h($fromDate) ?>" title="From date" />
    <input type="date" name="to" value="<?= h($toDate) ?>" title="To date" />
    <button class="btn primary" type="submit">Apply range</button>
  </form>
  <?php elseif ($tab === 'products' || $tab === 'users' || $tab === 'sync_logs'): ?>
  <form class="toolbar" method="get">
    <input type="hidden" name="tab" value="<?= h($tab) ?>" />
    <input type="text" name="q" value="<?= h($search) ?>" placeholder="Search..." style="min-width:260px;flex:1;" />
    <button class="btn primary" type="submit">Filter</button>
    <a class="btn" href="?tab=<?= h($tab) ?>">Reset</a>
  </form>
  <?php elseif ($tab === 'exceptions'): ?>
  <form class="toolbar" method="get">
    <input type="hidden" name="tab" value="exceptions" />
    <input type="text" name="q" value="<?= h($search) ?>" placeholder="Search order #, note, field, admin..." style="min-width:220px;flex:1;" />
    <select name="entity_type">
      <option value="">All entity types</option>
      <option value="customer_order" <?= ($_GET['entity_type'] ?? '') === 'customer_order' ? 'selected' : '' ?>>Customer order</option>
      <option value="customer_order_item" <?= ($_GET['entity_type'] ?? '') === 'customer_order_item' ? 'selected' : '' ?>>Customer order item</option>
      <option value="manufacturer_order" <?= ($_GET['entity_type'] ?? '') === 'manufacturer_order' ? 'selected' : '' ?>>Manufacturer order</option>
    </select>
    <input type="date" name="from" value="<?= h($fromDate) ?>" title="From date" />
    <input type="date" name="to" value="<?= h($toDate) ?>" title="To date" />
    <button class="btn primary" type="submit">Filter</button>
    <a class="btn" href="?tab=exceptions">Reset</a>
  </form>
  <?php endif; ?>

  <div class="ledger">
    <?php if ($tab === 'customer'):
      $curCoUrl = build_url(array_merge($_GET, ['tab' => 'customer']));
    ?>
      <div class="order-row">
        <div class="order-head" style="margin-bottom:10px;">
          <div class="overline">Customer order filters</div>
          <a class="btn" style="padding:6px 11px;font-size:12.5px;" href="<?= h(build_url(array_merge($_GET, ['tab' => 'customer', 'export' => 'filtered_csv']))) ?>">Export Filtered CSV</a>
        </div>
        <form method="get" class="filter-grid">
          <input type="hidden" name="tab" value="customer" />
          <input type="text" name="q" value="<?= h($customerFilters['q']) ?>" placeholder="Search order #, customer, code, remark..." />
          <input type="date" name="from" value="<?= h($customerFilters['from']) ?>" title="From date" />
          <input type="date" name="to" value="<?= h($customerFilters['to']) ?>" title="To date" />
          <select name="status">
            <option value="all" <?= $customerFilters['status'] === 'all' ? 'selected' : '' ?>>Status: All</option>
            <option value="pending" <?= $customerFilters['status'] === 'pending' ? 'selected' : '' ?>>Has pending items</option>
            <option value="all_pending" <?= $customerFilters['status'] === 'all_pending' ? 'selected' : '' ?>>100% pending orders</option>
            <option value="fully_sent" <?= $customerFilters['status'] === 'fully_sent' ? 'selected' : '' ?>>Fully sent orders</option>
            <option value="sent" <?= $customerFilters['status'] === 'sent' ? 'selected' : '' ?>>Sent items (MO + Manual)</option>
            <option value="sent_mo" <?= $customerFilters['status'] === 'sent_mo' ? 'selected' : '' ?>>Sent via MO only</option>
            <option value="manual" <?= $customerFilters['status'] === 'manual' ? 'selected' : '' ?>>Manual Exceptions</option>
            <option value="discrepancy" <?= $customerFilters['status'] === 'discrepancy' ? 'selected' : '' ?>>Discrepancies (Broken MO)</option>
          </select>
          <select name="factory">
            <option value="">All factories</option>
            <?php foreach ($allFactories as $fac): ?>
              <option value="<?= h($fac) ?>" <?= strcasecmp($fac, $customerFilters['factory']) === 0 ? 'selected' : '' ?>><?= h($fac) ?></option>
            <?php endforeach; ?>
          </select>
          <select name="customer">
            <option value="">All customers</option>
            <?php foreach ($allCustomers as $cust): ?>
              <option value="<?= h($cust) ?>" <?= strcasecmp($cust, $customerFilters['customer']) === 0 ? 'selected' : '' ?>><?= h($cust) ?></option>
            <?php endforeach; ?>
          </select>
          <input type="text" name="product" value="<?= h($customerFilters['product']) ?>" placeholder="Product code (e.g. AV63)" />
          <select name="purity">
            <option value="">All purities</option>
            <option value="92.5%" <?= $customerFilters['purity'] === '92.5%' ? 'selected' : '' ?>>92.5%</option>
            <option value="80%" <?= $customerFilters['purity'] === '80%' ? 'selected' : '' ?>>80%</option>
          </select>
          <input type="text" name="mo_no" list="active-mo-list" value="<?= h($customerFilters['mo_no']) ?>" placeholder="MO # (e.g. MO-0002)" />
          <select name="employee">
            <option value="">All employees</option>
            <?php foreach ($allEmployees as $emp): ?>
              <option value="<?= h($emp) ?>" <?= strcasecmp($emp, $customerFilters['employee']) === 0 ? 'selected' : '' ?>><?= h($emp) ?></option>
            <?php endforeach; ?>
          </select>
          <select name="device">
            <option value="">All devices</option>
            <?php foreach ($allDevices as $dev): ?>
              <option value="<?= h($dev) ?>" <?= strcasecmp($dev, $customerFilters['device']) === 0 ? 'selected' : '' ?>>Device <?= h($dev) ?></option>
            <?php endforeach; ?>
          </select>
          <input type="number" step="any" name="min_wt" value="<?= h($customerFilters['min_wt']) ?>" placeholder="Min item wt (g)" />
          <input type="number" step="any" name="max_wt" value="<?= h($customerFilters['max_wt']) ?>" placeholder="Max item wt (g)" />
          <select name="remarks">
            <option value="all" <?= $customerFilters['remarks'] === 'all' ? 'selected' : '' ?>>Remarks: Any</option>
            <option value="yes" <?= $customerFilters['remarks'] === 'yes' ? 'selected' : '' ?>>With remarks</option>
            <option value="no" <?= $customerFilters['remarks'] === 'no' ? 'selected' : '' ?>>Without remarks</option>
          </select>
          <select name="view">
            <option value="grouped" <?= $customerViewMode === 'grouped' ? 'selected' : '' ?>>Grouped by Order</option>
            <option value="flat" <?= $customerViewMode === 'flat' ? 'selected' : '' ?>>Flat Item Ledger</option>
          </select>
          <select name="sort">
            <option value="newest" <?= $customerFilters['sort'] === 'newest' ? 'selected' : '' ?>>Newest first</option>
            <option value="oldest" <?= $customerFilters['sort'] === 'oldest' ? 'selected' : '' ?>>Oldest first</option>
            <option value="heaviest" <?= $customerFilters['sort'] === 'heaviest' ? 'selected' : '' ?>>Heaviest first</option>
            <option value="lightest" <?= $customerFilters['sort'] === 'lightest' ? 'selected' : '' ?>>Lightest first</option>
            <option value="order_no" <?= $customerFilters['sort'] === 'order_no' ? 'selected' : '' ?>>Order #</option>
          </select>
          <label style="display:flex;align-items:center;gap:6px;font-size:12.5px;"><input type="checkbox" name="matching_items" value="1" <?= !empty($customerFilters['matching_items']) ? 'checked' : '' ?> /> Matching items only</label>
          <button class="btn primary" type="submit">Apply Filters</button>
          <a class="btn" href="?tab=customer">Reset</a>
        </form>
        <div style="margin-top:10px;"><?php render_date_presets('customer', ['status' => $customerFilters['status'] !== 'all' ? $customerFilters['status'] : '', 'matching_items' => $customerFilters['matching_items'] ? 1 : ''], $customerActivePreset); ?></div>
      </div>
      <?php
        render_summary_strip($customerOrdersData['summary']);
        render_customer_orders_list($customerOrdersData['orders'], $customerOrdersData['flat_items'], $customerViewMode, $allMoNos, $curCoUrl, !empty($customerFilters['matching_items']));
      ?>

    <?php elseif ($tab === 'manufacturer'):
      $curMoUrl = build_url(array_merge($_GET, ['tab' => 'manufacturer']));
    ?>
      <div class="order-row">
        <div class="overline" style="margin-bottom:8px;">Manufacturer order filters</div>
        <form method="get" class="filter-grid">
          <input type="hidden" name="tab" value="manufacturer" />
          <input type="text" name="q" value="<?= h($search) ?>" placeholder="Search MO #, factory, code, ref order..." />
          <input type="date" name="from" value="<?= h($fromDate) ?>" title="From date" />
          <input type="date" name="to" value="<?= h($toDate) ?>" title="To date" />
          <select name="factory">
            <option value="">All factories</option>
            <?php foreach ($allFactories as $fac): ?>
              <option value="<?= h($fac) ?>" <?= strcasecmp($fac, (string) ($_GET['factory'] ?? '')) === 0 ? 'selected' : '' ?>><?= h($fac) ?></option>
            <?php endforeach; ?>
          </select>
          <input type="text" name="product" value="<?= h((string) ($_GET['product'] ?? '')) ?>" placeholder="Product code" />
          <input type="text" name="source_order" value="<?= h((string) ($_GET['source_order'] ?? '')) ?>" placeholder="Source CO # (e.g. SO-0003)" />
          <select name="purity">
            <option value="">All purities</option>
            <option value="92.5%" <?= ($_GET['purity'] ?? '') === '92.5%' ? 'selected' : '' ?>>92.5%</option>
            <option value="80%" <?= ($_GET['purity'] ?? '') === '80%' ? 'selected' : '' ?>>80%</option>
          </select>
          <select name="employee">
            <option value="">All employees</option>
            <?php foreach ($allEmployees as $emp): ?>
              <option value="<?= h($emp) ?>" <?= strcasecmp($emp, (string) ($_GET['employee'] ?? '')) === 0 ? 'selected' : '' ?>><?= h($emp) ?></option>
            <?php endforeach; ?>
          </select>
          <input type="number" step="any" name="min_wt" value="<?= h((string) ($_GET['min_wt'] ?? '')) ?>" placeholder="Min item wt (g)" />
          <input type="number" step="any" name="max_wt" value="<?= h((string) ($_GET['max_wt'] ?? '')) ?>" placeholder="Max item wt (g)" />
          <select name="remarks">
            <option value="all" <?= ($_GET['remarks'] ?? 'all') === 'all' ? 'selected' : '' ?>>Remarks: Any</option>
            <option value="yes" <?= ($_GET['remarks'] ?? '') === 'yes' ? 'selected' : '' ?>>With remarks</option>
            <option value="no" <?= ($_GET['remarks'] ?? '') === 'no' ? 'selected' : '' ?>>Without remarks</option>
          </select>
          <select name="sort">
            <option value="newest" <?= ($_GET['sort'] ?? 'newest') === 'newest' ? 'selected' : '' ?>>Newest first</option>
            <option value="oldest" <?= ($_GET['sort'] ?? '') === 'oldest' ? 'selected' : '' ?>>Oldest first</option>
            <option value="heaviest" <?= ($_GET['sort'] ?? '') === 'heaviest' ? 'selected' : '' ?>>Heaviest first</option>
            <option value="order_no" <?= ($_GET['sort'] ?? '') === 'order_no' ? 'selected' : '' ?>>MO #</option>
          </select>
          <button class="btn primary" type="submit">Apply Filters</button>
          <a class="btn" href="?tab=manufacturer">Reset</a>
        </form>
        <div style="margin-top:10px;"><?php render_date_presets('manufacturer', [], $moActivePreset); ?></div>
      </div>
      <?php if (empty($manufacturerOrders)): ?>
        <div class="order-row" style="color:var(--muted);">No synced manufacturer orders match this filter.</div>
      <?php endif; ?>
      <?php foreach ($manufacturerOrders as $mo): ?>
        <div class="order-row">
          <div class="order-head">
            <div>
              <span class="tag"><?= h($mo['order_no']) ?></span>
              <a class="link-clean" style="margin-left:8px;font-size:15px;font-weight:700;" href="<?= h(build_url(['tab' => 'factories', 'factory' => $mo['factory_name']])) ?>"><?= h($mo['factory_name']) ?></a>
              <div class="meta">
                <?= h($mo['order_date']) ?>
                <?php if ($mo['source_dates'] !== ''): ?> • Customer dates: <?= h($mo['source_dates']) ?><?php endif; ?>
                <?php if ($mo['created_by'] !== ''): ?> • By <?= h($mo['created_by']) ?><?php endif; ?>
                <?php if (!empty($mo['updated_by'])): ?> • Edited by <strong style="color:var(--gold);"><?= h((string) $mo['updated_by']) ?></strong><?php endif; ?>
              </div>
            </div>
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
              <strong style="color:var(--gold);font-size:16px;"><?= h(fmt_wt((float) $mo['total_weight'])) ?></strong>
              <a class="btn" style="padding:6px 11px;font-size:12.5px;" href="<?= h(build_url(['edit_mo' => $mo['order_uuid'], 'return_url' => $curMoUrl])) ?>">Edit / Exception</a>
              <form method="post" action="<?= h($curMoUrl) ?>" onsubmit="return confirm('Delete factory order <?= h($mo['order_no']) ?>?');" style="margin:0;">
                <input type="hidden" name="form_action" value="delete_manufacturer_order" />
                <input type="hidden" name="order_uuid" value="<?= h($mo['order_uuid']) ?>" />
                <button class="btn danger" style="padding:6px 11px;font-size:12.5px;" type="submit">Delete</button>
              </form>
            </div>
          </div>
          <?php if (!empty($mo['items'])):
            $hlCo = strtolower(trim((string) ($_GET['highlight_co'] ?? '')));
            $hlCode = normalize_product_code((string) ($_GET['highlight_code'] ?? ''));
          ?>
            <div class="sub-filter-bar" data-sub-scope>
              <input type="text" class="sub-q" placeholder="Search inside <?= h($mo['order_no']) ?> (code, design, ref order #, remark)..." />
              <select class="sub-purity">
                <option value="">All purities</option>
                <option value="92.5">92.5%</option>
                <option value="80">80%</option>
              </select>
              <span class="sub-count meta" style="margin:0;white-space:nowrap;"><?= count($mo['items']) ?> items</span>
            </div>
            <div style="overflow-x:auto;">
              <table>
                <thead><tr><th>SL</th><th>Code</th><th>Design</th><th>Weight</th><th>Qty</th><th>Purity</th><th>Total Wt</th><th>Ref Orders</th></tr></thead>
                <tbody>
                  <?php foreach ($mo['items'] as $it):
                    $srcList = array_values(array_filter(array_map('trim', explode(',', (string) $it['source_order_nos']))));
                    $srcLowList = array_map('strtolower', $srcList);
                    $rowCodeNorm = normalize_product_code((string) $it['product_code']);
                    $isHl = ($hlCo !== '' && in_array($hlCo, $srcLowList, true) && ($hlCode === '' || $rowCodeNorm === $hlCode));
                    $searchBlob = strtolower($it['product_code'] . ' ' . $it['product_name'] . ' ' . $it['source_order_nos'] . ' ' . ($it['remarks'] ?? '') . ' ' . $it['weight']);
                  ?>
                    <tr class="<?= $isHl ? 'hl-flash' : '' ?>"
                        data-sub-row="1"
                        data-text="<?= h($searchBlob) ?>"
                        data-purity="<?= h(str_starts_with((string) $it['purity'], '92.5') ? '92.5' : (str_starts_with((string) $it['purity'], '80') ? '80' : strtolower((string) $it['purity']))) ?>">
                      <td><?= (int) $it['sl_no'] ?></td>
                      <td><strong><?= h($it['product_code']) ?></strong></td>
                      <td>
                        <?= h($it['product_name']) ?>
                        <?php if (!empty($it['remarks'])): ?>
                          <div style="font-size:11.5px;color:var(--gold);font-weight:600;margin-top:2px;">Remark: <?= h((string) $it['remarks']) ?></div>
                        <?php endif; ?>
                      </td>
                      <td><?= h(fmt_wt((float) $it['weight'])) ?></td>
                      <td><?= (int) $it['quantity'] ?></td>
                      <td><?= h($it['purity']) ?></td>
                      <td><strong><?= h(fmt_wt((float) $it['total_weight'])) ?></strong></td>
                      <td>
                        <?php if (empty($srcList)): ?>
                          —
                        <?php else: ?>
                          <?php foreach ($srcList as $srcNo):
                            $coUrl = build_url([
                              'tab' => 'customer',
                              'q' => $srcNo,
                              'highlight_mo' => $mo['order_no'],
                              'highlight_code' => $it['product_code'],
                            ]);
                          ?>
                            <a class="ref-pill" title="Open <?= h($srcNo) ?> and highlight this item" href="<?= h($coUrl) ?>"><?= h($srcNo) ?> ↗</a>
                          <?php endforeach; ?>
                        <?php endif; ?>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>

    <?php elseif ($tab === 'factories'): ?>
      <?php render_factories_tab($pdo, $moIndex, $filterOptions); ?>

    <?php elseif ($tab === 'customers'): ?>
      <?php render_customers_tab($pdo, $moIndex, $filterOptions); ?>

    <?php elseif ($tab === 'exceptions'): ?>
      <?php render_exceptions_tab($pdo); ?>

    <?php elseif ($tab === 'users'): ?>
      <div class="order-row">
        <div class="overline" style="margin-bottom:10px;">Create new login</div>
        <form method="post" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
          <input type="hidden" name="form_action" value="create_user" />
          <input type="text" name="new_username" placeholder="Username (e.g. rahul)" required />
          <input type="text" name="display_name" placeholder="Full name" required />
          <input type="text" name="new_password" placeholder="Password (min 4)" required />
          <input type="text" name="device_code" placeholder="Device code (A)" style="width:120px;" />
          <select name="role" style="padding:9px 10px;border:1px solid var(--hairline);border-radius:8px;background:var(--paper);">
            <option value="EMPLOYEE">Employee</option>
            <option value="ADMIN">Admin</option>
          </select>
          <label style="font-size:12.5px;"><input type="checkbox" name="can_customer_order" checked /> Customer orders</label>
          <label style="font-size:12.5px;"><input type="checkbox" name="can_manufacturer_order" /> Factory orders</label>
          <label style="font-size:12.5px;"><input type="checkbox" name="can_order_logs" /> Order logs</label>
          <label style="font-size:12.5px;"><input type="checkbox" name="can_customer_estimate" /> Customer estimate</label>
          <label style="font-size:12.5px;"><input type="checkbox" name="can_edit_catalog" /> Manage catalog</label>
          <button class="btn primary" type="submit">Create login</button>
        </form>
      </div>
      <table>
        <thead><tr><th>Username</th><th>Name</th><th>Role</th><th>Permissions</th><th>Device</th><th>Change password</th><th>Action</th></tr></thead>
        <tbody>
          <?php foreach ($usersList as $u):
            $perms = [];
            if ($u['role'] === 'ADMIN') { $perms[] = 'Full admin access'; }
            else {
              if ($u['can_customer_order']) $perms[] = 'Customer orders';
              if ($u['can_manufacturer_order']) $perms[] = 'Factory orders';
              if ($u['can_order_logs']) $perms[] = 'Order logs';
              if (!empty($u['can_customer_estimate'])) $perms[] = 'Customer estimate';
            }
          ?>
            <tr>
              <td><strong><?= h($u['username']) ?></strong></td>
              <td><?= h($u['display_name']) ?></td>
              <td><span class="tag"><?= h($u['role']) ?></span></td>
              <td>
                <?php if ($u['role'] === 'ADMIN'): ?>
                  <span style="color:var(--gold);font-weight:600;">Full admin access</span>
                <?php else: ?>
                  <form method="post" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                    <input type="hidden" name="form_action" value="update_user_permissions" />
                    <input type="hidden" name="username" value="<?= h($u['username']) ?>" />
                    <label style="font-size:12px;"><input type="checkbox" name="can_customer_order" <?= $u['can_customer_order'] ? 'checked' : '' ?> /> Customer</label>
                    <label style="font-size:12px;"><input type="checkbox" name="can_manufacturer_order" <?= $u['can_manufacturer_order'] ? 'checked' : '' ?> /> Factory</label>
                    <label style="font-size:12px;"><input type="checkbox" name="can_customer_estimate" <?= !empty($u['can_customer_estimate']) ? 'checked' : '' ?> /> Estimate</label>
                    <label style="font-size:12px;"><input type="checkbox" name="can_order_logs" <?= $u['can_order_logs'] ? 'checked' : '' ?> /> Logs</label>
                    <label style="font-size:12px;"><input type="checkbox" name="can_edit_catalog" <?= !empty($u['can_edit_catalog']) ? 'checked' : '' ?> /> Catalog edit</label>
                    <button class="btn" type="submit" style="padding:4px 9px;font-size:12px;">Save</button>
                  </form>
                <?php endif; ?>
              </td>
              <td><?= h($u['device_code'] ?: '—') ?></td>
              <td>
                <form method="post" style="display:flex;gap:6px;align-items:center;">
                  <input type="hidden" name="form_action" value="change_user_password" />
                  <input type="hidden" name="username" value="<?= h($u['username']) ?>" />
                  <input type="text" name="new_password" placeholder="New password" style="width:125px;padding:6px 8px;" required />
                  <button class="btn" type="submit">Update</button>
                </form>
              </td>
              <td>
                <?php if ($u['username'] !== 'admin'): ?>
                  <form method="post" onsubmit="return confirm('Delete login <?= h($u['username']) ?>?');">
                    <input type="hidden" name="form_action" value="delete_user" />
                    <input type="hidden" name="username" value="<?= h($u['username']) ?>" />
                    <button class="btn danger" type="submit">Delete</button>
                  </form>
                <?php else: ?>
                  <span style="color:var(--muted);font-size:12px;">Default</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>

    <?php elseif ($tab === 'sync_logs'): ?>
      <?php if (empty($syncLogs)): ?>
        <div class="order-row" style="color:var(--muted);">No sync events recorded yet.</div>
      <?php else: ?>
        <table>
          <thead><tr><th>Date &amp; Time</th><th>Employee</th><th>Username</th><th>Device</th><th>Type</th><th>Pushed</th><th>Pulled</th></tr></thead>
          <tbody>
            <?php foreach ($syncLogs as $sl):
              $ts = (int) floor(((int) $sl['synced_at']) / 1000);
              $when = $ts > 0 ? date('d M Y, h:i:s A', $ts) : '—';
              $typeLabel = match ($sl['sync_type']) {
                'force_sync', 'force_push' => 'Force sync',
                'push' => 'Push',
                default => 'Auto sync',
              };
            ?>
              <tr>
                <td><?= h($when) ?></td>
                <td><strong><?= h($sl['employee_name'] ?: '—') ?></strong></td>
                <td><?= h($sl['username'] ? '@' . $sl['username'] : '—') ?></td>
                <td><?= h($sl['device_code'] ?: '—') ?></td>
                <td><span class="tag"><?= h($typeLabel) ?></span></td>
                <td><?= (int) $sl['pushed_count'] ?></td>
                <td><?= (int) $sl['pulled_count'] ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>

    <?php elseif ($tab === 'reports'):
      $kpi = $reportData['kpi'];
      $dateRangeParams = ['from' => $fromDate, 'to' => $toDate, 'preset' => $reportActivePreset];
    ?>
      <?php if ((int) ($kpi['discrepancyCnt'] ?? 0) > 0): ?>
        <div class="order-row" style="background:#FCEEEB;border-bottom:1px solid #A63A2B33;display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
          <div>
            <strong style="color:var(--err);">⚠ <?= (int) $kpi['discrepancyCnt'] ?> factory status discrepancy item(s) detected in this period</strong>
            <div class="meta" style="color:var(--ink);">These items reference an MO that was deleted or no longer contains them, so they are counted as Pending.</div>
          </div>
          <a class="btn primary" href="<?= h(build_url(array_merge(['tab' => 'customer', 'status' => 'discrepancy', 'matching_items' => 1], $dateRangeParams))) ?>">Inspect Discrepancies →</a>
        </div>
      <?php endif; ?>

      <div class="order-row kpi-grid">
        <a class="kpi-card" href="<?= h(build_url(array_merge(['tab' => 'customer'], $dateRangeParams))) ?>">
          <div class="overline">Orders booked</div>
          <div class="kpi-num"><?= (int) $kpi['orders'] ?></div>
          <div class="meta"><?= (int) $kpi['customers'] ?> active customers • View orders →</div>
        </a>
        <div class="kpi-card">
          <a class="link-clean" href="<?= h(build_url(array_merge(['tab' => 'customer'], $dateRangeParams))) ?>">
            <div class="overline">Total weight</div>
            <div class="kpi-num" style="color:var(--gold);"><?= h(fmt_wt($kpi['weight'])) ?></div>
          </a>
          <div class="meta">
            <a class="link-clean" href="<?= h(build_url(array_merge(['tab' => 'customer', 'purity' => '92.5%', 'matching_items' => 1], $dateRangeParams))) ?>">92.5%: <?= h(fmt_wt($kpi['wt925'])) ?></a>
            •
            <a class="link-clean" href="<?= h(build_url(array_merge(['tab' => 'customer', 'purity' => '80%', 'matching_items' => 1], $dateRangeParams))) ?>">80%: <?= h(fmt_wt($kpi['wt80'])) ?></a>
          </div>
        </div>
        <a class="kpi-card" href="<?= h(build_url(array_merge(['tab' => 'customer', 'status' => 'sent', 'matching_items' => 1], $dateRangeParams))) ?>">
          <div class="overline">Sent to factory</div>
          <div class="kpi-num" style="color:#2D6A4F;"><?= h(fmt_wt($kpi['sentWt'])) ?></div>
          <div class="meta"><?= $kpi['manualWt'] > 0 ? 'Includes ' . h(fmt_wt($kpi['manualWt'])) . ' manual exc. • View →' : 'Verified in active MOs • View →' ?></div>
        </a>
        <a class="kpi-card" href="<?= h(build_url(array_merge(['tab' => 'customer', 'status' => 'pending', 'matching_items' => 1], $dateRangeParams))) ?>">
          <div class="overline">Pending factory</div>
          <div class="kpi-num" style="color:<?= $kpi['pendingWt'] > 0 ? 'var(--gold)' : 'var(--ink)' ?>;"><?= h(fmt_wt($kpi['pendingWt'])) ?></div>
          <div class="meta">Not yet sent to workshop • View pending →</div>
        </a>
      </div>

      <div class="order-row">
        <div class="overline" style="margin-bottom:8px;">Top-selling designs (click any design to see matching orders)</div>
        <?php if (empty($reportData['topDesigns'])): ?>
          <div class="meta">No order data in this period.</div>
        <?php else: ?>
          <table>
            <thead><tr><th>#</th><th>Code</th><th>Design</th><th>Factory</th><th>Pieces</th><th>Orders</th><th>Total Wt</th></tr></thead>
            <tbody>
              <?php foreach ($reportData['topDesigns'] as $idx => $d):
                $designUrl = build_url(array_merge(['tab' => 'customer', 'product' => $d['product_code'], 'matching_items' => 1], $dateRangeParams));
                $facUrl = build_url(array_merge(['tab' => 'factories', 'factory' => $d['factory']], $dateRangeParams));
              ?>
                <tr class="clickable-row">
                  <td><?= $idx + 1 ?></td>
                  <td><a class="link-clean" style="font-weight:700;" href="<?= h($designUrl) ?>"><?= h($d['product_code']) ?></a></td>
                  <td><a class="link-clean" href="<?= h($designUrl) ?>"><?= h($d['product_name']) ?></a></td>
                  <td><a class="link-clean" href="<?= h($facUrl) ?>"><?= h($d['factory']) ?></a></td>
                  <td><?= (int) $d['total_qty'] ?></td>
                  <td><?= (int) $d['order_cnt'] ?></td>
                  <td><strong><a class="link-clean" href="<?= h($designUrl) ?>"><?= h(fmt_wt((float) $d['total_wt'])) ?></a></strong></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>

      <div class="order-row">
        <div class="overline" style="margin-bottom:8px;">Factory workload (click factory, Sent, or Pending to open Factory page with this date range)</div>
        <?php if (empty($reportData['factoryWorkload'])): ?>
          <div class="meta">No factory workload data in this period.</div>
        <?php else: ?>
          <table>
            <thead><tr><th>Factory</th><th>Orders</th><th>Pieces</th><th>Sent to factory</th><th>Pending</th><th>Total Wt</th></tr></thead>
            <tbody>
              <?php foreach ($reportData['factoryWorkload'] as $fw):
                $facBase = array_merge(['tab' => 'factories', 'factory' => $fw['factory']], $dateRangeParams);
              ?>
                <tr class="clickable-row">
                  <td><a class="link-clean" style="font-weight:700;" href="<?= h(build_url($facBase)) ?>"><?= h($fw['factory']) ?></a></td>
                  <td><?= (int) $fw['order_cnt'] ?></td>
                  <td><?= (int) $fw['total_qty'] ?></td>
                  <td><a class="link-clean" style="color:#2D6A4F;font-weight:600;" href="<?= h(build_url(array_merge($facBase, ['status' => 'sent']))) ?>"><?= h(fmt_wt((float) $fw['sent_wt'])) ?></a></td>
                  <td>
                    <a class="link-clean" style="color:var(--gold);font-weight:600;" href="<?= h(build_url(array_merge($facBase, ['status' => 'pending']))) ?>"><?= h(fmt_wt((float) $fw['pending_wt'])) ?></a>
                    <?php if ((int) ($fw['disc_cnt'] ?? 0) > 0): ?><span class="badge badge-err" style="margin-left:4px;"><?= (int) $fw['disc_cnt'] ?> disc.</span><?php endif; ?>
                  </td>
                  <td><strong><a class="link-clean" href="<?= h(build_url($facBase)) ?>"><?= h(fmt_wt((float) $fw['total_wt'])) ?></a></strong></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>

      <div class="order-row" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(360px,1fr));gap:24px;">
        <div>
          <div class="overline" style="margin-bottom:8px;">Top customers (click to open Customer page)</div>
          <?php if (empty($reportData['topCustomers'])): ?>
            <div class="meta">No customer bookings in this period.</div>
          <?php else: ?>
            <table>
              <thead><tr><th>Customer</th><th>Orders</th><th>Last order</th><th>Total Wt</th></tr></thead>
              <tbody>
                <?php foreach ($reportData['topCustomers'] as $tc):
                  $custUrl = build_url(array_merge(['tab' => 'customers', 'customer' => $tc['customer_name']], $dateRangeParams));
                ?>
                  <tr class="clickable-row">
                    <td>
                      <a class="link-clean" style="font-weight:700;" href="<?= h($custUrl) ?>"><?= h($tc['customer_name']) ?></a>
                      <?= $tc['customer_phone'] !== '' ? '<div class="meta">' . h($tc['customer_phone']) . '</div>' : '' ?>
                    </td>
                    <td><?= (int) $tc['order_cnt'] ?></td>
                    <td><?= h($tc['last_date']) ?></td>
                    <td><strong><a class="link-clean" href="<?= h($custUrl) ?>"><?= h(fmt_wt((float) $tc['total_wt'])) ?></a></strong></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          <?php endif; ?>
        </div>

        <div>
          <div class="overline" style="margin-bottom:8px;">Employee booking summary (click to filter orders)</div>
          <?php if (empty($reportData['employeeSummary'])): ?>
            <div class="meta">No employee bookings in this period.</div>
          <?php else: ?>
            <table>
              <thead><tr><th>Employee</th><th>Orders</th><th>Avg order</th><th>Total Wt</th></tr></thead>
              <tbody>
                <?php foreach ($reportData['employeeSummary'] as $em):
                  $empUrl = build_url(array_merge(['tab' => 'customer', 'employee' => $em['employee']], $dateRangeParams));
                ?>
                  <tr class="clickable-row">
                    <td><a class="link-clean" style="font-weight:700;" href="<?= h($empUrl) ?>"><?= h($em['employee']) ?></a></td>
                    <td><?= (int) $em['order_cnt'] ?></td>
                    <td><?= h(fmt_wt((float) $em['avg_wt'])) ?></td>
                    <td><strong><a class="link-clean" href="<?= h($empUrl) ?>"><?= h(fmt_wt((float) $em['total_wt'])) ?></a></strong></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          <?php endif; ?>
        </div>
      </div>

    <?php else: ?>

      <div class="order-row">
        <div class="overline" style="margin-bottom:10px;">Add new design to catalog</div>
        <form method="post" enctype="multipart/form-data" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
          <input type="hidden" name="form_action" value="save_product" />
          <input type="text" name="code" placeholder="Code (e.g. AV-65)" style="width:140px;" required />
          <input type="text" name="name" placeholder="Design name" style="min-width:200px;flex:1;" required />
          <input type="text" name="factory" list="factory-suggestions" placeholder="Factory name" style="width:160px;" required />
          <input type="text" name="weights" placeholder="Weights (e.g. 100, 150, 200)" style="width:200px;" />
          <input type="file" name="photo" accept="image/*" style="font-size:12.5px;" />
          <button class="btn primary" type="submit">+ Save design</button>
        </form>
      </div>

      <table>
        <thead><tr><th>Photo</th><th>Code</th><th>Design</th><th>Factory</th><th>Weights (g)</th><th>Actions</th></tr></thead>
        <tbody>
          <?php foreach ($products as $p):
            $weights = json_decode((string) $p['weights_json'], true) ?: [];
            $imgFile = (string) ($p['image_file'] ?? '');
            $hasUploadedPhoto = $imgFile !== '' && file_exists(web_uploads_dir() . '/' . basename($imgFile));
          ?>
            <tr>
              <td style="width:54px;">
                <?php if ($hasUploadedPhoto): ?>
                  <img src="?product_img=<?= urlencode(basename($imgFile)) ?>" alt="<?= h($p['code']) ?>" style="width:42px;height:42px;object-fit:cover;border-radius:6px;border:1px solid var(--hairline);" />
                <?php else: ?>
                  <div style="width:42px;height:42px;border-radius:6px;background:var(--linen);border:1px solid var(--hairline);display:flex;align-items:center;justify-content:center;font-size:10px;color:var(--muted);font-weight:600;"><?= h(substr($p['code'], 0, 5)) ?></div>
                <?php endif; ?>
              </td>
              <td><strong><?= h($p['code']) ?></strong></td>
              <td><?= h($p['name']) ?></td>
              <td><?= h($p['factory']) ?></td>
              <td><?= h(implode(', ', $weights)) ?></td>
              <td>
                <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                  <form method="post" style="display:flex;gap:6px;align-items:center;">
                    <input type="hidden" name="form_action" value="add_weight" />
                    <input type="hidden" name="code" value="<?= h($p['code']) ?>" />
                    <input type="number" step="any" name="weight" placeholder="+ wt" style="width:76px;padding:6px 8px;" required />
                    <button class="btn" type="submit" style="padding:6px 10px;">+ Wt</button>
                  </form>
                  <details>
                    <summary class="btn" style="padding:6px 10px;list-style:none;">Edit</summary>
                    <form method="post" enctype="multipart/form-data" style="margin-top:8px;padding:10px;background:var(--canvas);border:1px solid var(--hairline);border-radius:8px;display:flex;flex-direction:column;gap:8px;min-width:260px;">
                      <input type="hidden" name="form_action" value="save_product" />
                      <input type="hidden" name="code" value="<?= h($p['code']) ?>" />
                      <input type="text" name="name" value="<?= h($p['name']) ?>" placeholder="Design name" required />
                      <input type="text" name="factory" list="factory-suggestions" value="<?= h($p['factory']) ?>" placeholder="Factory" required />
                      <input type="text" name="weights" value="<?= h(implode(', ', $weights)) ?>" placeholder="Weights comma-separated" />
                      <label style="font-size:12px;color:var(--muted);">Replace photo: <input type="file" name="photo" accept="image/*" style="font-size:12px;margin-top:4px;" /></label>
                      <button class="btn primary" type="submit">Update design</button>
                    </form>
                  </details>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>
  <?php endif; ?>
</div>
<script>
(function () {
  // Instant client-side in-order sub-search & filter
  document.querySelectorAll('[data-sub-scope]').forEach(function (bar) {
    var container = bar.closest('.order-row');
    if (!container) return;
    var rows = Array.prototype.slice.call(container.querySelectorAll('tbody tr[data-sub-row]'));
    var qEl = bar.querySelector('.sub-q');
    var stEl = bar.querySelector('.sub-status');
    var facEl = bar.querySelector('.sub-factory');
    var purEl = bar.querySelector('.sub-purity');
    var cntEl = bar.querySelector('.sub-count');

    function applySubFilter() {
      var q = qEl ? qEl.value.trim().toLowerCase() : '';
      var st = stEl ? stEl.value : '';
      var fac = facEl ? facEl.value : '';
      var pur = purEl ? purEl.value : '';
      var visible = 0;
      rows.forEach(function (r) {
        var ok = true;
        if (q && (r.getAttribute('data-text') || '').indexOf(q) === -1) ok = false;
        if (st && (r.getAttribute('data-status') || '') !== st) ok = false;
        if (fac && (r.getAttribute('data-factory') || '') !== fac) ok = false;
        if (pur && (r.getAttribute('data-purity') || '') !== pur) ok = false;
        r.style.display = ok ? '' : 'none';
        if (ok) visible++;
      });
      if (cntEl) cntEl.textContent = (visible === rows.length ? rows.length + ' items' : 'Showing ' + visible + ' of ' + rows.length);
    }

    if (qEl) qEl.addEventListener('input', applySubFilter);
    if (stEl) stEl.addEventListener('change', applySubFilter);
    if (facEl) facEl.addEventListener('change', applySubFilter);
    if (purEl) purEl.addEventListener('change', applySubFilter);
  });

  // Auto-scroll highlighted cross-linked row into view
  var firstHl = document.querySelector('tr.hl-flash');
  if (firstHl && firstHl.scrollIntoView) {
    setTimeout(function () {
      firstHl.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }, 120);
  }
})();
</script>
</body>
</html>
