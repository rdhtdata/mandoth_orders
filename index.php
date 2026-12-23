<?php
declare(strict_types=1);

session_start();
header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet');
require_once __DIR__ . '/db.php';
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
    $coiRemCol = $pdo->query("SHOW COLUMNS FROM customer_order_items LIKE 'remarks'")->fetchAll();
    if (empty($coiRemCol)) {
        $pdo->exec('ALTER TABLE customer_order_items ADD COLUMN remarks TEXT NOT NULL');
    }
    $moiRemCol = $pdo->query("SHOW COLUMNS FROM manufacturer_order_items LIKE 'remarks'")->fetchAll();
    if (empty($moiRemCol)) {
        $pdo->exec('ALTER TABLE manufacturer_order_items ADD COLUMN remarks TEXT NOT NULL');
    }
} catch (Throwable $_) {}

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
            if ($moNo !== '') {
                $pdo->prepare('UPDATE customer_orders co INNER JOIN customer_order_items coi ON coi.order_id = co.id SET co.updated_at = ? WHERE coi.compiled_mo_no = ?')->execute([$now, $moNo]);
                $pdo->prepare('UPDATE customer_order_items SET compiled_mo_no = "" WHERE compiled_mo_no = ?')->execute([$moNo]);
            }
            $pdo->prepare('DELETE moi FROM manufacturer_order_items moi INNER JOIN manufacturer_orders mo ON mo.id = moi.order_id WHERE mo.order_uuid = ?')->execute([$uuid]);
            $pdo->prepare('UPDATE manufacturer_orders SET deleted_at = ?, updated_at = ? WHERE order_uuid = ?')->execute([$now, $now, $uuid]);
            $pdo->commit();
            $flash = 'Manufacturer order deleted (linked customer items marked pending).';
        }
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

// Load tab data
$customerOrders = [];
$manufacturerOrders = [];
$products = [];
$usersList = [];
$syncLogs = [];
$allFactories = $pdo->query('SELECT DISTINCT factory FROM products WHERE factory != "" ORDER BY factory ASC')->fetchAll(PDO::FETCH_COLUMN);
$reportData = [
    'kpi' => ['orders' => 0, 'weight' => 0.0, 'wt925' => 0.0, 'wt80' => 0.0, 'sentWt' => 0.0, 'pendingWt' => 0.0, 'customers' => 0],
    'topDesigns' => [],
    'factoryWorkload' => [],
    'topCustomers' => [],
    'employeeSummary' => [],
];

if ($tab === 'customer') {
    $where = ['deleted_at IS NULL'];
    $params = [];
    if ($search !== '') {
        $where[] = '(order_no LIKE ? OR customer_name LIKE ? OR customer_phone LIKE ? OR created_by LIKE ?)';
        $like = '%' . $search . '%';
        array_push($params, $like, $like, $like, $like);
    }
    if ($fromDate !== '') {
        $where[] = 'order_date >= ?';
        $params[] = $fromDate;
    }
    if ($toDate !== '') {
        $where[] = 'order_date <= ?';
        $params[] = $toDate;
    }
    $stmt = $pdo->prepare('SELECT * FROM customer_orders WHERE ' . implode(' AND ', $where) . ' ORDER BY order_date DESC, order_time DESC, id DESC LIMIT 200');
    $stmt->execute($params);
    $customerOrders = $stmt->fetchAll();

    $itemStmt = $pdo->prepare('SELECT * FROM customer_order_items WHERE order_id = ? ORDER BY sl_no ASC');
    foreach ($customerOrders as &$co) {
        $itemStmt->execute([(int) $co['id']]);
        $co['items'] = $itemStmt->fetchAll();
    }
    unset($co);
} elseif ($tab === 'manufacturer') {
    $where = ['deleted_at IS NULL'];
    $params = [];
    if ($search !== '') {
        $where[] = '(order_no LIKE ? OR factory_name LIKE ? OR created_by LIKE ?)';
        $like = '%' . $search . '%';
        array_push($params, $like, $like, $like);
    }
    $stmt = $pdo->prepare('SELECT * FROM manufacturer_orders WHERE ' . implode(' AND ', $where) . ' ORDER BY order_date DESC, id DESC LIMIT 200');
    $stmt->execute($params);
    $manufacturerOrders = $stmt->fetchAll();

    $itemStmt = $pdo->prepare('SELECT * FROM manufacturer_order_items WHERE order_id = ? ORDER BY sl_no ASC');
    foreach ($manufacturerOrders as &$mo) {
        $itemStmt->execute([(int) $mo['id']]);
        $mo['items'] = $itemStmt->fetchAll();
    }
    unset($mo);
} elseif ($tab === 'users') {
    $usersList = $pdo->query('SELECT * FROM users WHERE deleted_at IS NULL ORDER BY role ASC, username ASC')->fetchAll();
} elseif ($tab === 'sync_logs') {
    $syncLogs = $pdo->query('SELECT * FROM sync_logs ORDER BY id DESC LIMIT 50')->fetchAll();
} elseif ($tab === 'reports') {
    $preset = $_GET['preset'] ?? '';
    if ($preset === 'today') {
        $fromDate = date('Y-m-d');
        $toDate = date('Y-m-d');
    } elseif ($preset === 'week') {
        $fromDate = date('Y-m-d', strtotime('-6 days'));
        $toDate = date('Y-m-d');
    } elseif ($preset === 'month') {
        $fromDate = date('Y-m-01');
        $toDate = date('Y-m-d');
    } elseif ($preset === '30d') {
        $fromDate = date('Y-m-d', strtotime('-29 days'));
        $toDate = date('Y-m-d');
    } elseif ($preset === 'all') {
        $fromDate = '';
        $toDate = '';
    }
    $coWhere = ['co.deleted_at IS NULL'];
    $coParams = [];
    if ($fromDate !== '') { $coWhere[] = 'co.order_date >= ?'; $coParams[] = $fromDate; }
    if ($toDate !== '') { $coWhere[] = 'co.order_date <= ?'; $coParams[] = $toDate; }
    $whereSql = implode(' AND ', $coWhere);

    $kpiStmt = $pdo->prepare("SELECT COUNT(*) AS orders, COALESCE(SUM(co.total_weight), 0) AS wt, COUNT(DISTINCT LOWER(TRIM(co.customer_name))) AS customers FROM customer_orders co WHERE {$whereSql}");
    $kpiStmt->execute($coParams);
    $kpiRow = $kpiStmt->fetch();

    $splitStmt = $pdo->prepare(
        "SELECT
            COALESCE(SUM(CASE WHEN coi.purity LIKE '92.5%' THEN coi.total_weight ELSE 0 END), 0) AS wt925,
            COALESCE(SUM(CASE WHEN coi.purity LIKE '80%' THEN coi.total_weight ELSE 0 END), 0) AS wt80,
            COALESCE(SUM(CASE WHEN coi.compiled_mo_no != '' THEN coi.total_weight ELSE 0 END), 0) AS sent_wt,
            COALESCE(SUM(CASE WHEN coi.compiled_mo_no = '' THEN coi.total_weight ELSE 0 END), 0) AS pending_wt
         FROM customer_order_items coi
         INNER JOIN customer_orders co ON co.id = coi.order_id
         WHERE {$whereSql}"
    );
    $splitStmt->execute($coParams);
    $splitRow = $splitStmt->fetch();

    $reportData['kpi'] = [
        'orders' => (int) ($kpiRow['orders'] ?? 0),
        'weight' => (float) ($kpiRow['wt'] ?? 0),
        'customers' => (int) ($kpiRow['customers'] ?? 0),
        'wt925' => (float) ($splitRow['wt925'] ?? 0),
        'wt80' => (float) ($splitRow['wt80'] ?? 0),
        'sentWt' => (float) ($splitRow['sent_wt'] ?? 0),
        'pendingWt' => (float) ($splitRow['pending_wt'] ?? 0),
    ];

    $tdStmt = $pdo->prepare(
        "SELECT coi.product_code, MAX(coi.product_name) AS product_name, MAX(coi.factory) AS factory,
                SUM(coi.quantity) AS total_qty, SUM(coi.total_weight) AS total_wt, COUNT(DISTINCT co.id) AS order_cnt
         FROM customer_order_items coi
         INNER JOIN customer_orders co ON co.id = coi.order_id
         WHERE {$whereSql}
         GROUP BY coi.product_code
         ORDER BY total_wt DESC, total_qty DESC
         LIMIT 25"
    );
    $tdStmt->execute($coParams);
    $reportData['topDesigns'] = $tdStmt->fetchAll();

    $fwStmt = $pdo->prepare(
        "SELECT coi.factory,
                SUM(coi.quantity) AS total_qty,
                SUM(coi.total_weight) AS total_wt,
                SUM(CASE WHEN coi.compiled_mo_no != '' THEN coi.total_weight ELSE 0 END) AS sent_wt,
                SUM(CASE WHEN coi.compiled_mo_no = '' THEN coi.total_weight ELSE 0 END) AS pending_wt,
                COUNT(DISTINCT co.id) AS order_cnt
         FROM customer_order_items coi
         INNER JOIN customer_orders co ON co.id = coi.order_id
         WHERE {$whereSql}
         GROUP BY coi.factory
         ORDER BY total_wt DESC"
    );
    $fwStmt->execute($coParams);
    $reportData['factoryWorkload'] = $fwStmt->fetchAll();

    $tcStmt = $pdo->prepare(
        "SELECT MAX(co.customer_name) AS customer_name, MAX(co.customer_phone) AS customer_phone,
                COUNT(*) AS order_cnt, SUM(co.total_weight) AS total_wt, MAX(co.order_date) AS last_date
         FROM customer_orders co
         WHERE {$whereSql}
         GROUP BY LOWER(TRIM(co.customer_name))
         ORDER BY total_wt DESC
         LIMIT 25"
    );
    $tcStmt->execute($coParams);
    $reportData['topCustomers'] = $tcStmt->fetchAll();

    $empStmt = $pdo->prepare(
        "SELECT IF(TRIM(co.created_by) = '', 'Unassigned', TRIM(co.created_by)) AS employee,
                COUNT(*) AS order_cnt, SUM(co.total_weight) AS total_wt, AVG(co.total_weight) AS avg_wt
         FROM customer_orders co
         WHERE {$whereSql}
         GROUP BY employee
         ORDER BY total_wt DESC"
    );
    $empStmt->execute($coParams);
    $reportData['employeeSummary'] = $empStmt->fetchAll();
} else {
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
  input[type=text], input[type=date], input[type=number] { padding:9px 12px; border:1px solid var(--hairline); border-radius:8px; background:var(--paper); font-family:inherit; font-size:13.5px; }
  .btn { padding:9px 14px; border-radius:8px; border:1px solid var(--hairline); background:var(--paper); color:var(--ink); font-size:13px; font-weight:600; cursor:pointer; text-decoration:none; display:inline-block; }
  .btn.primary { background:var(--ink); color:var(--paper); border-color:var(--ink); }
  .btn.danger { color:var(--err); }
  .flash { background:var(--gold-wash); border:1px solid #8F6B2944; color:var(--ink); padding:11px 14px; border-radius:8px; margin-bottom:16px; font-size:13.5px; }
  .ledger { background:var(--paper); border:1px solid var(--hairline); border-radius:12px; overflow:hidden; }
  .order-row { border-bottom:1px solid var(--hairline); padding:14px 18px; }
  .order-row:last-child { border-bottom:none; }
  .order-head { display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; }
  .tag { display:inline-block; background:var(--gold-wash); color:var(--gold); border:1px solid #8F6B2944; padding:2px 8px; border-radius:4px; font-size:12px; font-weight:600; }
  .meta { font-size:12.5px; color:var(--muted); margin-top:4px; }
  table { width:100%; border-collapse:collapse; margin-top:10px; font-size:13px; }
  th, td { text-align:left; padding:7px 8px; border-top:1px solid var(--hairline); }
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

  <div class="tabs">
    <a class="tab <?= $tab === 'customer' ? 'active' : '' ?>" href="?tab=customer">Customer orders (<?= $totalCo ?>)</a>
    <a class="tab <?= $tab === 'manufacturer' ? 'active' : '' ?>" href="?tab=manufacturer">Manufacturer orders (<?= $totalMo ?>)</a>
    <a class="tab <?= $tab === 'reports' ? 'active' : '' ?>" href="?tab=reports&preset=month">Reports &amp; analytics</a>
    <a class="tab <?= $tab === 'products' ? 'active' : '' ?>" href="?tab=products">Catalog &amp; weights (<?= $totalProd ?>)</a>
    <a class="tab <?= $tab === 'users' ? 'active' : '' ?>" href="?tab=users">Users &amp; logins (<?= $totalUsers ?>)</a>
    <a class="tab <?= $tab === 'sync_logs' ? 'active' : '' ?>" href="?tab=sync_logs">Sync history (<?= $totalSyncLogs ?>/50)</a>
  </div>

  <?php if ($tab !== 'reports'): ?>
  <form class="toolbar" method="get">
    <input type="hidden" name="tab" value="<?= h($tab) ?>" />
    <input type="text" name="q" value="<?= h($search) ?>" placeholder="Search order #, customer, factory, code..." style="min-width:260px;flex:1;" />
    <?php if ($tab === 'customer'): ?>
      <input type="date" name="from" value="<?= h($fromDate) ?>" title="From date" />
      <input type="date" name="to" value="<?= h($toDate) ?>" title="To date" />
    <?php endif; ?>
    <button class="btn primary" type="submit">Filter</button>
    <a class="btn" href="?tab=<?= h($tab) ?>">Reset</a>
  </form>
  <?php else: ?>
  <form class="toolbar" method="get">
    <input type="hidden" name="tab" value="reports" />
    <a class="btn <?= ($_GET['preset'] ?? '') === 'today' ? 'primary' : '' ?>" href="?tab=reports&preset=today">Today</a>
    <a class="btn <?= ($_GET['preset'] ?? '') === 'week' ? 'primary' : '' ?>" href="?tab=reports&preset=week">This week</a>
    <a class="btn <?= ($_GET['preset'] ?? '') === 'month' ? 'primary' : '' ?>" href="?tab=reports&preset=month">This month</a>
    <a class="btn <?= ($_GET['preset'] ?? '') === '30d' ? 'primary' : '' ?>" href="?tab=reports&preset=30d">Last 30 days</a>
    <a class="btn <?= ($_GET['preset'] ?? '') === 'all' ? 'primary' : '' ?>" href="?tab=reports&preset=all">All time</a>
    <input type="date" name="from" value="<?= h($fromDate) ?>" title="From date" />
    <input type="date" name="to" value="<?= h($toDate) ?>" title="To date" />
    <button class="btn primary" type="submit">Apply range</button>
  </form>
  <?php endif; ?>

  <div class="ledger">
    <?php if ($tab === 'customer'): ?>
      <?php if (empty($customerOrders)): ?>
        <div class="order-row" style="color:var(--muted);">No synced customer orders match this filter.</div>
      <?php endif; ?>
      <?php foreach ($customerOrders as $co): ?>
        <div class="order-row">
          <div class="order-head">
            <div>
              <span class="tag"><?= h($co['order_no']) ?></span>
              <strong style="margin-left:8px;font-size:15px;"><?= h($co['customer_name']) ?></strong>
              <?php if ($co['customer_phone'] !== ''): ?>
                <span style="color:var(--muted);font-size:13px;margin-left:6px;"><?= h($co['customer_phone']) ?></span>
              <?php endif; ?>
              <div class="meta">
                <?= h($co['order_date']) ?> at <?= h($co['order_time']) ?>
                <?php if ($co['created_by'] !== ''): ?> • Created by <strong><?= h($co['created_by']) ?></strong><?php endif; ?>
                <?php if (!empty($co['updated_by'])): ?> • Last edited by <strong style="color:var(--gold);"><?= h((string) $co['updated_by']) ?></strong><?php endif; ?>
                <?php if ($co['device_code'] !== ''): ?> (Device <?= h($co['device_code']) ?>)<?php endif; ?>
                <?php if ($co['notes'] !== ''): ?> • Note: <?= h($co['notes']) ?><?php endif; ?>
              </div>
            </div>
            <div style="display:flex;align-items:center;gap:12px;">
              <strong style="color:var(--gold);font-size:16px;"><?= h(fmt_wt((float) $co['total_weight'])) ?></strong>
              <form method="post" onsubmit="return confirm('Delete order <?= h($co['order_no']) ?> permanently?');">
                <input type="hidden" name="form_action" value="delete_customer_order" />
                <input type="hidden" name="order_uuid" value="<?= h($co['order_uuid']) ?>" />
                <button class="btn danger" type="submit">Delete</button>
              </form>
            </div>
          </div>
          <?php if (!empty($co['items'])): ?>
            <table>
              <thead><tr><th>SL</th><th>Code</th><th>Design</th><th>Factory</th><th>Weight</th><th>Qty</th><th>Purity</th><th>Total Wt</th><th>Factory status</th></tr></thead>
              <tbody>
                <?php foreach ($co['items'] as $it):
                  $moRef = trim((string) ($it['compiled_mo_no'] ?? ''));
                ?>
                  <tr>
                    <td><?= (int) $it['sl_no'] ?></td>
                    <td><strong><?= h($it['product_code']) ?></strong></td>
                    <td>
                      <?= h($it['product_name']) ?>
                      <?php if (!empty($it['remarks'])): ?>
                        <div style="font-size:11.5px;color:var(--gold);font-weight:600;margin-top:2px;">Remark: <?= h((string) $it['remarks']) ?></div>
                      <?php endif; ?>
                    </td>
                    <td><?= h($it['factory']) ?></td>
                    <td><?= h(fmt_wt((float) $it['weight'])) ?></td>
                    <td><?= (int) $it['quantity'] ?></td>
                    <td><?= h($it['purity']) ?></td>
                    <td><strong><?= h(fmt_wt((float) $it['total_weight'])) ?></strong></td>
                    <td>
                      <?php if ($moRef !== ''): ?>
                        <span style="display:inline-block;background:#E8F4EC;color:#2D6A4F;border:1px solid #2D6A4F33;padding:2px 7px;border-radius:4px;font-size:11.5px;font-weight:600;">Sent (<?= h($moRef) ?>)</span>
                      <?php else: ?>
                        <span style="display:inline-block;background:var(--gold-wash);color:var(--gold);padding:2px 7px;border-radius:4px;font-size:11.5px;font-weight:600;">Pending</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>

    <?php elseif ($tab === 'manufacturer'): ?>
      <?php if (empty($manufacturerOrders)): ?>
        <div class="order-row" style="color:var(--muted);">No synced manufacturer orders match this filter.</div>
      <?php endif; ?>
      <?php foreach ($manufacturerOrders as $mo): ?>
        <div class="order-row">
          <div class="order-head">
            <div>
              <span class="tag"><?= h($mo['order_no']) ?></span>
              <strong style="margin-left:8px;font-size:15px;"><?= h($mo['factory_name']) ?></strong>
              <div class="meta">
                <?= h($mo['order_date']) ?>
                <?php if ($mo['source_dates'] !== ''): ?> • Customer dates: <?= h($mo['source_dates']) ?><?php endif; ?>
                <?php if ($mo['created_by'] !== ''): ?> • By <?= h($mo['created_by']) ?><?php endif; ?>
              </div>
            </div>
            <div style="display:flex;align-items:center;gap:12px;">
              <strong style="color:var(--gold);font-size:16px;"><?= h(fmt_wt((float) $mo['total_weight'])) ?></strong>
              <form method="post" onsubmit="return confirm('Delete factory order <?= h($mo['order_no']) ?>?');">
                <input type="hidden" name="form_action" value="delete_manufacturer_order" />
                <input type="hidden" name="order_uuid" value="<?= h($mo['order_uuid']) ?>" />
                <button class="btn danger" type="submit">Delete</button>
              </form>
            </div>
          </div>
          <?php if (!empty($mo['items'])): ?>
            <table>
              <thead><tr><th>SL</th><th>Code</th><th>Design</th><th>Weight</th><th>Qty</th><th>Purity</th><th>Total Wt</th><th>Ref Orders</th></tr></thead>
              <tbody>
                <?php foreach ($mo['items'] as $it): ?>
                  <tr>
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
                    <td><?= h($it['source_order_nos']) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>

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
    ?>
      <div class="order-row" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:16px;">
        <div>
          <div class="overline">Orders booked</div>
          <div style="font-family:'Cormorant Garamond',serif;font-size:28px;font-weight:600;"><?= (int) $kpi['orders'] ?></div>
          <div class="meta"><?= (int) $kpi['customers'] ?> active customers</div>
        </div>
        <div>
          <div class="overline">Total weight</div>
          <div style="font-family:'Cormorant Garamond',serif;font-size:28px;font-weight:600;color:var(--gold);"><?= h(fmt_wt($kpi['weight'])) ?></div>
          <div class="meta">92.5%: <?= h(fmt_wt($kpi['wt925'])) ?> • 80%: <?= h(fmt_wt($kpi['wt80'])) ?></div>
        </div>
        <div>
          <div class="overline">Sent to factory</div>
          <div style="font-family:'Cormorant Garamond',serif;font-size:28px;font-weight:600;color:#2D6A4F;"><?= h(fmt_wt($kpi['sentWt'])) ?></div>
          <div class="meta">Compiled into factory sheets</div>
        </div>
        <div>
          <div class="overline">Pending factory</div>
          <div style="font-family:'Cormorant Garamond',serif;font-size:28px;font-weight:600;"><?= h(fmt_wt($kpi['pendingWt'])) ?></div>
          <div class="meta">Not yet sent to workshop</div>
        </div>
      </div>

      <div class="order-row">
        <div class="overline" style="margin-bottom:8px;">Top-selling designs</div>
        <?php if (empty($reportData['topDesigns'])): ?>
          <div class="meta">No order data in this period.</div>
        <?php else: ?>
          <table>
            <thead><tr><th>#</th><th>Code</th><th>Design</th><th>Factory</th><th>Pieces</th><th>Orders</th><th>Total Wt</th></tr></thead>
            <tbody>
              <?php foreach ($reportData['topDesigns'] as $idx => $d): ?>
                <tr>
                  <td><?= $idx + 1 ?></td>
                  <td><strong><?= h($d['product_code']) ?></strong></td>
                  <td><?= h($d['product_name']) ?></td>
                  <td><?= h($d['factory']) ?></td>
                  <td><?= (int) $d['total_qty'] ?></td>
                  <td><?= (int) $d['order_cnt'] ?></td>
                  <td><strong><?= h(fmt_wt((float) $d['total_wt'])) ?></strong></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>

      <div class="order-row">
        <div class="overline" style="margin-bottom:8px;">Factory workload</div>
        <?php if (empty($reportData['factoryWorkload'])): ?>
          <div class="meta">No factory workload data in this period.</div>
        <?php else: ?>
          <table>
            <thead><tr><th>Factory</th><th>Orders</th><th>Pieces</th><th>Sent to factory</th><th>Pending</th><th>Total Wt</th></tr></thead>
            <tbody>
              <?php foreach ($reportData['factoryWorkload'] as $fw): ?>
                <tr>
                  <td><strong><?= h($fw['factory']) ?></strong></td>
                  <td><?= (int) $fw['order_cnt'] ?></td>
                  <td><?= (int) $fw['total_qty'] ?></td>
                  <td style="color:#2D6A4F;"><?= h(fmt_wt((float) $fw['sent_wt'])) ?></td>
                  <td style="color:var(--gold);"><?= h(fmt_wt((float) $fw['pending_wt'])) ?></td>
                  <td><strong><?= h(fmt_wt((float) $fw['total_wt'])) ?></strong></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>

      <div class="order-row" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(360px,1fr));gap:24px;">
        <div>
          <div class="overline" style="margin-bottom:8px;">Top customers</div>
          <?php if (empty($reportData['topCustomers'])): ?>
            <div class="meta">No customer bookings in this period.</div>
          <?php else: ?>
            <table>
              <thead><tr><th>Customer</th><th>Orders</th><th>Last order</th><th>Total Wt</th></tr></thead>
              <tbody>
                <?php foreach ($reportData['topCustomers'] as $tc): ?>
                  <tr>
                    <td><strong><?= h($tc['customer_name']) ?></strong><?= $tc['customer_phone'] !== '' ? '<div class="meta">' . h($tc['customer_phone']) . '</div>' : '' ?></td>
                    <td><?= (int) $tc['order_cnt'] ?></td>
                    <td><?= h($tc['last_date']) ?></td>
                    <td><strong><?= h(fmt_wt((float) $tc['total_wt'])) ?></strong></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          <?php endif; ?>
        </div>

        <div>
          <div class="overline" style="margin-bottom:8px;">Employee booking summary</div>
          <?php if (empty($reportData['employeeSummary'])): ?>
            <div class="meta">No employee bookings in this period.</div>
          <?php else: ?>
            <table>
              <thead><tr><th>Employee</th><th>Orders</th><th>Avg order</th><th>Total Wt</th></tr></thead>
              <tbody>
                <?php foreach ($reportData['employeeSummary'] as $em): ?>
                  <tr>
                    <td><strong><?= h($em['employee']) ?></strong></td>
                    <td><?= (int) $em['order_cnt'] ?></td>
                    <td><?= h(fmt_wt((float) $em['avg_wt'])) ?></td>
                    <td><strong><?= h(fmt_wt((float) $em['total_wt'])) ?></strong></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          <?php endif; ?>
        </div>
      </div>

    <?php else: ?>
      <datalist id="factory-suggestions">
        <?php foreach ($allFactories as $fac): ?>
          <option value="<?= h((string) $fac) ?>"></option>
        <?php endforeach; ?>
      </datalist>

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
</div>
</body>
</html>
