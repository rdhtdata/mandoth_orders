<?php
declare(strict_types=1);

/**
 * Dedicated Factories page, Customers page, and shared Customer Order Ledger renderer.
 */

function render_date_presets(string $tab, array $keepParams, string $activePreset): void {
    $presets = [
        'today' => 'Today',
        'week' => 'This week',
        'month' => 'This month',
        '30d' => 'Last 30 days',
        'all' => 'All time',
    ];
    echo '<div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">';
    foreach ($presets as $key => $label) {
        $p = array_merge($keepParams, ['tab' => $tab, 'preset' => $key]);
        unset($p['from'], $p['to']);
        $cls = $activePreset === $key ? 'btn primary' : 'btn';
        echo '<a class="' . $cls . '" style="padding:6px 11px;font-size:12.5px;" href="' . h(build_url($p)) . '">' . h($label) . '</a>';
    }
    echo '</div>';
}

function render_summary_strip(array $summary): void {
    ?>
    <div class="order-row kpi-grid" style="background:var(--canvas);">
      <div>
        <div class="overline">Matching orders</div>
        <div class="kpi-num"><?= (int) $summary['orders'] ?></div>
        <div class="meta"><?= (int) $summary['items'] ?> lines • <?= (int) $summary['qty'] ?> pcs</div>
      </div>
      <div>
        <div class="overline">Total weight</div>
        <div class="kpi-num" style="color:var(--gold);"><?= h(fmt_wt((float) $summary['total_wt'])) ?></div>
        <div class="meta">92.5%: <?= h(fmt_wt((float) $summary['wt925'])) ?> • 80%: <?= h(fmt_wt((float) $summary['wt80'])) ?></div>
      </div>
      <div>
        <div class="overline">Sent to factory</div>
        <div class="kpi-num" style="color:#2D6A4F;"><?= h(fmt_wt((float) $summary['sent_wt'])) ?></div>
        <div class="meta"><?= $summary['manual_wt'] > 0 ? 'Includes ' . h(fmt_wt((float) $summary['manual_wt'])) . ' manual exc.' : 'Verified in active MOs' ?></div>
      </div>
      <div>
        <div class="overline">Pending factory</div>
        <div class="kpi-num" style="color:<?= $summary['pending_wt'] > 0 ? 'var(--gold)' : 'var(--ink)' ?>;"><?= h(fmt_wt((float) $summary['pending_wt'])) ?></div>
        <div class="meta">
          <?php if ((int) $summary['discrepancy_cnt'] > 0): ?>
            <span style="color:var(--err);font-weight:600;"><?= (int) $summary['discrepancy_cnt'] ?> discrepancy item(s)</span>
          <?php else: ?>
            Not yet sent to workshop
          <?php endif; ?>
        </div>
      </div>
    </div>
    <?php
}

function render_customer_orders_list(
    array $orders,
    array $flatItems,
    string $viewMode,
    array $allMoNos,
    string $currentUrl,
    bool $matchingOnly
): void {
    if (empty($orders)) {
        echo '<div class="order-row" style="color:var(--muted);">No orders or line items match these filters.</div>';
        return;
    }

    if ($viewMode === 'flat') {
        ?>
        <div style="overflow-x:auto;">
          <table>
            <thead>
              <tr>
                <th>Date</th><th>Order #</th><th>Customer</th><th>Code</th><th>Design</th>
                <th>Factory</th><th>Wt</th><th>Qty</th><th>Purity</th><th>Total Wt</th><th>Factory status</th><th>Action</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($flatItems as $row):
                $co = $row['order'];
                $it = $row['item'];
                $st = $it['_status'];
              ?>
                <tr>
                  <td style="white-space:nowrap;"><?= h($co['order_date']) ?></td>
                  <td><a class="tag" style="text-decoration:none;" href="<?= h(build_url(['tab' => 'customer', 'q' => $co['order_no']])) ?>"><?= h($co['order_no']) ?></a></td>
                  <td><a class="link-clean" href="<?= h(build_url(['tab' => 'customers', 'customer' => $co['customer_name']])) ?>"><?= h($co['customer_name']) ?></a></td>
                  <td><strong><?= h($it['product_code']) ?></strong></td>
                  <td>
                    <?= h($it['product_name']) ?>
                    <?php if (!empty($it['remarks'])): ?>
                      <div style="font-size:11.5px;color:var(--gold);font-weight:600;">Remark: <?= h((string) $it['remarks']) ?></div>
                    <?php endif; ?>
                  </td>
                  <td><a class="link-clean" href="<?= h(build_url(['tab' => 'factories', 'factory' => $it['factory']])) ?>"><?= h($it['factory']) ?></a></td>
                  <td><?= h(fmt_wt((float) $it['weight'])) ?></td>
                  <td><?= (int) $it['quantity'] ?></td>
                  <td><?= h($it['purity']) ?></td>
                  <td><strong><?= h(fmt_wt((float) $it['total_weight'])) ?></strong></td>
                  <td><?= render_status_badge($st, (string) $co['order_no'], (string) $it['product_code']) ?></td>
                  <td>
                    <div style="display:flex;gap:6px;align-items:center;">
                      <?php render_quick_status_popover($it, $allMoNos, $currentUrl); ?>
                      <a class="btn-mini" href="<?= h(build_url(['edit_co' => $co['order_uuid'], 'return_url' => $currentUrl])) ?>">Edit</a>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?php
        return;
    }

    foreach ($orders as $co):
        $totalCnt = (int) ($co['_total_items_count'] ?? count($co['items']));
        $shownCnt = count($co['items']);
    ?>
      <div class="order-row">
        <div class="order-head">
          <div>
            <span class="tag"><?= h($co['order_no']) ?></span>
            <a class="link-clean" style="margin-left:8px;font-size:15px;font-weight:700;" href="<?= h(build_url(['tab' => 'customers', 'customer' => $co['customer_name']])) ?>"><?= h($co['customer_name']) ?></a>
            <?php if ($co['customer_phone'] !== ''): ?>
              <span style="color:var(--muted);font-size:13px;margin-left:6px;"><?= h($co['customer_phone']) ?></span>
            <?php endif; ?>
            <?php if ((int) ($co['_discrepancy_count'] ?? 0) > 0): ?>
              <span class="badge badge-err" style="margin-left:6px;"><?= (int) $co['_discrepancy_count'] ?> Discrepancy</span>
            <?php elseif ((int) ($co['_pending_count'] ?? 0) > 0): ?>
              <span class="badge badge-pending" style="margin-left:6px;"><?= (int) $co['_pending_count'] ?> Pending</span>
            <?php else: ?>
              <span class="badge badge-sent" style="margin-left:6px;">All Sent</span>
            <?php endif; ?>
            <div class="meta">
              <?= h($co['order_date']) ?> at <?= h($co['order_time']) ?>
              <?php if ($co['created_by'] !== ''): ?> • Created by <strong><?= h($co['created_by']) ?></strong><?php endif; ?>
              <?php if (!empty($co['updated_by'])): ?> • Last edited by <strong style="color:var(--gold);"><?= h((string) $co['updated_by']) ?></strong><?php endif; ?>
              <?php if ($co['device_code'] !== ''): ?> (Device <?= h($co['device_code']) ?>)<?php endif; ?>
              <?php if ($co['notes'] !== ''): ?> • Note: <?= h($co['notes']) ?><?php endif; ?>
              <?php if ($matchingOnly && $shownCnt < $totalCnt): ?>
                • <strong style="color:var(--gold);">Showing <?= $shownCnt ?> of <?= $totalCnt ?> matching items</strong>
              <?php endif; ?>
            </div>
          </div>
          <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
            <strong style="color:var(--gold);font-size:16px;"><?= h(fmt_wt((float) $co['total_weight'])) ?></strong>
            <a class="btn" style="padding:6px 11px;font-size:12.5px;" href="<?= h(build_url(['edit_co' => $co['order_uuid'], 'return_url' => $currentUrl])) ?>">Edit / Exception</a>
            <form method="post" action="<?= h($currentUrl) ?>" onsubmit="return confirm('Delete order <?= h($co['order_no']) ?> permanently?');" style="margin:0;">
              <input type="hidden" name="form_action" value="delete_customer_order" />
              <input type="hidden" name="order_uuid" value="<?= h($co['order_uuid']) ?>" />
              <button class="btn danger" style="padding:6px 11px;font-size:12.5px;" type="submit">Delete</button>
            </form>
          </div>
        </div>
        <?php if (!empty($co['items'])):
          $hlMo = strtolower(trim((string) ($_GET['highlight_mo'] ?? '')));
          $hlCode = normalize_product_code((string) ($_GET['highlight_code'] ?? ''));
          $orderFacs = array_values(array_unique(array_filter(array_map(static fn($x): string => trim((string) ($x['factory'] ?? '')), $co['items']))));
          sort($orderFacs);
        ?>
          <div class="sub-filter-bar" data-sub-scope>
            <input type="text" class="sub-q" placeholder="Search inside <?= h($co['order_no']) ?> (code, design, factory, remark, MO #)..." />
            <select class="sub-status">
              <option value="">All statuses</option>
              <option value="pending">Pending</option>
              <option value="sent_mo">Sent (MO)</option>
              <option value="manual">Manual Exc.</option>
              <option value="discrepancy">Discrepancy</option>
            </select>
            <?php if (count($orderFacs) > 1): ?>
              <select class="sub-factory">
                <option value="">All factories</option>
                <?php foreach ($orderFacs as $of): ?>
                  <option value="<?= h(strtolower($of)) ?>"><?= h($of) ?></option>
                <?php endforeach; ?>
              </select>
            <?php endif; ?>
            <select class="sub-purity">
              <option value="">All purities</option>
              <option value="92.5">92.5%</option>
              <option value="80">80%</option>
            </select>
            <span class="sub-count meta" style="margin:0;white-space:nowrap;"><?= count($co['items']) ?> items</span>
          </div>
          <div style="overflow-x:auto;">
            <table>
              <thead>
                <tr><th>SL</th><th>Code</th><th>Design</th><th>Factory</th><th>Weight</th><th>Qty</th><th>Purity</th><th>Total Wt</th><th>Factory status</th><th>Exception</th></tr>
              </thead>
              <tbody>
                <?php foreach ($co['items'] as $it):
                  $st = $it['_status'];
                  $rowMoLow = strtolower($st['mo_no'] !== '' ? $st['mo_no'] : $st['stale_mo_no']);
                  $rowCodeNorm = normalize_product_code((string) $it['product_code']);
                  $isHl = ($hlMo !== '' && str_contains($rowMoLow, $hlMo) && ($hlCode === '' || $rowCodeNorm === $hlCode));
                  $searchBlob = strtolower(
                    $it['product_code'] . ' ' . $it['product_name'] . ' ' . $it['factory'] . ' ' .
                    ($it['remarks'] ?? '') . ' ' . $st['mo_no'] . ' ' . $st['stale_mo_no'] . ' ' . $it['weight']
                  );
                ?>
                  <tr class="<?= $isHl ? 'hl-flash' : '' ?>"
                      data-sub-row="1"
                      data-text="<?= h($searchBlob) ?>"
                      data-status="<?= h($st['status']) ?>"
                      data-factory="<?= h(strtolower(trim((string) $it['factory']))) ?>"
                      data-purity="<?= h(str_starts_with((string) $it['purity'], '92.5') ? '92.5' : (str_starts_with((string) $it['purity'], '80') ? '80' : strtolower((string) $it['purity']))) ?>">
                    <td><?= (int) $it['sl_no'] ?></td>
                    <td><strong><?= h($it['product_code']) ?></strong></td>
                    <td>
                      <?= h($it['product_name']) ?>
                      <?php if (!empty($it['remarks'])): ?>
                        <div style="font-size:11.5px;color:var(--gold);font-weight:600;margin-top:2px;">Remark: <?= h((string) $it['remarks']) ?></div>
                      <?php endif; ?>
                    </td>
                    <td><a class="link-clean" href="<?= h(build_url(['tab' => 'factories', 'factory' => $it['factory']])) ?>"><?= h($it['factory']) ?></a></td>
                    <td><?= h(fmt_wt((float) $it['weight'])) ?></td>
                    <td><?= (int) $it['quantity'] ?></td>
                    <td><?= h($it['purity']) ?></td>
                    <td><strong><?= h(fmt_wt((float) $it['total_weight'])) ?></strong></td>
                    <td><?= render_status_badge($st, (string) $co['order_no'], (string) $it['product_code']) ?></td>
                    <td><?php render_quick_status_popover($it, $allMoNos, $currentUrl); ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>
    <?php
    endforeach;
}

function render_factories_tab(PDO $pdo, array $moIndex, array $opts): void {
    $selectedFactory = trim((string) ($_GET['factory'] ?? ''));
    $preset = trim((string) ($_GET['preset'] ?? ''));
    [$fromDate, $toDate, $activePreset] = compute_preset_dates($preset, trim((string) ($_GET['from'] ?? '')), trim((string) ($_GET['to'] ?? '')));

    $filters = [
        'q' => trim((string) ($_GET['q'] ?? '')),
        'from' => $fromDate,
        'to' => $toDate,
        'factory' => $selectedFactory,
        'customer' => trim((string) ($_GET['customer'] ?? '')),
        'product' => trim((string) ($_GET['product'] ?? '')),
        'purity' => trim((string) ($_GET['purity'] ?? '')),
        'status' => trim((string) ($_GET['status'] ?? 'all')) ?: 'all',
        'employee' => trim((string) ($_GET['employee'] ?? '')),
        'mo_no' => trim((string) ($_GET['mo_no'] ?? '')),
        'min_wt' => trim((string) ($_GET['min_wt'] ?? '')),
        'max_wt' => trim((string) ($_GET['max_wt'] ?? '')),
        'remarks' => trim((string) ($_GET['remarks'] ?? 'all')) ?: 'all',
        'sort' => trim((string) ($_GET['sort'] ?? 'newest')) ?: 'newest',
        'matching_items' => 1,
    ];
    $viewMode = ($_GET['view'] ?? 'grouped') === 'flat' ? 'flat' : 'grouped';
    $currentUrl = build_url(array_merge($_GET, ['tab' => 'factories']));

    // Overview mode if no factory selected
    if ($selectedFactory === '') {
        $allData = load_filtered_customer_orders($pdo, array_merge($filters, ['factory' => '']), $moIndex);
        $byFac = [];
        foreach ($allData['flat_items'] as $row) {
            $co = $row['order'];
            $it = $row['item'];
            $st = $it['_status'];
            $fac = trim((string) $it['factory']) ?: 'Unassigned';
            $k = strtolower($fac);
            if (!isset($byFac[$k])) {
                $byFac[$k] = ['factory' => $fac, 'orders' => [], 'qty' => 0, 'total' => 0.0, 'sent' => 0.0, 'pending' => 0.0, 'manual' => 0.0, 'disc' => 0];
            }
            $byFac[$k]['orders'][$co['order_no']] = true;
            $byFac[$k]['qty'] += (int) $it['quantity'];
            $wt = (float) $it['total_weight'];
            $byFac[$k]['total'] += $wt;
            if ($st['is_sent']) {
                $byFac[$k]['sent'] += $wt;
                if ($st['status'] === 'manual') $byFac[$k]['manual'] += $wt;
            } else {
                $byFac[$k]['pending'] += $wt;
            }
            if ($st['status'] === 'discrepancy') $byFac[$k]['disc']++;
        }
        usort($byFac, static fn($a, $b): int => $b['total'] <=> $a['total']);
        ?>
        <div class="order-row">
          <div class="overline" style="margin-bottom:8px;">All factories — click any factory to inspect its orders &amp; items</div>
          <form method="get" class="filter-grid">
            <input type="hidden" name="tab" value="factories" />
            <select name="factory">
              <option value="">All factories (Overview)</option>
              <?php foreach ($opts['factories'] as $fac): ?>
                <option value="<?= h($fac) ?>"><?= h($fac) ?></option>
              <?php endforeach; ?>
            </select>
            <input type="date" name="from" value="<?= h($fromDate) ?>" title="From date" />
            <input type="date" name="to" value="<?= h($toDate) ?>" title="To date" />
            <select name="status">
              <option value="all" <?= $filters['status'] === 'all' ? 'selected' : '' ?>>All statuses</option>
              <option value="pending" <?= $filters['status'] === 'pending' ? 'selected' : '' ?>>Pending only</option>
              <option value="sent" <?= $filters['status'] === 'sent' ? 'selected' : '' ?>>Sent only</option>
              <option value="manual" <?= $filters['status'] === 'manual' ? 'selected' : '' ?>>Manual exceptions</option>
              <option value="discrepancy" <?= $filters['status'] === 'discrepancy' ? 'selected' : '' ?>>Discrepancies</option>
            </select>
            <button class="btn primary" type="submit">Apply</button>
            <a class="btn" href="?tab=factories">Reset</a>
          </form>
          <div style="margin-top:10px;"><?php render_date_presets('factories', [], $activePreset); ?></div>
        </div>
        <?php render_summary_strip($allData['summary']); ?>
        <div class="order-row">
          <?php if (empty($byFac)): ?>
            <div class="meta">No factory orders in this range.</div>
          <?php else: ?>
            <table>
              <thead><tr><th>Factory</th><th>Orders</th><th>Pieces</th><th>Sent to factory</th><th>Pending</th><th>Total Wt</th></tr></thead>
              <tbody>
                <?php foreach ($byFac as $row):
                  $baseParams = ['tab' => 'factories', 'factory' => $row['factory'], 'from' => $fromDate, 'to' => $toDate, 'preset' => $activePreset];
                ?>
                  <tr>
                    <td><a class="link-clean" style="font-weight:700;" href="<?= h(build_url($baseParams)) ?>"><?= h($row['factory']) ?></a></td>
                    <td><?= count($row['orders']) ?></td>
                    <td><?= (int) $row['qty'] ?></td>
                    <td><a class="link-clean" style="color:#2D6A4F;font-weight:600;" href="<?= h(build_url(array_merge($baseParams, ['status' => 'sent']))) ?>"><?= h(fmt_wt($row['sent'])) ?></a></td>
                    <td>
                      <a class="link-clean" style="color:<?= $row['pending'] > 0 ? 'var(--gold)' : 'var(--muted)' ?>;font-weight:600;" href="<?= h(build_url(array_merge($baseParams, ['status' => 'pending']))) ?>"><?= h(fmt_wt($row['pending'])) ?></a>
                      <?php if ($row['disc'] > 0): ?><span class="badge badge-err" style="margin-left:4px;"><?= $row['disc'] ?> disc.</span><?php endif; ?>
                    </td>
                    <td><strong><a class="link-clean" href="<?= h(build_url($baseParams)) ?>"><?= h(fmt_wt($row['total'])) ?></a></strong></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          <?php endif; ?>
        </div>
        <?php
        return;
    }

    // Deep-dive mode for a specific factory
    $data = load_filtered_customer_orders($pdo, $filters, $moIndex);
    if (($_GET['export'] ?? '') === 'filtered_csv') {
        export_filtered_items_csv($data['flat_items'], 'Factory_' . preg_replace('/[^A-Za-z0-9_-]/', '_', $selectedFactory));
    }

    // Load manufacturer orders for this factory in date range
    $moWhere = ['deleted_at IS NULL', 'LOWER(TRIM(factory_name)) = LOWER(?)'];
    $moParams = [$selectedFactory];
    if ($fromDate !== '') { $moWhere[] = 'order_date >= ?'; $moParams[] = $fromDate; }
    if ($toDate !== '') { $moWhere[] = 'order_date <= ?'; $moParams[] = $toDate; }
    $moStmt = $pdo->prepare('SELECT * FROM manufacturer_orders WHERE ' . implode(' AND ', $moWhere) . ' ORDER BY order_date DESC, id DESC LIMIT 100');
    $moStmt->execute($moParams);
    $factoryMos = $moStmt->fetchAll();
    ?>
    <div class="order-row">
      <div class="order-head" style="margin-bottom:10px;">
        <div>
          <span class="tag">FACTORY LEDGER</span>
          <strong style="margin-left:8px;font-size:20px;font-family:'Cormorant Garamond',serif;"><?= h($selectedFactory) ?></strong>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
          <a class="btn" href="<?= h(build_url(array_merge($_GET, ['tab' => 'factories', 'export' => 'filtered_csv']))) ?>">Export Filtered CSV</a>
          <a class="btn" href="<?= h(build_url(['tab' => 'factories', 'from' => $fromDate, 'to' => $toDate, 'preset' => $activePreset])) ?>">← All Factories</a>
        </div>
      </div>

      <form method="get" class="filter-grid">
        <input type="hidden" name="tab" value="factories" />
        <select name="factory">
          <?php foreach ($opts['factories'] as $fac): ?>
            <option value="<?= h($fac) ?>" <?= strcasecmp($fac, $selectedFactory) === 0 ? 'selected' : '' ?>><?= h($fac) ?></option>
          <?php endforeach; ?>
        </select>
        <input type="text" name="q" value="<?= h($filters['q']) ?>" placeholder="Search order #, code, design, remark..." />
        <input type="date" name="from" value="<?= h($fromDate) ?>" title="From date" />
        <input type="date" name="to" value="<?= h($toDate) ?>" title="To date" />
        <select name="status">
          <option value="all" <?= $filters['status'] === 'all' ? 'selected' : '' ?>>All statuses</option>
          <option value="pending" <?= $filters['status'] === 'pending' ? 'selected' : '' ?>>Pending only</option>
          <option value="sent" <?= $filters['status'] === 'sent' ? 'selected' : '' ?>>All Sent</option>
          <option value="sent_mo" <?= $filters['status'] === 'sent_mo' ? 'selected' : '' ?>>Sent via MO</option>
          <option value="manual" <?= $filters['status'] === 'manual' ? 'selected' : '' ?>>Manual Exception</option>
          <option value="discrepancy" <?= $filters['status'] === 'discrepancy' ? 'selected' : '' ?>>Discrepancies</option>
        </select>
        <select name="purity">
          <option value="">All purities</option>
          <option value="92.5%" <?= $filters['purity'] === '92.5%' ? 'selected' : '' ?>>92.5%</option>
          <option value="80%" <?= $filters['purity'] === '80%' ? 'selected' : '' ?>>80%</option>
        </select>
        <select name="customer">
          <option value="">All customers</option>
          <?php foreach ($opts['customers'] as $cust): ?>
            <option value="<?= h($cust) ?>" <?= strcasecmp($cust, $filters['customer']) === 0 ? 'selected' : '' ?>><?= h($cust) ?></option>
          <?php endforeach; ?>
        </select>
        <input type="text" name="product" value="<?= h($filters['product']) ?>" placeholder="Product code (e.g. AV63)" />
        <input type="text" name="mo_no" list="active-mo-list" value="<?= h($filters['mo_no']) ?>" placeholder="MO # (e.g. MO-0002)" />
        <select name="employee">
          <option value="">All employees</option>
          <?php foreach ($opts['employees'] as $emp): ?>
            <option value="<?= h($emp) ?>" <?= strcasecmp($emp, $filters['employee']) === 0 ? 'selected' : '' ?>><?= h($emp) ?></option>
          <?php endforeach; ?>
        </select>
        <input type="number" step="any" name="min_wt" value="<?= h($filters['min_wt']) ?>" placeholder="Min item wt (g)" />
        <input type="number" step="any" name="max_wt" value="<?= h($filters['max_wt']) ?>" placeholder="Max item wt (g)" />
        <select name="remarks">
          <option value="all" <?= $filters['remarks'] === 'all' ? 'selected' : '' ?>>Remarks: Any</option>
          <option value="yes" <?= $filters['remarks'] === 'yes' ? 'selected' : '' ?>>With remarks</option>
          <option value="no" <?= $filters['remarks'] === 'no' ? 'selected' : '' ?>>Without remarks</option>
        </select>
        <select name="view">
          <option value="grouped" <?= $viewMode === 'grouped' ? 'selected' : '' ?>>Grouped by Order</option>
          <option value="flat" <?= $viewMode === 'flat' ? 'selected' : '' ?>>Flat Item Ledger</option>
        </select>
        <select name="sort">
          <option value="newest" <?= $filters['sort'] === 'newest' ? 'selected' : '' ?>>Newest first</option>
          <option value="oldest" <?= $filters['sort'] === 'oldest' ? 'selected' : '' ?>>Oldest first</option>
          <option value="heaviest" <?= $filters['sort'] === 'heaviest' ? 'selected' : '' ?>>Heaviest first</option>
          <option value="order_no" <?= $filters['sort'] === 'order_no' ? 'selected' : '' ?>>Order #</option>
        </select>
        <button class="btn primary" type="submit">Apply Filters</button>
        <a class="btn" href="<?= h(build_url(['tab' => 'factories', 'factory' => $selectedFactory])) ?>">Reset</a>
      </form>
      <div style="margin-top:10px;"><?php render_date_presets('factories', ['factory' => $selectedFactory, 'status' => $filters['status'] !== 'all' ? $filters['status'] : ''], $activePreset); ?></div>
    </div>

    <?php
    render_summary_strip($data['summary']);
    render_customer_orders_list($data['orders'], $data['flat_items'], $viewMode, $opts['mo_nos'], $currentUrl, true);
    ?>

    <div class="order-row" style="background:var(--canvas);">
      <div class="overline" style="margin-bottom:8px;">Compiled Manufacturer Orders for <?= h($selectedFactory) ?> (<?= count($factoryMos) ?>)</div>
      <?php if (empty($factoryMos)): ?>
        <div class="meta">No manufacturer orders compiled for this factory in this date range.</div>
      <?php else: ?>
        <table>
          <thead><tr><th>MO #</th><th>Date</th><th>Source Dates</th><th>Created By</th><th>Total Wt</th><th>Actions</th></tr></thead>
          <tbody>
            <?php foreach ($factoryMos as $mo): ?>
              <tr>
                <td><a class="tag" style="text-decoration:none;" href="<?= h(build_url(['tab' => 'manufacturer', 'q' => $mo['order_no']])) ?>"><?= h($mo['order_no']) ?></a></td>
                <td><?= h($mo['order_date']) ?></td>
                <td><?= h($mo['source_dates']) ?></td>
                <td><?= h($mo['created_by']) ?></td>
                <td><strong><?= h(fmt_wt((float) $mo['total_weight'])) ?></strong></td>
                <td><a class="btn-mini" href="<?= h(build_url(['edit_mo' => $mo['order_uuid'], 'return_url' => $currentUrl])) ?>">Edit / Exception</a></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
    <?php
}

function render_customers_tab(PDO $pdo, array $moIndex, array $opts): void {
    $selectedCustomer = trim((string) ($_GET['customer'] ?? ''));
    $preset = trim((string) ($_GET['preset'] ?? ''));
    [$fromDate, $toDate, $activePreset] = compute_preset_dates($preset, trim((string) ($_GET['from'] ?? '')), trim((string) ($_GET['to'] ?? '')));

    $filters = [
        'q' => trim((string) ($_GET['q'] ?? '')),
        'from' => $fromDate,
        'to' => $toDate,
        'customer' => $selectedCustomer,
        'factory' => trim((string) ($_GET['factory'] ?? '')),
        'product' => trim((string) ($_GET['product'] ?? '')),
        'purity' => trim((string) ($_GET['purity'] ?? '')),
        'status' => trim((string) ($_GET['status'] ?? 'all')) ?: 'all',
        'employee' => trim((string) ($_GET['employee'] ?? '')),
        'mo_no' => trim((string) ($_GET['mo_no'] ?? '')),
        'min_wt' => trim((string) ($_GET['min_wt'] ?? '')),
        'max_wt' => trim((string) ($_GET['max_wt'] ?? '')),
        'remarks' => trim((string) ($_GET['remarks'] ?? 'all')) ?: 'all',
        'sort' => trim((string) ($_GET['sort'] ?? 'newest')) ?: 'newest',
        'matching_items' => !empty($_GET['matching_items']) ? 1 : 0,
    ];
    $viewMode = ($_GET['view'] ?? 'grouped') === 'flat' ? 'flat' : 'grouped';
    $currentUrl = build_url(array_merge($_GET, ['tab' => 'customers']));

    if ($selectedCustomer === '') {
        $allData = load_filtered_customer_orders($pdo, array_merge($filters, ['customer' => '']), $moIndex);
        $byCust = [];
        foreach ($allData['flat_items'] as $row) {
            $co = $row['order'];
            $it = $row['item'];
            $st = $it['_status'];
            $cname = trim((string) $co['customer_name']) ?: 'Unnamed';
            $k = strtolower($cname);
            if (!isset($byCust[$k])) {
                $byCust[$k] = ['name' => $cname, 'phone' => (string) $co['customer_phone'], 'orders' => [], 'last_date' => '', 'total' => 0.0, 'sent' => 0.0, 'pending' => 0.0, 'disc' => 0];
            }
            $byCust[$k]['orders'][$co['order_no']] = true;
            if ((string) $co['order_date'] > $byCust[$k]['last_date']) $byCust[$k]['last_date'] = (string) $co['order_date'];
            $wt = (float) $it['total_weight'];
            $byCust[$k]['total'] += $wt;
            if ($st['is_sent']) $byCust[$k]['sent'] += $wt;
            else $byCust[$k]['pending'] += $wt;
            if ($st['status'] === 'discrepancy') $byCust[$k]['disc']++;
        }
        usort($byCust, static fn($a, $b): int => $b['total'] <=> $a['total']);
        ?>
        <div class="order-row">
          <div class="overline" style="margin-bottom:8px;">All customers — click any customer to inspect their orders &amp; items</div>
          <form method="get" class="filter-grid">
            <input type="hidden" name="tab" value="customers" />
            <select name="customer">
              <option value="">All customers (Directory)</option>
              <?php foreach ($opts['customers'] as $cust): ?>
                <option value="<?= h($cust) ?>"><?= h($cust) ?></option>
              <?php endforeach; ?>
            </select>
            <input type="text" name="q" value="<?= h($filters['q']) ?>" placeholder="Search customer, phone, code..." />
            <input type="date" name="from" value="<?= h($fromDate) ?>" title="From date" />
            <input type="date" name="to" value="<?= h($toDate) ?>" title="To date" />
            <select name="status">
              <option value="all" <?= $filters['status'] === 'all' ? 'selected' : '' ?>>All statuses</option>
              <option value="pending" <?= $filters['status'] === 'pending' ? 'selected' : '' ?>>Has pending</option>
              <option value="sent" <?= $filters['status'] === 'sent' ? 'selected' : '' ?>>Sent only</option>
              <option value="discrepancy" <?= $filters['status'] === 'discrepancy' ? 'selected' : '' ?>>Discrepancies</option>
            </select>
            <button class="btn primary" type="submit">Apply</button>
            <a class="btn" href="?tab=customers">Reset</a>
          </form>
          <div style="margin-top:10px;"><?php render_date_presets('customers', [], $activePreset); ?></div>
        </div>
        <?php render_summary_strip($allData['summary']); ?>
        <div class="order-row">
          <?php if (empty($byCust)): ?>
            <div class="meta">No customers match this filter.</div>
          <?php else: ?>
            <table>
              <thead><tr><th>Customer</th><th>Orders</th><th>Last Order</th><th>Sent to factory</th><th>Pending</th><th>Total Wt</th></tr></thead>
              <tbody>
                <?php foreach ($byCust as $row):
                  $baseParams = ['tab' => 'customers', 'customer' => $row['name'], 'from' => $fromDate, 'to' => $toDate, 'preset' => $activePreset];
                ?>
                  <tr>
                    <td>
                      <a class="link-clean" style="font-weight:700;" href="<?= h(build_url($baseParams)) ?>"><?= h($row['name']) ?></a>
                      <?php if ($row['phone'] !== ''): ?><div class="meta"><?= h($row['phone']) ?></div><?php endif; ?>
                    </td>
                    <td><?= count($row['orders']) ?></td>
                    <td><?= h($row['last_date']) ?></td>
                    <td style="color:#2D6A4F;font-weight:600;"><?= h(fmt_wt($row['sent'])) ?></td>
                    <td>
                      <a class="link-clean" style="color:<?= $row['pending'] > 0 ? 'var(--gold)' : 'var(--muted)' ?>;font-weight:600;" href="<?= h(build_url(array_merge($baseParams, ['status' => 'pending', 'matching_items' => 1]))) ?>"><?= h(fmt_wt($row['pending'])) ?></a>
                      <?php if ($row['disc'] > 0): ?><span class="badge badge-err" style="margin-left:4px;"><?= $row['disc'] ?> disc.</span><?php endif; ?>
                    </td>
                    <td><strong><a class="link-clean" href="<?= h(build_url($baseParams)) ?>"><?= h(fmt_wt($row['total'])) ?></a></strong></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          <?php endif; ?>
        </div>
        <?php
        return;
    }

    $data = load_filtered_customer_orders($pdo, $filters, $moIndex);
    if (($_GET['export'] ?? '') === 'filtered_csv') {
        export_filtered_items_csv($data['flat_items'], 'Customer_' . preg_replace('/[^A-Za-z0-9_-]/', '_', $selectedCustomer));
    }
    ?>
    <div class="order-row">
      <div class="order-head" style="margin-bottom:10px;">
        <div>
          <span class="tag">CUSTOMER LEDGER</span>
          <strong style="margin-left:8px;font-size:20px;font-family:'Cormorant Garamond',serif;"><?= h($selectedCustomer) ?></strong>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
          <a class="btn" href="<?= h(build_url(array_merge($_GET, ['tab' => 'customers', 'export' => 'filtered_csv']))) ?>">Export Filtered CSV</a>
          <a class="btn" href="<?= h(build_url(['tab' => 'customers', 'from' => $fromDate, 'to' => $toDate, 'preset' => $activePreset])) ?>">← All Customers</a>
        </div>
      </div>

      <form method="get" class="filter-grid">
        <input type="hidden" name="tab" value="customers" />
        <select name="customer">
          <?php foreach ($opts['customers'] as $cust): ?>
            <option value="<?= h($cust) ?>" <?= strcasecmp($cust, $selectedCustomer) === 0 ? 'selected' : '' ?>><?= h($cust) ?></option>
          <?php endforeach; ?>
        </select>
        <input type="text" name="q" value="<?= h($filters['q']) ?>" placeholder="Search order #, code, design, remark..." />
        <input type="date" name="from" value="<?= h($fromDate) ?>" title="From date" />
        <input type="date" name="to" value="<?= h($toDate) ?>" title="To date" />
        <select name="status">
          <option value="all" <?= $filters['status'] === 'all' ? 'selected' : '' ?>>All statuses</option>
          <option value="pending" <?= $filters['status'] === 'pending' ? 'selected' : '' ?>>Pending items</option>
          <option value="sent" <?= $filters['status'] === 'sent' ? 'selected' : '' ?>>All Sent</option>
          <option value="sent_mo" <?= $filters['status'] === 'sent_mo' ? 'selected' : '' ?>>Sent via MO</option>
          <option value="manual" <?= $filters['status'] === 'manual' ? 'selected' : '' ?>>Manual Exception</option>
          <option value="discrepancy" <?= $filters['status'] === 'discrepancy' ? 'selected' : '' ?>>Discrepancies</option>
        </select>
        <select name="factory">
          <option value="">All factories</option>
          <?php foreach ($opts['factories'] as $fac): ?>
            <option value="<?= h($fac) ?>" <?= strcasecmp($fac, $filters['factory']) === 0 ? 'selected' : '' ?>><?= h($fac) ?></option>
          <?php endforeach; ?>
        </select>
        <select name="purity">
          <option value="">All purities</option>
          <option value="92.5%" <?= $filters['purity'] === '92.5%' ? 'selected' : '' ?>>92.5%</option>
          <option value="80%" <?= $filters['purity'] === '80%' ? 'selected' : '' ?>>80%</option>
        </select>
        <input type="text" name="product" value="<?= h($filters['product']) ?>" placeholder="Product code" />
        <input type="text" name="mo_no" list="active-mo-list" value="<?= h($filters['mo_no']) ?>" placeholder="MO #" />
        <select name="employee">
          <option value="">All employees</option>
          <?php foreach ($opts['employees'] as $emp): ?>
            <option value="<?= h($emp) ?>" <?= strcasecmp($emp, $filters['employee']) === 0 ? 'selected' : '' ?>><?= h($emp) ?></option>
          <?php endforeach; ?>
        </select>
        <input type="number" step="any" name="min_wt" value="<?= h($filters['min_wt']) ?>" placeholder="Min item wt (g)" />
        <input type="number" step="any" name="max_wt" value="<?= h($filters['max_wt']) ?>" placeholder="Max item wt (g)" />
        <select name="remarks">
          <option value="all" <?= $filters['remarks'] === 'all' ? 'selected' : '' ?>>Remarks: Any</option>
          <option value="yes" <?= $filters['remarks'] === 'yes' ? 'selected' : '' ?>>With remarks</option>
          <option value="no" <?= $filters['remarks'] === 'no' ? 'selected' : '' ?>>Without remarks</option>
        </select>
        <select name="view">
          <option value="grouped" <?= $viewMode === 'grouped' ? 'selected' : '' ?>>Grouped by Order</option>
          <option value="flat" <?= $viewMode === 'flat' ? 'selected' : '' ?>>Flat Item Ledger</option>
        </select>
        <select name="sort">
          <option value="newest" <?= $filters['sort'] === 'newest' ? 'selected' : '' ?>>Newest first</option>
          <option value="oldest" <?= $filters['sort'] === 'oldest' ? 'selected' : '' ?>>Oldest first</option>
          <option value="heaviest" <?= $filters['sort'] === 'heaviest' ? 'selected' : '' ?>>Heaviest first</option>
          <option value="order_no" <?= $filters['sort'] === 'order_no' ? 'selected' : '' ?>>Order #</option>
        </select>
        <label style="display:flex;align-items:center;gap:6px;font-size:12.5px;"><input type="checkbox" name="matching_items" value="1" <?= !empty($filters['matching_items']) ? 'checked' : '' ?> /> Matching items only</label>
        <button class="btn primary" type="submit">Apply Filters</button>
        <a class="btn" href="<?= h(build_url(['tab' => 'customers', 'customer' => $selectedCustomer])) ?>">Reset</a>
      </form>
      <div style="margin-top:10px;"><?php render_date_presets('customers', ['customer' => $selectedCustomer], $activePreset); ?></div>
    </div>

    <?php
    render_summary_strip($data['summary']);
    render_customer_orders_list($data['orders'], $data['flat_items'], $viewMode, $opts['mo_nos'], $currentUrl, !empty($filters['matching_items']));
}
