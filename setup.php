<?php
declare(strict_types=1);

/**
 * One-Click Setup Wizard for Sri Mandoth Jewellers (orders.mandoth.com).
 * Automatically locks itself once config.php is created.
 */
$outsideConfigPath = dirname(__DIR__) . '/mandoth_config.php';
$configPath = __DIR__ . '/config.php';
if (file_exists($outsideConfigPath) || file_exists($configPath)) {
    header('Location: index.php');
    exit;
}

$error = '';
$done = false;
$summary = [];

$dbHost = trim((string) ($_POST['db_host'] ?? 'localhost'));
$dbName = trim((string) ($_POST['db_name'] ?? ''));
$dbUser = trim((string) ($_POST['db_user'] ?? ''));
$dbPass = (string) ($_POST['db_pass'] ?? '');
$adminUser = strtolower(trim((string) ($_POST['admin_username'] ?? 'admin')));
$adminPass = (string) ($_POST['admin_password'] ?? '');
$apiKey = trim((string) ($_POST['api_key'] ?? bin2hex(random_bytes(16))));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($dbName === '' || $dbUser === '' || $adminUser === '' || strlen($adminPass) < 4 || strlen($apiKey) < 8) {
        $error = 'Please fill in all fields (admin password min 4 chars, API key min 8 chars).';
    } else {
        try {
            // 1. Test MySQL connection
            $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $dbHost, $dbName);
            $pdo = new PDO($dsn, $dbUser, $dbPass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);

            // 2. Run schema.sql (strip SQL comment lines before splitting statements)
            $schemaSql = (string) file_get_contents(__DIR__ . '/schema.sql');
            $cleanSql = (string) preg_replace('/^\s*--.*$/m', '', $schemaSql);
            $statements = array_filter(
                array_map('trim', explode(';', $cleanSql)),
                fn($s) => $s !== ''
            );
            foreach ($statements as $sql) {
                $pdo->exec($sql);
            }

            // 3. Seed 219 products from catalog_seed.json
            $nowMs = (int) round(microtime(true) * 1000);
            $seededProducts = 0;
            $seedFile = __DIR__ . '/catalog_seed.json';
            if (file_exists($seedFile)) {
                $products = json_decode((string) file_get_contents($seedFile), true) ?: [];
                $pStmt = $pdo->prepare(
                    'INSERT INTO products (code, name, factory, weights_json, image_file, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE
                       name = VALUES(name), factory = VALUES(factory),
                       image_file = VALUES(image_file), updated_at = VALUES(updated_at)'
                );
                $pdo->beginTransaction();
                foreach ($products as $p) {
                    $code = trim((string) ($p['code'] ?? ''));
                    if ($code === '') continue;
                    $pStmt->execute([
                        $code,
                        trim((string) ($p['name'] ?? '')),
                        trim((string) ($p['factory'] ?? 'Unassigned')) ?: 'Unassigned',
                        json_encode($p['weights'] ?? []),
                        trim((string) ($p['imageFile'] ?? '')),
                        $nowMs,
                    ]);
                    $seededProducts++;
                }
                $pdo->commit();
            }

            // 4. Seed Admin user in MySQL users table (synced with Android app)
            $adminHash = hash('sha256', 'SMJ_AUTH_V1:' . $adminUser . ':' . $adminPass);
            $uStmt = $pdo->prepare(
                'INSERT INTO users
                 (username, display_name, role, password_hash, password_version, can_customer_order, can_manufacturer_order, can_order_logs, device_code, updated_at, deleted_at)
                 VALUES (?, ?, "ADMIN", ?, 1, 1, 1, 1, "ADM", ?, NULL)
                 ON DUPLICATE KEY UPDATE
                   password_hash = VALUES(password_hash), password_version = password_version + 1,
                   updated_at = VALUES(updated_at), deleted_at = NULL'
            );
            $uStmt->execute([$adminUser, 'Administrator', $adminHash, $nowMs]);

            // 5. Save config outside public_html (survives Git deploys) and mirror inside public_html if writable
            $configPhp = "<?php\nreturn " . var_export([
                'db_host' => $dbHost,
                'db_name' => $dbName,
                'db_user' => $dbUser,
                'db_pass' => $dbPass,
                'api_key' => $apiKey,
                'admin_username' => $adminUser,
                'admin_password' => $adminPass,
                'timezone' => 'Asia/Kolkata',
            ], true) . ";\n";

            $savedOutside = @file_put_contents($outsideConfigPath, $configPhp, LOCK_EX) !== false;
            $savedLocal = @file_put_contents($configPath, $configPhp, LOCK_EX) !== false;
            if (!$savedOutside && !$savedLocal) {
                throw new RuntimeException('Could not write config file. Check folder write permissions on Hostinger.');
            }

            $done = true;
            $summary = [
                'products' => $seededProducts,
                'adminUser' => $adminUser,
                'apiKey' => $apiKey,
            ];
        } catch (Throwable $e) {
            $error = 'Setup failed: ' . $e->getMessage();
        }
    }
}

function h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Sri Mandoth Jewellers — One-Click Setup</title>
<link rel="preconnect" href="https://fonts.googleapis.com" />
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@600;700&family=Plus+Jakarta+Sans:wght@400;500;600&display=swap" rel="stylesheet" />
<style>
  body { margin:0; font-family:'Plus Jakarta Sans', sans-serif; background:#F7F4EE; color:#1C1917; min-height:100vh; display:flex; align-items:center; justify-content:center; padding:24px; }
  .panel { width:100%; max-width:480px; background:#FFFDF9; border:1px solid #E2DACB; border-radius:12px; padding:30px; }
  .logo { display:block; height:60px; margin:0 auto 10px; object-fit:contain; }
  h1 { font-family:'Cormorant Garamond', serif; font-size:28px; margin:0 0 6px; text-align:center; }
  p.sub { color:#6B655D; font-size:13px; text-align:center; margin:0 0 22px; line-height:1.5; }
  label { display:block; font-size:11.5px; font-weight:600; color:#6B655D; margin:12px 0 5px; text-transform:uppercase; letter-spacing:0.08em; }
  input { width:100%; box-sizing:border-box; padding:10px 12px; border:1px solid #E2DACB; border-radius:8px; background:#FFFDF9; font-size:14px; font-family:inherit; }
  .row { display:grid; grid-template-columns:1fr 1fr; gap:10px; }
  button, a.btn { display:block; width:100%; text-align:center; text-decoration:none; box-sizing:border-box; margin-top:20px; padding:12px; border:none; border-radius:8px; background:#1C1917; color:#FFFDF9; font-weight:600; font-size:14px; cursor:pointer; }
  .err { background:#FCEEEB; color:#A63A2B; border:1px solid #A63A2B33; padding:10px 12px; border-radius:8px; font-size:13px; margin-bottom:14px; }
  .ok { background:#F3EAD8; color:#1C1917; border:1px solid #8F6B2944; padding:14px; border-radius:8px; font-size:13.5px; line-height:1.6; }
  code { background:#EFEAE0; padding:2px 6px; border-radius:4px; font-size:13px; word-break:break-all; }
</style>
</head>
<body>
  <div class="panel">
    <?php if (file_exists(__DIR__ . '/logo.png')): ?>
      <img src="logo.png" alt="Sri Mandoth Jewellers" class="logo" />
    <?php endif; ?>

    <?php if ($done): ?>
      <h1>Setup complete</h1>
      <p class="sub">Your Hostinger database, 219 products, and admin account are ready.</p>
      <div class="ok">
        <div><strong>Seeded designs:</strong> <?= (int) $summary['products'] ?></div>
        <div><strong>Admin login:</strong> <code><?= h($summary['adminUser']) ?></code></div>
        <div style="margin-top:8px;"><strong>Android App API Key (copy this into the app):</strong><br/><code><?= h($summary['apiKey']) ?></code></div>
      </div>
      <a class="btn" href="index.php">Open Management Dashboard</a>
    <?php else: ?>
      <h1>One-click setup</h1>
      <p class="sub">Enter the MySQL database details from Hostinger hPanel. This wizard will create all tables, seed all 219 designs, and save <code>config.php</code> automatically.</p>
      <?php if ($error !== ''): ?><div class="err"><?= h($error) ?></div><?php endif; ?>
      <form method="post">
        <div class="row">
          <div>
            <label for="db_host">MySQL Host</label>
            <input id="db_host" name="db_host" value="<?= h($dbHost) ?>" required />
          </div>
          <div>
            <label for="db_name">Database Name</label>
            <input id="db_name" name="db_name" value="<?= h($dbName) ?>" placeholder="u12345_orders" required />
          </div>
        </div>
        <div class="row">
          <div>
            <label for="db_user">Database Username</label>
            <input id="db_user" name="db_user" value="<?= h($dbUser) ?>" placeholder="u12345_admin" required />
          </div>
          <div>
            <label for="db_pass">Database Password</label>
            <input id="db_pass" name="db_pass" type="password" value="<?= h($dbPass) ?>" required />
          </div>
        </div>
        <div class="row">
          <div>
            <label for="admin_username">Admin Username</label>
            <input id="admin_username" name="admin_username" value="<?= h($adminUser) ?>" required />
          </div>
          <div>
            <label for="admin_password">Admin Password</label>
            <input id="admin_password" name="admin_password" type="password" placeholder="Choose password" required />
          </div>
        </div>
        <label for="api_key">Android App Sync API Key (auto-generated)</label>
        <input id="api_key" name="api_key" value="<?= h($apiKey) ?>" required />
        <button type="submit">Complete setup &amp; seed 219 designs</button>
      </form>
    <?php endif; ?>
  </div>
</body>
</html>
