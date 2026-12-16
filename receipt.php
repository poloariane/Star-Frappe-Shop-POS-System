<?php
require_once 'config/database.php';
requireLogin();

$receiptId = isset($_GET['id']) ? intval($_GET['id']) : 0;
$showSingle = $receiptId > 0;
$currentPage = basename($_SERVER['PHP_SELF']);

$sale = null; $items = []; $payment = null; $receipt = null;

if ($showSingle) {
    $stmt = $pdo->prepare("
        SELECT s.receipt_id, s.sale_date, s.total_amount, s.status, s.receipt_number,
               s.void_reason, s.void_date, st.name as staff_name
        FROM sale s
        LEFT JOIN staff st ON s.staff_id = st.staff_id
        WHERE s.receipt_id = ?
    ");
    $stmt->execute([$receiptId]);
    $sale = $stmt->fetch();

    if ($sale) {
                $stmt = $pdo->prepare("
            SELECT si.sale_item_id, si.quantity, si.unit_price, si.subtotal,
                   pv.variant_name,
                   p.product_name, p.emoji
            FROM sale_item si
            JOIN product p ON si.product_id = p.product_id
            LEFT JOIN product_variant pv ON si.variant_id = pv.variant_id
            WHERE si.receipt_id = ?
        ");
        $stmt->execute([$receiptId]);
        $items = $stmt->fetchAll();

        $addonStmt = $pdo->prepare("
            SELECT sia.sale_item_id, sia.addon_name, sia.unit_price
            FROM sale_item_addon sia
            JOIN sale_item si ON si.sale_item_id = sia.sale_item_id
            WHERE si.receipt_id = ?
            ORDER BY sia.sale_item_addon_id
        ");
        $addonStmt->execute([$receiptId]);
        $addonsBySaleItem = [];
        foreach ($addonStmt->fetchAll() as $addon) {
            $addonsBySaleItem[$addon['sale_item_id']][] = $addon;
        }
        foreach ($items as &$item) {
            $item['addons'] = $addonsBySaleItem[$item['sale_item_id']] ?? [];
        }
        unset($item);

        $receiptSubtotal = 0;
        $receiptItemTotal = 0;
        foreach ($items as $item) {
            $receiptSubtotal += (float)$item['unit_price'] * (int)$item['quantity'];
            $receiptItemTotal += (float)$item['subtotal'];
        }
        $receiptDiscount = max(0, $receiptSubtotal - $receiptItemTotal);

        $stmt = $pdo->prepare("SELECT * FROM payment WHERE receipt_id = ?");
        $stmt->execute([$receiptId]);
        $payment = $stmt->fetch();
        $receipt = [
            'receipt_number' => $sale['receipt_number'],
            'is_void' => $sale['status'] === 'Void',
            'void_reason' => $sale['void_reason'],
            'void_date' => $sale['void_date']
        ];
    }
}

$filterFrom = $_GET['from'] ?? date('Y-m-01');
$filterTo = $_GET['to'] ?? date('Y-m-d');
foreach ([$filterFrom, $filterTo] as $filterDate) {
    $dateParts = explode('-', (string)$filterDate);
    if (count($dateParts) !== 3 || !checkdate((int)$dateParts[1], (int)$dateParts[2], (int)$dateParts[0]) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$filterDate)) {
        http_response_code(400);
        exit('Invalid receipt date filter');
    }
}
if ($filterFrom > $filterTo) {
    http_response_code(400);
    exit('The start date must be on or before the end date');
}

$stmt = $pdo->prepare("
    SELECT s.receipt_id, s.sale_date, s.total_amount, s.status, s.receipt_number, st.name as staff_name, p.payment_method
    FROM sale s
    LEFT JOIN staff st ON s.staff_id = st.staff_id
    LEFT JOIN payment p ON s.receipt_id = p.receipt_id
    WHERE DATE(s.sale_date) BETWEEN ? AND ?
    ORDER BY s.sale_date DESC
");
$stmt->execute([$filterFrom, $filterTo]);
$allSales = $stmt->fetchAll();
$completedCount = 0; $voidCount = 0;
foreach ($allSales as $s) { if ($s['status'] === 'Void') $voidCount++; else $completedCount++; }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Star Frappe Shop - Receipts</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: #f5f7f5; min-height: 100vh; }
        
        .sidebar { position: fixed; left: 0; top: 0; width: 260px; height: 100vh; background: linear-gradient(180deg, #1a472a 0%, #0d2b18 100%); padding: 20px 0; z-index: 1000; overflow-y: auto; }
        .sidebar-brand { display: flex; align-items: center; padding: 0 25px 25px; color: white; font-size: 22px; font-weight: 700; border-bottom: 1px solid rgba(255,255,255,0.1); }
        .sidebar-brand > .shop-logo-trigger { display: flex; align-items: center; color: inherit; text-decoration: none; }
        .sidebar-brand img { width: 48px; height: 48px; object-fit: contain; margin-right: 12px; flex-shrink: 0; }
        .sidebar-nav { padding: 15px 0; }
        .sidebar-nav a { display: flex; align-items: center; padding: 14px 25px; color: rgba(255,255,255,0.7); text-decoration: none; transition: all 0.3s; border-left: 3px solid transparent; font-size: 15px; }
        .sidebar-nav a i { width: 25px; margin-right: 12px; font-size: 18px; }
        .sidebar-nav a:hover, .sidebar-nav a.active { background: rgba(255,255,255,0.1); color: white; border-left-color: #ffd700; }
        .sidebar-nav .logout-link { margin-top: 20px; border-top: 1px solid rgba(255,255,255,0.1); padding-top: 20px; }

        .main-wrapper { margin-left: 260px; padding: 20px 30px; }
        .header { display: flex; justify-content: space-between; align-items: center; background: white; padding: 20px 30px; border-radius: 15px; margin-bottom: 25px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); }
        .header h1 { color: #1a472a; display: flex; align-items: center; gap: 10px; }
        
        .stats-row { max-width: 900px; margin: 0 auto 25px; display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
        .receipt-filter { display: flex; flex-direction: column; align-items: flex-start; gap: 10px; margin-bottom: 20px; padding: 18px 22px; background: white; border-radius: 12px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); }
        .receipt-filter-fields { display: flex; align-items: flex-end; gap: 10px; flex-wrap: wrap; }
        .receipt-filter label { display: flex; flex-direction: column; gap: 4px; font-size: 11px; font-weight: 700; color: #666; text-transform: uppercase; }
        .receipt-filter input { padding: 9px 10px; border: 2px solid #e8f0e8; border-radius: 8px; }
        .receipt-filter button { padding: 10px 15px; border: 0; border-radius: 8px; background: #1a472a; color: white; font-weight: 600; cursor: pointer; }
        .quick-date-filters { display: flex; gap: 7px; flex-wrap: wrap; }
        .quick-date-filters .quick-date-btn { padding: 8px 11px; border: 1px solid #dce7dc; border-radius: 20px; color: #35553b; background: #f8faf8; font: inherit; font-size: 12px; font-weight: 600; cursor: pointer; }
        .quick-date-filters .quick-date-btn:hover, .quick-date-filters .quick-date-btn.active { border-color: #1a472a; color: white; background: #1a472a; }
        .stat-box { background: white; padding: 25px; border-radius: 15px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); display: flex; align-items: center; gap: 20px; transition: all 0.3s; border-left: 4px solid transparent; }
        .stat-box:hover { transform: translateY(-3px); box-shadow: 0 8px 25px rgba(0,0,0,0.1); }
        .stat-box.completed { border-left-color: #1a472a; }
        .stat-box.void { border-left-color: #dc3545; }
        .stat-box .icon { width: 60px; height: 60px; border-radius: 15px; display: flex; align-items: center; justify-content: center; font-size: 26px; color: white; }
        .stat-box.completed .icon { background: #1a472a; }
        .stat-box.void .icon { background: #dc3545; }
        .stat-box h3 { font-size: 14px; color: #666; margin-bottom: 5px; font-weight: 600; }
        .stat-box p { font-size: 32px; font-weight: 700; color: #1a1a1a; }
        
        .receipt-container { max-width: 420px; margin: 0 auto 30px; background: white; border-radius: 15px; padding: 30px; box-shadow: 0 5px 20px rgba(0,0,0,0.1); }
        .receipt-header { text-align: center; padding-bottom: 20px; border-bottom: 2px dashed #ddd; margin-bottom: 20px; }
        .receipt-header h2 { color: #1a472a; font-size: 24px; margin-bottom: 5px; }
        .receipt-header .brand-logo { display: block; width: 160px; max-width: 100%; height: auto; margin: 0 auto 10px; }
        .receipt-header p { color: #666; font-size: 13px; }
        .receipt-info { display: flex; justify-content: space-between; margin-bottom: 20px; font-size: 13px; color: #666; flex-wrap: wrap; gap: 8px; }
        .receipt-items { margin-bottom: 20px; }
        .receipt-item { display: flex; justify-content: space-between; padding: 8px 0; font-size: 14px; }
        .receipt-item .name { color: #1a1a1a; }
        .receipt-item .price { color: #1a472a; font-weight: 600; }
        .receipt-divider { border-top: 2px dashed #ddd; margin: 15px 0; }
        .receipt-total { display: flex; justify-content: space-between; font-size: 20px; font-weight: 700; color: #1a1a1a; margin-bottom: 15px; }
        .receipt-total .amount { color: #1a472a; }
        .receipt-payment { font-size: 13px; color: #666; padding: 15px 0; border-top: 1px dashed #ddd; }
        .receipt-payment div { display: flex; justify-content: space-between; margin-bottom: 5px; }
        .receipt-footer { text-align: center; padding-top: 20px; border-top: 2px dashed #ddd; margin-top: 20px; color: #999; font-size: 12px; }
        
        .receipt-actions { display: flex; gap: 10px; margin-top: 20px; }
        .receipt-actions button, .receipt-actions a { flex: 1; padding: 15px; border: none; border-radius: 10px; font-weight: 600; cursor: pointer; transition: all 0.3s; display: flex; align-items: center; justify-content: center; gap: 8px; text-decoration: none; font-size: 14px; }
        .btn-print { background: #1a472a; color: white; }
        .btn-print:hover { background: #2d5a27; }
        .btn-new-order { background: #ffd700; color: #1a1a1a; }
        .btn-new-order:hover { background: #e6c200; }
        
        .btn-void { background: #dc3545; color: white; border: none; padding: 12px 30px; border-radius: 10px; cursor: pointer; font-weight: 700; font-size: 14px; transition: all 0.3s; width: 100%; margin-top: 15px; }
        .btn-void:hover { background: #b02a37; }
        
        .void-banner { background: #f8d7da; border: 2px dashed #dc3545; border-radius: 10px; padding: 15px; margin: 15px 0; text-align: center; }
        .void-banner .void-text { font-size: 28px; font-weight: 900; color: #dc3545; letter-spacing: 3px; margin-bottom: 8px; }
        
        .void-modal-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 3000; align-items: center; justify-content: center; }
        .void-modal-overlay.show { display: flex; }
        .void-modal { background: white; padding: 30px; border-radius: 15px; max-width: 450px; width: 90%; text-align: center; }
        .void-modal i.void-icon { font-size: 50px; color: #dc3545; margin-bottom: 15px; }
        .void-modal h3 { color: #1a1a1a; margin-bottom: 10px; }
        .void-modal p { color: #666; font-size: 14px; margin-bottom: 20px; }
        .void-modal textarea { width: 100%; padding: 12px; border: 2px solid #e8f0e8; border-radius: 10px; font-family: inherit; font-size: 14px; margin-bottom: 20px; resize: vertical; }
        .void-modal textarea:focus { outline: none; border-color: #dc3545; }
        .void-modal label { display: block; text-align: left; font-weight: 600; color: #1a1a1a; margin-bottom: 6px; font-size: 13px; }
        .void-modal-buttons { display: flex; gap: 10px; }
        .void-modal-buttons button { flex: 1; padding: 12px; border: none; border-radius: 10px; font-weight: 700; cursor: pointer; font-size: 14px; }
        .void-modal-cancel { background: #f0f0f0; color: #666; }
        .void-modal-cancel:hover { background: #e0e0e0; }
        .void-modal-confirm { background: #dc3545; color: white; }
        .void-modal-confirm:hover { background: #b02a37; }
        
        .orders-list { max-width: 900px; margin: 0 auto; }
        .orders-list h2 { color: #1a1a1a; margin-bottom: 20px; display: flex; align-items: center; gap: 10px; }
        .orders-list h2 i { color: #1a472a; }
        .order-card { background: white; border-radius: 12px; padding: 20px; margin-bottom: 15px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); display: flex; justify-content: space-between; align-items: center; transition: all 0.3s; cursor: pointer; text-decoration: none; color: inherit; }
        .order-card:hover { transform: translateX(5px); box-shadow: 0 5px 20px rgba(0,0,0,0.1); border-left: 4px solid #1a472a; }
        .order-card.void-card { opacity: 0.7; border-left: 4px solid #dc3545; }
        .order-info h4 { color: #1a472a; margin-bottom: 5px; }
        .order-info p { color: #666; font-size: 13px; }
        .void-badge { background: #dc3545; color: white; padding: 2px 10px; border-radius: 12px; font-size: 11px; font-weight: 700; margin-left: 8px; }
        .order-right { text-align: right; }
        .order-right .amount { font-size: 20px; font-weight: 700; color: #1a472a; }
        .order-right .amount.void-amount { text-decoration: line-through; color: #999; }
        .order-right .method { font-size: 12px; color: #999; }
        .empty-state { text-align: center; padding: 60px 20px; color: #999; background: white; border-radius: 15px; }
        .empty-state i { font-size: 60px; margin-bottom: 20px; color: #ddd; }
        
        @media print { body { background: white; padding: 0; } .header, .orders-list, .receipt-actions, .btn-void, .stats-row, .sidebar { display: none !important; } .main-wrapper { margin-left: 0; padding: 0; } .receipt-container { box-shadow: none; margin: 0; max-width: 100%; padding: 20px; } }
        
        @media (max-width: 992px) { 
            .sidebar { width: 70px; } 
            .sidebar-brand span, .sidebar-nav a span { display: none; } 
            .sidebar-nav a i { margin-right: 0; font-size: 22px; } 
            .main-wrapper { margin-left: 70px; } 
        }
    </style>
</head>
<body>
    <div class="sidebar">
        <div class="sidebar-brand">
            <a href="#shop-about" class="shop-logo-trigger" aria-label="About Star Frappe"><img src="assets/logo.png" alt="Star Frappe logo"><span>Star Frappe</span></a>
        </div>
        <nav class="sidebar-nav">
            <a href="dashboard.php" class="<?= $currentPage == 'dashboard.php' ? 'active' : '' ?>"><i class="fas fa-chart-pie"></i> <span>Dashboard</span></a>
            <?php if (isStaff()): ?><a href="pos.php" class="<?= $currentPage == 'pos.php' ? 'active' : '' ?>"><i class="fas fa-cash-register"></i> <span>POS System</span></a><?php endif; ?>
            <?php if (isAdmin()): ?><a href="manage.php" class="<?= $currentPage == 'manage.php' ? 'active' : '' ?>"><i class="fas fa-users-cog"></i> <span>Manage Staff/Products</span></a><?php endif; ?>
            <a href="inventory.php" class="<?= $currentPage == 'inventory.php' ? 'active' : '' ?>"><i class="fas fa-boxes"></i> <span>Inventory</span></a>
            <a href="expenses.php" class="<?= $currentPage == 'expenses.php' ? 'active' : '' ?>"><i class="fas fa-money-bill-transfer"></i> <span>Expenses</span></a>
            <a href="receipt.php" class="<?= $currentPage == 'receipt.php' ? 'active' : '' ?>"><i class="fas fa-receipt"></i> <span>Receipts</span></a>
            <a href="revenue_reports.php" class="<?= $currentPage == 'revenue_reports.php' ? 'active' : '' ?>"><i class="fas fa-chart-line"></i> <span><?= isAdmin() ? 'Revenue Reports' : 'Daily Sales Report' ?></span></a>
            
            <a href="logout.php" class="logout-link"><i class="fas fa-sign-out-alt"></i> <span>Logout</span></a>
        </nav>
        <?php require 'includes/shop_sidebar_account.php'; ?>
    </div>
    <?php require 'includes/mobile_navigation.php'; ?>

    <div class="main-wrapper">
        <div class="header">
            <h1><i class="fas fa-receipt"></i> Receipts</h1>
        </div>
        
        <?php if ($showSingle && $sale): ?>
        <div class="receipt-container" id="receipt">
            <div class="receipt-header">
                <img src="assets/logo.png" alt="Star Frappe logo" class="brand-logo">
                <p>Point of Sale Receipt</p>
            </div>
            <div class="receipt-info">
                <span><strong><?= htmlspecialchars($receipt['receipt_number'] ?? 'N/A') ?></strong></span>
                <span><?= date('M d, Y h:i A', strtotime($sale['sale_date'])) ?></span>
            </div>
            <div class="receipt-info">
                <span>Cashier: <?= htmlspecialchars($sale['staff_name'] ?? 'N/A') ?></span>
            </div>
            <div class="receipt-divider"></div>
            <div class="receipt-items">
                <?php foreach ($items as $item): ?>
                <div class="receipt-item">
                    <div><div class="name"><?= htmlspecialchars($item['product_name']) ?><?= !empty($item['variant_name']) ? ' - ' . htmlspecialchars($item['variant_name']) : '' ?></div><div style="font-size: 12px; color: #999;">x<?= $item['quantity'] ?> @ ₱<?= number_format($item['unit_price'], 2) ?></div>
                    <?php if (!empty($item['addons'])): ?>
                        <div style="font-size: 12px; color: #687268; margin-top: 3px;">
                            Add-ons: <?= htmlspecialchars(implode(', ', array_map(function ($addon) {
                                return $addon['addon_name'] . ' (+₱' . number_format((float)$addon['unit_price'], 2) . ')';
                            }, $item['addons']))) ?>
                        </div>
                    <?php endif; ?>
                    </div>
                    <span class="price">₱<?= number_format($item['subtotal'], 2) ?></span>
                </div>
                <?php endforeach; ?>
            </div>
            <div class="receipt-divider"></div>
            <div class="receipt-payment">
                <div><span>Subtotal</span><span>₱<?= number_format($receiptSubtotal, 2) ?></span></div>
                <?php if ($receiptDiscount > 0): ?><div><span>Discount</span><span>−₱<?= number_format($receiptDiscount, 2) ?></span></div><?php endif; ?>
            </div>
            <div class="receipt-total"><span>TOTAL:</span><span class="amount">₱<?= number_format($sale['total_amount'], 2) ?></span></div>
            <div class="receipt-payment">
                <div><span>Payment Method:</span><span><?= htmlspecialchars($payment['payment_method'] ?? 'N/A') ?></span></div>
                <div><span>Amount Tendered:</span><span>₱<?= number_format($payment['amount_received'] ?? 0, 2) ?></span></div>
                <div><span>Change:</span><span>₱<?= number_format($payment['change_amount'] ?? 0, 2) ?></span></div>
                <?php if (strpos($payment['payment_method'] ?? '', 'E-Wallet') === 0 || !empty($payment['reference_number'])): ?>
                    <div><span>E-wallet Reference Number:</span><span><?= !empty($payment['reference_number']) ? htmlspecialchars($payment['reference_number']) : 'Not recorded' ?></span></div>
                <?php endif; ?>
            </div>
            <?php if (isset($receipt['is_void']) && $receipt['is_void']): ?>
                <div class="void-banner">
                    <div class="void-text">⚠ VOIDED ⚠</div>
                    <?php if ($receipt['void_reason']): ?><p style="color: #721c24; font-size: 13px; margin-top: 5px;"><strong>Reason:</strong> <?= htmlspecialchars($receipt['void_reason']) ?></p><?php endif; ?>
                    <?php if ($receipt['void_date']): ?><p style="color: #721c24; font-size: 12px; margin-top: 5px;">Voided on <?= date('M d, Y h:i A', strtotime($receipt['void_date'])) ?></p><?php endif; ?>
                </div>
            <?php else: ?>
                <div class="receipt-footer"><p>Thank you for your purchase! 🌟</p><p style="margin-top: 10px;">Please come again!</p></div>
            <?php endif; ?>
            <div class="receipt-actions">
                <button class="btn-print" onclick="window.print()"><i class="fas fa-print"></i> Print</button>
                <a href="pos.php" class="btn-new-order"><i class="fas fa-plus"></i> New Order</a>
            </div>
            <?php if (!isset($receipt['is_void']) || !$receipt['is_void']): ?>
            <button class="btn-void" onclick="openVoidModal()"><i class="fas fa-ban"></i> Void This Order</button>
            <div class="void-modal-overlay" id="void-modal">
                <div class="void-modal">
                    <i class="fas fa-exclamation-triangle void-icon"></i>
                    <h3>Void This Order?</h3>
                    <p>This will mark the order as <strong>Void</strong> and exclude its items from the sales-based inventory report.</p>
                    <label>Reason for voiding *</label>
                    <textarea id="void-reason" rows="3" placeholder="e.g., Customer changed order, wrong item, etc."></textarea>
                    <div class="void-modal-buttons">
                        <button class="void-modal-cancel" onclick="closeVoidModal()">Cancel</button>
                        <button class="void-modal-confirm" onclick="confirmVoid(<?= $sale['receipt_id'] ?>)"><i class="fas fa-ban"></i> Void Order</button>
                    </div>
                </div>
            </div>
            <script>
            function openVoidModal() { document.getElementById('void-modal').classList.add('show'); document.getElementById('void-reason').focus(); }
            function closeVoidModal() { document.getElementById('void-modal').classList.remove('show'); document.getElementById('void-reason').value = ''; }
            async function confirmVoid(receiptId) {
                const reason = document.getElementById('void-reason').value.trim();
                if (!reason) { alert('Please enter a reason for voiding.'); return; }
                try {
                    const res = await fetch('api/orders.php?action=void', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ receipt_id: receiptId, reason: reason }) });
                    const data = await res.json();
                    if (data.success) { alert('Order voided successfully.'); window.location.reload(); } 
                    else { alert('Error: ' + (data.error || 'Failed to void')); }
                } catch (e) { alert('Failed to void order. Please try again.'); }
            }
            </script>
            <?php endif; ?>
        </div>
        <?php elseif ($showSingle && !$sale): ?>
        <div class="empty-state"><i class="fas fa-exclamation-triangle"></i><h2>Receipt Not Found</h2><p>No sale found with receipt ID #<?= $receiptId ?></p><br><a href="receipt.php" class="btn-print" style="display: inline-flex; text-decoration: none;"><i class="fas fa-list"></i> View All Receipts</a></div>
        <?php else: ?>
        <form method="GET" class="receipt-filter" data-quick-date-filter>
            <div class="quick-date-filters" aria-label="Quick date filters">
                <button type="button" class="quick-date-btn" data-range="today" aria-pressed="false">Today</button>
                <button type="button" class="quick-date-btn" data-range="yesterday" aria-pressed="false">Yesterday</button>
                <button type="button" class="quick-date-btn" data-range="this-week" aria-pressed="false">This Week</button>
                <button type="button" class="quick-date-btn" data-range="this-month" aria-pressed="false">This Month</button>
                <button type="button" class="quick-date-btn" data-range="this-year" aria-pressed="false">This Year</button>
                <button type="button" class="quick-date-btn" data-range="last-7-days" aria-pressed="false">Last 7 Days</button>
                <button type="button" class="quick-date-btn" data-range="last-30-days" aria-pressed="false">Last 30 Days</button>
            </div>
            <div class="receipt-filter-fields">
                <label>From date<input type="date" name="from" value="<?= htmlspecialchars($filterFrom) ?>" required></label>
                <label>To date<input type="date" name="to" value="<?= htmlspecialchars($filterTo) ?>" required></label>
                <button type="submit"><i class="fas fa-filter"></i> Filter receipts</button>
            </div>
        </form>
        <div class="stats-row">
            <div class="stat-box completed"><div class="icon"><i class="fas fa-check-circle"></i></div><div><h3>Completed</h3><p><?= $completedCount ?></p></div></div>
            <div class="stat-box void"><div class="icon"><i class="fas fa-ban"></i></div><div><h3>Void</h3><p><?= $voidCount ?></p></div></div>
        </div>
        <div class="orders-list">
            <h2><i class="fas fa-history"></i> Receipts (<?= htmlspecialchars(date('M d, Y', strtotime($filterFrom))) ?> – <?= htmlspecialchars(date('M d, Y', strtotime($filterTo))) ?>)</h2>
            <?php if (empty($allSales)): ?>
                <div class="empty-state"><i class="fas fa-receipt"></i><p>No sales yet</p><p style="margin-top: 10px; font-size: 13px;">Complete an order in the POS to see receipts here.</p></div>
            <?php else: ?>
                <?php foreach ($allSales as $s): ?>
                <a href="receipt.php?id=<?= $s['receipt_id'] ?>" class="order-card <?= $s['status'] === 'Void' ? 'void-card' : '' ?>">
                    <div class="order-info">
                        <h4><?= htmlspecialchars($s['receipt_number'] ?? 'RCP #' . $s['receipt_id']) ?><?php if ($s['status'] === 'Void'): ?><span class="void-badge">VOID</span><?php endif; ?></h4>
                        <p><?= date('M d, Y h:i A', strtotime($s['sale_date'])) ?> • Staff: <?= htmlspecialchars($s['staff_name'] ?? 'N/A') ?></p>
                    </div>
                    <div class="order-right">
                        <div class="amount <?= $s['status'] === 'Void' ? 'void-amount' : '' ?>">₱<?= number_format($s['total_amount'], 2) ?></div>
                        <div class="method"><?= htmlspecialchars($s['payment_method'] ?? '-') ?></div>
                    </div>
                </a>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
<script src="assets/js/date-range-filters.js"></script>
<?php require 'includes/shop_about.php'; ?>
</body>
</html>