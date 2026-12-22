<?php
declare(strict_types=1);

session_start();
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
} catch (Throwable $_) {}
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
            $pdo->prepare('DELETE moi FROM manufacturer_order_items moi INNER JOIN manufacturer_orders mo ON mo.id = moi.order_id WHERE mo.order_uuid = ?')->execute([$uuid]);
            $pdo->prepare('UPDATE manufacturer_orders SET deleted_at = ?, updated_at = ? WHERE order_uuid = ?')->execute([$now, $now, $uuid]);
            $pdo->commit();
            $flash = 'Manufacturer order deleted.';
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
    fputcsv($out, ['Order No', 'Order Date', 'Order Time', 'Customer Name', 'Phone', 'Employee', 'Device', 'SL No', 'Code', 'Product Name', 'Factory', 'Weight (g)', 'Qty', 'Purity', 'Total Wt (g)']);
    $sql = 'SELECT co.*, coi.sl_no, coi.product_code, coi.product_name, coi.factory, coi.weight, coi.quantity, coi.purity, coi.total_weight AS item_total
            FROM customer_orders co
            LEFT JOIN customer_order_items coi ON coi.order_id = co.id
            WHERE co.deleted_at IS NULL
            ORDER BY co.order_date DESC, co.order_time DESC, coi.sl_no ASC';
    foreach ($pdo->query($sql) as $r) {
        fputcsv($out, [
            $r['order_no'], $r['order_date'], $r['order_time'], $r['customer_name'], $r['customer_phone'],
            $r['created_by'], $r['device_code'], $r['sl_no'], $r['product_code'], $r['product_name'],
            $r['factory'], $r['weight'], $r['quantity'], $r['purity'], $r['item_total'],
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
    <a class="tab <?= $tab === 'products' ? 'active' : '' ?>" href="?tab=products">Catalog &amp; weights (<?= $totalProd ?>)</a>
    <a class="tab <?= $tab === 'users' ? 'active' : '' ?>" href="?tab=users">Users &amp; logins (<?= $totalUsers ?>)</a>
    <a class="tab <?= $tab === 'sync_logs' ? 'active' : '' ?>" href="?tab=sync_logs">Sync history (<?= $totalSyncLogs ?>/50)</a>
  </div>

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
                <?php if ($co['created_by'] !== ''): ?> • By <?= h($co['created_by']) ?><?php endif; ?>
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
              <thead><tr><th>SL</th><th>Code</th><th>Design</th><th>Factory</th><th>Weight</th><th>Qty</th><th>Purity</th><th>Total Wt</th></tr></thead>
              <tbody>
                <?php foreach ($co['items'] as $it): ?>
                  <tr>
                    <td><?= (int) $it['sl_no'] ?></td>
                    <td><strong><?= h($it['product_code']) ?></strong></td>
                    <td><?= h($it['product_name']) ?></td>
                    <td><?= h($it['factory']) ?></td>
                    <td><?= h(fmt_wt((float) $it['weight'])) ?></td>
                    <td><?= (int) $it['quantity'] ?></td>
                    <td><?= h($it['purity']) ?></td>
                    <td><strong><?= h(fmt_wt((float) $it['total_weight'])) ?></strong></td>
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
                    <td><?= h($it['product_name']) ?></td>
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

    <?php else: ?>
      <table>
        <thead><tr><th>Code</th><th>Design</th><th>Factory</th><th>Weights (g)</th><th>Add weight</th></tr></thead>
        <tbody>
          <?php foreach ($products as $p):
            $weights = json_decode((string) $p['weights_json'], true) ?: [];
          ?>
            <tr>
              <td><strong><?= h($p['code']) ?></strong></td>
              <td><?= h($p['name']) ?></td>
              <td><?= h($p['factory']) ?></td>
              <td><?= h(implode(', ', $weights)) ?></td>
              <td>
                <form method="post" style="display:flex;gap:6px;align-items:center;">
                  <input type="hidden" name="form_action" value="add_weight" />
                  <input type="hidden" name="code" value="<?= h($p['code']) ?>" />
                  <input type="number" step="any" name="weight" placeholder="e.g. 350" style="width:90px;padding:6px 8px;" required />
                  <button class="btn" type="submit">+ Add</button>
                </form>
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
