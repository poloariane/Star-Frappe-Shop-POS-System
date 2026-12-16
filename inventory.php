<?php
require_once 'config/database.php';
requireLogin();

$currentPage = basename($_SERVER['PHP_SELF']);
$activeTab = $_GET['tab'] ?? 'items';
$message = '';
$messageType = '';

if (!in_array($activeTab, ['items', 'recipes', 'history'], true)) {
    $activeTab = 'items';
}

$transactionFrom = $_GET['transaction_from'] ?? date('Y-m-01');
$transactionTo = $_GET['transaction_to'] ?? date('Y-m-d');
foreach ([$transactionFrom, $transactionTo] as $filterDate) {
    $dateParts = explode('-', (string)$filterDate);
    if (count($dateParts) !== 3 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$filterDate)
        || !checkdate((int)$dateParts[1], (int)$dateParts[2], (int)$dateParts[0])) {
        http_response_code(400);
        exit('Invalid inventory transaction date filter');
    }
}

if ($transactionFrom > $transactionTo) {
    http_response_code(400);
    exit('The start date must be on or before the end date');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_item'])) {
    if (!isAdmin()) {
        $message = 'Only admins can add inventory items.';
        $messageType = 'error';
    } else {
        $itemName = trim((string)($_POST['item_name'] ?? ''));
        $unit = trim((string)($_POST['unit'] ?? ''));
        $currentStock = filter_var($_POST['current_stock'] ?? '0', FILTER_VALIDATE_FLOAT);
        $reorderLevel = filter_var($_POST['reorder_level'] ?? '10', FILTER_VALIDATE_FLOAT);
        if ($itemName === '' || $unit === '' || $currentStock === false || $reorderLevel === false
            || !is_finite((float)$currentStock) || !is_finite((float)$reorderLevel)
            || $currentStock < 0 || $reorderLevel < 0) {
            $message = 'Enter a name, unit, and valid non-negative stock values.';
            $messageType = 'error';
        } else {
            try {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare("
                    INSERT INTO inventory_item (item_name, unit, current_stock, reorder_level)
                    VALUES (?, ?, ?, ?)
                ");
                $stmt->execute([$itemName, $unit, $currentStock, $reorderLevel]);
                $itemId = (int)$pdo->lastInsertId();
                if ($currentStock > 0) {
                    $stmt = $pdo->prepare("
                        INSERT INTO inventory_transaction (inventory_item_id, staff_id, transaction_type, quantity, remarks)
                        VALUES (?, ?, 'Add', ?, 'Initial stock')
                    ");
                    $stmt->execute([$itemId, $_SESSION['staff_id'], $currentStock]);
                }
                $pdo->commit();
                $message = 'Inventory item added successfully.';
                $messageType = 'success';
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Unable to add inventory item: ' . $e->getMessage());
                $message = 'Could not add the item. Please verify the item details and try again.';
                $messageType = 'error';
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['adjust_stock'])) {
    $itemId = filter_var($_POST['item_id'] ?? null, FILTER_VALIDATE_INT);
    $type = (string)($_POST['transaction_type'] ?? '');
    $quantity = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_FLOAT);
    $remarks = trim((string)($_POST['remarks'] ?? ''));
    if (!$itemId || !in_array($type, ['Add', 'Deduct'], true) || $quantity === false
        || !is_finite((float)$quantity) || $quantity <= 0) {
        $message = 'Enter a valid stock adjustment.';
        $messageType = 'error';
    } else {
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('SELECT current_stock, reorder_level FROM inventory_item WHERE inventory_item_id = ? FOR UPDATE');
            $stmt->execute([$itemId]);
            $item = $stmt->fetch();
            if (!$item) {
                throw new InvalidArgumentException('Inventory item not found.');
            }
            $newStock = (float)$item['current_stock'] + ($type === 'Add' ? $quantity : -$quantity);
            if ($newStock < 0) {
                throw new InvalidArgumentException('There is not enough stock to deduct that quantity.');
            }
            $stmt = $pdo->prepare('UPDATE inventory_item SET current_stock = ? WHERE inventory_item_id = ?');
            $stmt->execute([$newStock, $itemId]);
            $stmt = $pdo->prepare("
                INSERT INTO inventory_transaction (inventory_item_id, staff_id, transaction_type, quantity, remarks)
                VALUES (?, ?, ?, ?, ?)
            ");
            $stmt->execute([$itemId, $_SESSION['staff_id'], $type, $quantity, $remarks !== '' ? $remarks : null]);
            $pdo->commit();
            $message = 'Stock ' . strtolower($type) . 'ed successfully.';
            $messageType = 'success';
        } catch (InvalidArgumentException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $message = $e->getMessage();
            $messageType = 'error';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Unable to adjust inventory stock: ' . $e->getMessage());
            $message = 'Could not update stock. Please try again.';
            $messageType = 'error';
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_ingredient'])) {
    if (!isAdmin()) {
        $message = 'Only admins can edit product recipes.';
        $messageType = 'error';
    } else {
        $productId = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT);
        $itemId = filter_var($_POST['inventory_item_id'] ?? null, FILTER_VALIDATE_INT);
        $quantityUsed = filter_var($_POST['quantity_used'] ?? null, FILTER_VALIDATE_FLOAT);
        $unit = trim((string)($_POST['unit'] ?? ''));
        if (!$productId || !$itemId || $quantityUsed === false || !is_finite((float)$quantityUsed)
            || $quantityUsed <= 0 || $unit === '') {
            $message = 'Enter a product, ingredient, quantity, and unit.';
            $messageType = 'error';
        } else {
            try {
                $stmt = $pdo->prepare('SELECT unit FROM inventory_item WHERE inventory_item_id = ?');
                $stmt->execute([$itemId]);
                $inventoryUnit = $stmt->fetchColumn();
                if ($inventoryUnit === false) {
                    throw new InvalidArgumentException('The selected ingredient was not found.');
                }
                convertInventoryQuantity($quantityUsed, $unit, $inventoryUnit);
                $stmt = $pdo->prepare('SELECT 1 FROM product WHERE product_id = ?');
                $stmt->execute([$productId]);
                if (!$stmt->fetchColumn()) {
                    throw new InvalidArgumentException('The selected product was not found.');
                }
                $stmt = $pdo->prepare('SELECT 1 FROM product_ingredient WHERE product_id = ? AND inventory_item_id = ?');
                $stmt->execute([$productId, $itemId]);
                if ($stmt->fetchColumn()) {
                    throw new InvalidArgumentException('This ingredient is already in the product recipe.');
                }
                $stmt = $pdo->prepare("
                    INSERT INTO product_ingredient (product_id, inventory_item_id, quantity_used, unit)
                    VALUES (?, ?, ?, ?)
                ");
                $stmt->execute([$productId, $itemId, $quantityUsed, $unit]);
                $message = 'Ingredient added to recipe.';
                $messageType = 'success';
            } catch (InvalidArgumentException $e) {
                $message = $e->getMessage();
                $messageType = 'error';
            } catch (Throwable $e) {
                error_log('Unable to add product ingredient: ' . $e->getMessage());
                $message = 'Could not update the recipe. Please try again.';
                $messageType = 'error';
            }
        }
    }
}

if (isset($_GET['delete_item'])) {
    if (!isAdmin()) {
        http_response_code(403);
        exit('Only admins can delete inventory items.');
    }
    $itemId = filter_var($_GET['delete_item'], FILTER_VALIDATE_INT);
    if (!$itemId) {
        http_response_code(400);
        exit('Invalid inventory item.');
    }
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM inventory_transaction WHERE inventory_item_id = ?');
        $stmt->execute([$itemId]);
        if ((int)$stmt->fetchColumn() > 0) {
            throw new InvalidArgumentException('Items with transaction history cannot be deleted.');
        }
        $stmt = $pdo->prepare('DELETE FROM product_ingredient WHERE inventory_item_id = ?');
        $stmt->execute([$itemId]);
        $stmt = $pdo->prepare('DELETE FROM inventory_item WHERE inventory_item_id = ?');
        $stmt->execute([$itemId]);
        $pdo->commit();
        $message = $stmt->rowCount() ? 'Inventory item deleted.' : 'Inventory item not found.';
        $messageType = $stmt->rowCount() ? 'success' : 'error';
        $activeTab = 'items';
    } catch (InvalidArgumentException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $message = $e->getMessage();
        $messageType = 'error';
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Unable to delete inventory item: ' . $e->getMessage());
        $message = 'Could not delete the inventory item.';
        $messageType = 'error';
    }
}

if (isset($_GET['delete_ingredient'])) {
    if (!isAdmin()) {
        http_response_code(403);
        exit('Only admins can edit product recipes.');
    }
    $ingredientId = filter_var($_GET['delete_ingredient'], FILTER_VALIDATE_INT);
    if (!$ingredientId) {
        http_response_code(400);
        exit('Invalid product ingredient.');
    }
    $stmt = $pdo->prepare('DELETE FROM product_ingredient WHERE product_ingredient_id = ?');
    $stmt->execute([$ingredientId]);
    $message = $stmt->rowCount() ? 'Ingredient removed from recipe.' : 'Ingredient not found.';
    $messageType = $stmt->rowCount() ? 'success' : 'error';
    $activeTab = 'recipes';
}

$inventoryUnitDefinitions = getInventoryUnitDefinitions();
$inventoryItems = $pdo->query('SELECT * FROM inventory_item ORDER BY item_name')->fetchAll();
$products = $pdo->query("
    SELECT p.product_id, p.product_name, p.emoji
    FROM product p
    ORDER BY p.product_name
")->fetchAll();
$recipeStmt = $pdo->query("
    SELECT pi.product_ingredient_id, pi.product_id, pi.inventory_item_id, pi.quantity_used, pi.unit,
           p.product_name, ii.item_name, ii.current_stock
    FROM product_ingredient pi
    JOIN product p ON p.product_id = pi.product_id
    JOIN inventory_item ii ON ii.inventory_item_id = pi.inventory_item_id
    ORDER BY p.product_name, ii.item_name
");
$recipesByProduct = [];
foreach ($recipeStmt->fetchAll() as $recipe) {
    $productId = (int)$recipe['product_id'];
    $recipesByProduct[$productId]['name'] = $recipe['product_name'];
    $recipesByProduct[$productId]['ingredients'][] = $recipe;
}
$transactionStmt = $pdo->prepare("
    SELECT t.transaction_date, t.transaction_type, t.quantity, t.remarks,
           ii.item_name, ii.unit, st.name AS staff_name
    FROM inventory_transaction t
    JOIN inventory_item ii ON ii.inventory_item_id = t.inventory_item_id
    LEFT JOIN staff st ON st.staff_id = t.staff_id
    WHERE DATE(t.transaction_date) BETWEEN ? AND ?
    ORDER BY t.transaction_date DESC
");
$transactionStmt->execute([$transactionFrom, $transactionTo]);
$transactions = $transactionStmt->fetchAll();

$totalItems = count($inventoryItems);
$lowStockCount = 0;
$outOfStockCount = 0;
foreach ($inventoryItems as $item) {
    if ($item['status'] === 'Out of Stock') {
        $outOfStockCount++;
    } elseif ($item['status'] === 'Low Stock') {
        $lowStockCount++;
    }
}
$stockStatusFilter = $_GET['stock_status'] ?? 'all';
if (!in_array($stockStatusFilter, ['all', 'In Stock', 'Low Stock', 'Out of Stock'], true)) {
    http_response_code(400);
    exit('Invalid inventory stock status filter');
}
$stockFilteredItems = array_values(array_filter($inventoryItems, static function ($item) use ($stockStatusFilter) {
    return $stockStatusFilter === 'all' || $item['status'] === $stockStatusFilter;
}));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Star Frappe Shop - Inventory</title>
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
        .header { display: flex; justify-content: space-between; align-items: center; background: white; padding: 16px 24px; border-radius: 15px; margin-bottom: 18px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); }
        .header h1 { color: #1a472a; display: flex; align-items: center; gap: 10px; }
        .stats-row { display: grid; grid-template-columns: repeat(3, 1fr); gap: 14px; margin-bottom: 18px; }
        .stat-box { background: white; padding: 18px; border-radius: 13px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); display: flex; align-items: center; gap: 15px; }
        .stat-box .icon { width: 46px; height: 46px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 19px; color: white; flex-shrink: 0; }
        .stat-box h3 { font-size: 12px; color: #666; margin-bottom: 4px; }
        .stat-box p { font-size: 23px; font-weight: 700; color: #1a1a1a; }
        .tabs { display: flex; gap: 10px; margin-bottom: 20px; flex-wrap: wrap; }
        .tab-btn { padding: 10px 18px; background: white; border: 1px solid #e8f0e8; border-radius: 10px; cursor: pointer; font-weight: 600; font-size: 12px; transition: all 0.3s; color: #666; display: flex; align-items: center; gap: 8px; }
        .tab-btn.active, .tab-btn:hover { background: #1a472a; color: white; border-color: #1a472a; }
        .tab-content { display: none; }
        .tab-content.active { display: block; }
        .card { background: white; border-radius: 14px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); padding: 18px; margin-bottom: 16px; }
        .card h2 { color: #1a1a1a; margin-bottom: 16px; display: flex; align-items: center; gap: 9px; font-size: 15px; }
        .card h2 i { color: #1a472a; }
        .data-table { width: 100%; border-collapse: collapse; }
        .data-table th { text-align: left; padding: 12px; background: #f8faf8; color: #666; font-size: 12px; font-weight: 600; text-transform: uppercase; }
        .data-table td { padding: 14px 12px; border-bottom: 1px solid #f0f0f0; color: #1a1a1a; font-size: 14px; }
        .data-table tr:hover { background: #f8faf8; }
        .numeric { text-align: right; font-variant-numeric: tabular-nums; }
        .status-badge { padding: 4px 12px; border-radius: 20px; font-size: 11px; font-weight: 700; display: inline-block; }
        .status-badge.Completed { background: #d4edda; color: #1a472a; }
        .status-badge.Void, .status-badge.Cancelled { background: #f8d7da; color: #dc3545; }
        .recipe-card { background: #f8faf8; border-radius: 12px; padding: 15px; margin-bottom: 15px; border-left: 4px solid #1a472a; }
        .recipe-card h3 { color: #1a472a; margin-bottom: 10px; font-size: 15px; }
        .recipe-card .ingredients-list { display: flex; flex-wrap: wrap; gap: 8px; }
        .ingredient-chip { background: white; padding: 6px 12px; border-radius: 20px; font-size: 12px; color: #1a1a1a; display: inline-flex; align-items: center; gap: 6px; border: 1px solid #e8f0e8; }
        .ingredient-chip .remove { color: #dc3545; text-decoration: none; font-weight: 700; }
        .empty-state { text-align: center; padding: 40px; color: #999; }
        .grid-2 { display: grid; grid-template-columns: minmax(300px, .85fr) minmax(0, 1.35fr); gap: 18px; align-items: stretch; }
        .form-group { margin-bottom: 12px; }
        .form-group label { display: block; color: #1a1a1a; font-weight: 600; margin-bottom: 5px; font-size: 11px; }
        .form-group input, .form-group select { width: 100%; padding: 8px 11px; border: 1px solid #e8f0e8; border-radius: 7px; font-size: 12px; background: #f8faf8; font-family: inherit; }
        .form-group input:focus, .form-group select:focus { outline: none; border-color: #1a472a; background: white; }
        .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
        .btn-submit { width: 100%; padding: 9px; background: linear-gradient(135deg, #1a472a, #2d5a27); color: white; border: none; border-radius: 7px; font-size: 12px; font-weight: 700; cursor: pointer; }
        .stock-badge { padding: 4px 10px; border-radius: 20px; font-size: 10px; font-weight: 700; display: inline-block; white-space: nowrap; }
        .stock-badge.In-Stock, .stock-badge.Add { background: #d4edda; color: #1a472a; }
        .stock-badge.Low-Stock { background: #fff3cd; color: #856404; }
        .stock-badge.Out-of-Stock, .stock-badge.Deduct { background: #f8d7da; color: #dc3545; }
        .inline-form { display: flex; gap: 5px; align-items: center; }
        .inline-form select, .inline-form input { padding: 5px 7px; border: 1px solid #e8f0e8; border-radius: 5px; font-size: 11px; background: white; }
        .inline-form select { width: 68px; }
        .inline-form input[type="number"] { width: 58px; }
        .btn-save { padding: 5px 8px; background: #1a472a; color: white; border: 0; border-radius: 5px; cursor: pointer; }
        .btn-delete { padding: 5px 8px; background: #f8d7da; color: #dc3545; border-radius: 5px; text-decoration: none; }
        .alert { padding: 12px 15px; border-radius: 9px; margin-bottom: 14px; font-size: 13px; }
        .alert.success { background: #d4edda; color: #1a472a; }
        .alert.error { background: #f8d7da; color: #a71d2a; }
        .transaction-filter { display: flex; align-items: flex-end; gap: 10px; flex-wrap: wrap; margin-bottom: 20px; }
        .transaction-filter label { display: flex; flex-direction: column; gap: 4px; color: #666; font-size: 11px; font-weight: 700; text-transform: uppercase; }
        .transaction-filter input, .transaction-filter select { padding: 7px 9px; border: 1px solid #e8f0e8; border-radius: 7px; background: white; font-size: 11px; }
        .transaction-filter button, .transaction-filter a { padding: 9px 13px; border: 0; border-radius: 8px; background: #1a472a; color: white; cursor: pointer; font-weight: 600; text-decoration: none; }
        .table-responsive { width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; }
        @media (max-width: 992px) {
            .sidebar { width: 70px; }
            .sidebar-brand span, .sidebar-nav a span { display: none; }
            .sidebar-nav a i { margin-right: 0; font-size: 22px; }
            .main-wrapper { margin-left: 70px; }
            .stats-row { grid-template-columns: 1fr; }
            .grid-2 { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
    <div class="sidebar">
        <div class="sidebar-brand">
            <a href="#shop-about" class="shop-logo-trigger" aria-label="About Star Frappe"><img src="assets/logo.png" alt="Star Frappe logo"><span>Star Frappe</span></a>
        </div>
        <nav class="sidebar-nav">
            <a href="dashboard.php" class="<?= $currentPage === 'dashboard.php' ? 'active' : '' ?>"><i class="fas fa-chart-pie"></i> <span>Dashboard</span></a>
            <?php if (isStaff()): ?><a href="pos.php" class="<?= $currentPage === 'pos.php' ? 'active' : '' ?>"><i class="fas fa-cash-register"></i> <span>POS System</span></a><?php endif; ?>
            <?php if (isAdmin()): ?><a href="manage.php" class="<?= $currentPage === 'manage.php' ? 'active' : '' ?>"><i class="fas fa-users-cog"></i> <span>Manage Staff/Products</span></a><?php endif; ?>
            <a href="inventory.php" class="active"><i class="fas fa-boxes"></i> <span>Inventory</span></a>
            <a href="expenses.php" class="<?= $currentPage === 'expenses.php' ? 'active' : '' ?>"><i class="fas fa-money-bill-transfer"></i> <span>Expenses</span></a>
            <a href="receipt.php" class="<?= $currentPage === 'receipt.php' ? 'active' : '' ?>"><i class="fas fa-receipt"></i> <span>Receipts</span></a>
            <a href="revenue_reports.php" class="<?= $currentPage === 'revenue_reports.php' ? 'active' : '' ?>"><i class="fas fa-chart-line"></i> <span><?= isAdmin() ? 'Revenue Reports' : 'Daily Sales Report' ?></span></a>
            <a href="logout.php" class="logout-link"><i class="fas fa-sign-out-alt"></i> <span>Logout</span></a>
        </nav>
        <?php require 'includes/shop_sidebar_account.php'; ?>
    </div>
    <?php require 'includes/mobile_navigation.php'; ?>

    <main class="main-wrapper">
        <div class="header">
            <h1><i class="fas fa-boxes"></i> Inventory Management</h1>
        </div>

        <?php if ($message !== ''): ?>
            <div class="alert <?= $messageType === 'success' ? 'success' : 'error' ?>" role="status"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>

        <div class="stats-row">
            <div class="stat-box"><div class="icon" style="background: #1a472a;"><i class="fas fa-box"></i></div><div><h3>Total Items</h3><p><?= $totalItems ?></p></div></div>
            <div class="stat-box"><div class="icon" style="background: #ffc107; color: #1a1a1a;"><i class="fas fa-exclamation-triangle"></i></div><div><h3>Low Stock</h3><p><?= $lowStockCount ?></p></div></div>
            <div class="stat-box"><div class="icon" style="background: #dc3545;"><i class="fas fa-times-circle"></i></div><div><h3>Out of Stock</h3><p><?= $outOfStockCount ?></p></div></div>
        </div>

        <div class="tabs">
            <button type="button" class="tab-btn <?= $activeTab === 'items' ? 'active' : '' ?>" onclick="showTab('items', this)"><i class="fas fa-cubes"></i> Inventory Items</button>
            <button type="button" class="tab-btn <?= $activeTab === 'recipes' ? 'active' : '' ?>" onclick="showTab('recipes', this)"><i class="fas fa-utensils"></i> Product Recipes</button>
            <button type="button" class="tab-btn <?= $activeTab === 'history' ? 'active' : '' ?>" onclick="showTab('history', this)"><i class="fas fa-history"></i> Transaction History</button>
        </div>

        <section class="tab-content <?= $activeTab === 'items' ? 'active' : '' ?>" id="items-tab">
            <div class="grid-2">
                <?php if (isAdmin()): ?>
                    <div class="card">
                        <h2><i class="fas fa-plus-circle"></i> Add New Item</h2>
                        <form method="POST" action="inventory.php?tab=items#items-tab">
                            <div class="form-group"><label for="item-name">Item Name *</label><input id="item-name" type="text" name="item_name" placeholder="e.g., Milk" required></div>
                            <div class="form-row">
                                <div class="form-group"><label for="item-unit">Unit *</label><input id="item-unit" type="text" name="unit" placeholder="kg, liter" required></div>
                                <div class="form-group"><label for="initial-stock">Initial Stock</label><input id="initial-stock" type="number" name="current_stock" step="0.00000001" min="0" value="0"></div>
                            </div>
                            <div class="form-group"><label for="reorder-level">Reorder Level</label><input id="reorder-level" type="number" name="reorder_level" step="0.00000001" min="0" value="10"></div>
                            <button type="submit" name="add_item" class="btn-submit"><i class="fas fa-plus"></i> Add Item</button>
                        </form>
                    </div>
                <?php endif; ?>
                <div class="card" style="<?= !isAdmin() ? 'grid-column: 1 / -1;' : '' ?>">
                    <h2><i class="fas fa-list"></i> Stock Levels</h2>
                    <form method="GET" action="inventory.php#items-tab" class="transaction-filter" style="margin-bottom: 14px;">
                        <input type="hidden" name="tab" value="items">
                        <label for="stock-status-filter">Filter stock status
                            <select id="stock-status-filter" name="stock_status">
                                <option value="all" <?= $stockStatusFilter === 'all' ? 'selected' : '' ?>>All stock</option>
                                <option value="In Stock" <?= $stockStatusFilter === 'In Stock' ? 'selected' : '' ?>>In stock</option>
                                <option value="Low Stock" <?= $stockStatusFilter === 'Low Stock' ? 'selected' : '' ?>>Low stock</option>
                                <option value="Out of Stock" <?= $stockStatusFilter === 'Out of Stock' ? 'selected' : '' ?>>Out of stock</option>
                            </select>
                        </label>
                        <button type="submit">Apply</button>
                        <a href="inventory.php?tab=items#items-tab">Reset</a>
                    </form>
                    <?php if (!$stockFilteredItems): ?>
                        <div class="empty-state"><p><?= !$inventoryItems ? 'No inventory items yet.' : 'No items match this stock status.' ?></p></div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="data-table">
                                <thead><tr><th>Item</th><th>Stock</th><th>Status</th><th>Adjust</th><?php if (isAdmin()): ?><th></th><?php endif; ?></tr></thead>
                                <tbody>
                                    <?php foreach ($stockFilteredItems as $item): ?>
                                        <tr>
                                            <td><strong><?= htmlspecialchars($item['item_name'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                                            <td><strong><?= formatInventoryQuantity($item['current_stock']) ?></strong> <span style="color: #999; font-size: 11px;"><?= htmlspecialchars($item['unit'], ENT_QUOTES, 'UTF-8') ?></span><div style="font-size: 10px; color: #999;">Min: <?= formatInventoryQuantity($item['reorder_level']) ?></div></td>
                                            <td><span class="stock-badge <?= htmlspecialchars(str_replace(' ', '-', $item['status']), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($item['status'], ENT_QUOTES, 'UTF-8') ?></span></td>
                                            <td>
                                                <form method="POST" action="inventory.php?tab=items#items-tab" class="inline-form">
                                                    <input type="hidden" name="item_id" value="<?= (int)$item['inventory_item_id'] ?>">
                                                    <select name="transaction_type" aria-label="Adjustment type"><option value="Add">Add</option><option value="Deduct">Deduct</option></select>
                                                    <input type="number" name="quantity" step="0.00000001" min="0.00000001" placeholder="Qty" aria-label="Quantity" required>
                                                    <button type="submit" name="adjust_stock" class="btn-save" aria-label="Save stock adjustment"><i class="fas fa-check"></i></button>
                                                </form>
                                            </td>
                                            <?php if (isAdmin()): ?><td><a href="inventory.php?tab=items&amp;delete_item=<?= (int)$item['inventory_item_id'] ?>#items-tab" class="btn-delete" onclick="return confirm('Delete this inventory item? Items with transaction history cannot be deleted.')" aria-label="Delete inventory item"><i class="fas fa-trash"></i></a></td><?php endif; ?>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </section>

        <section class="tab-content <?= $activeTab === 'recipes' ? 'active' : '' ?>" id="recipes-tab">
            <div class="grid-2">
                <?php if (isAdmin()): ?>
                    <div class="card">
                        <h2><i class="fas fa-plus"></i> Add Ingredient to Product</h2>
                        <form method="POST" action="inventory.php?tab=recipes#recipes-tab">
                            <div class="form-group"><label for="recipe-product">Product *</label><select id="recipe-product" name="product_id" required><option value="">-- Select product --</option><?php foreach ($products as $product): ?><option value="<?= (int)$product['product_id'] ?>"><?= htmlspecialchars(($product['emoji'] ? $product['emoji'] . ' ' : '') . $product['product_name'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></div>
                            <div class="form-group"><label for="ingredient-item">Ingredient *</label><select id="ingredient-item" name="inventory_item_id" required><option value="">-- Select ingredient --</option><?php foreach ($inventoryItems as $item): ?><option value="<?= (int)$item['inventory_item_id'] ?>" data-stock-unit="<?= htmlspecialchars($item['unit'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($item['item_name'], ENT_QUOTES, 'UTF-8') ?> (<?= formatInventoryQuantity($item['current_stock']) ?> <?= htmlspecialchars($item['unit'], ENT_QUOTES, 'UTF-8') ?>)</option><?php endforeach; ?></select></div>
                            <div class="form-row">
                                <div class="form-group"><label for="ingredient-quantity">Quantity Used *</label><input id="ingredient-quantity" type="number" name="quantity_used" step="0.00000001" min="0.00000001" placeholder="66.67" required></div>
                                <div class="form-group"><label for="ingredient-unit">Unit *</label><input id="ingredient-unit" type="text" name="unit" list="measurement-units" placeholder="g, kg, ml" required></div>
                            </div>
                            <datalist id="measurement-units"><option value="kg"><option value="g"><option value="mg"><option value="lb"><option value="oz"><option value="L"><option value="dL"><option value="mL"><option value="pcs"></datalist>
                            <p id="ingredient-conversion" role="status" aria-live="polite" style="min-height: 20px; margin: -4px 0 12px; color: #666; font-size: 11px;">Select an ingredient and enter its recipe quantity to preview the stock deduction.</p>
                            <button type="submit" name="add_ingredient" class="btn-submit"><i class="fas fa-plus"></i> Add to Recipe</button>
                        </form>
                    </div>
                <?php endif; ?>
                <div class="card" style="<?= !isAdmin() ? 'grid-column: 1 / -1;' : '' ?>">
                    <h2><i class="fas fa-book"></i> Product Recipes</h2>
                    <?php if (!$recipesByProduct): ?>
                        <div class="empty-state"><p>No recipes defined yet.</p></div>
                    <?php else: ?>
                        <?php foreach ($recipesByProduct as $recipe): ?>
                            <div class="recipe-card">
                                <h3><i class="fas fa-coffee" style="margin-right: 8px;"></i><?= htmlspecialchars($recipe['name'], ENT_QUOTES, 'UTF-8') ?></h3>
                                <div class="ingredients-list">
                                    <?php foreach ($recipe['ingredients'] as $ingredient): ?>
                                        <div class="ingredient-chip">
                                            <span><?= htmlspecialchars($ingredient['item_name'], ENT_QUOTES, 'UTF-8') ?>: <?= formatInventoryQuantity($ingredient['quantity_used']) ?> <?= htmlspecialchars($ingredient['unit'], ENT_QUOTES, 'UTF-8') ?></span>
                                            <?php if (isAdmin()): ?><a href="inventory.php?tab=recipes&amp;delete_ingredient=<?= (int)$ingredient['product_ingredient_id'] ?>#recipes-tab" class="remove" onclick="return confirm('Remove this ingredient from the recipe?')" aria-label="Remove ingredient">&times;</a><?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </section>

        <section class="tab-content <?= $activeTab === 'history' ? 'active' : '' ?>" id="history-tab">
            <div class="card">
                <h2><i class="fas fa-history"></i> Stock Transaction History</h2>
                <form method="GET" action="inventory.php#history-tab" class="transaction-filter">
                    <input type="hidden" name="tab" value="history">
                    <label>From date<input type="date" name="transaction_from" value="<?= htmlspecialchars($transactionFrom, ENT_QUOTES, 'UTF-8') ?>" required></label>
                    <label>To date<input type="date" name="transaction_to" value="<?= htmlspecialchars($transactionTo, ENT_QUOTES, 'UTF-8') ?>" required></label>
                    <button type="submit"><i class="fas fa-filter"></i> Filter history</button>
                    <a href="inventory.php?tab=history#history-tab"><i class="fas fa-rotate-left"></i> This month</a>
                </form>
                <?php if (!$transactions): ?>
                    <div class="empty-state"><p>No transactions yet.</p></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="data-table">
                            <thead><tr><th>Date</th><th>Item</th><th>Type</th><th>Quantity</th><th>Staff</th><th>Remarks</th></tr></thead>
                            <tbody>
                                <?php foreach ($transactions as $transaction): ?>
                                    <tr>
                                        <td><?= htmlspecialchars(date('M d, Y h:i A', strtotime($transaction['transaction_date'])), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><strong><?= htmlspecialchars($transaction['item_name'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                                        <td><span class="stock-badge <?= htmlspecialchars($transaction['transaction_type'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($transaction['transaction_type'], ENT_QUOTES, 'UTF-8') ?></span></td>
                                        <td><?= formatInventoryQuantity($transaction['quantity']) ?> <span style="color: #999; font-size: 11px;"><?= htmlspecialchars($transaction['unit'], ENT_QUOTES, 'UTF-8') ?></span></td>
                                        <td><?= htmlspecialchars($transaction['staff_name'] ?? 'N/A', ENT_QUOTES, 'UTF-8') ?></td>
                                        <td style="font-size: 11px; color: #666;"><?= htmlspecialchars($transaction['remarks'] ?? '-', ENT_QUOTES, 'UTF-8') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    </main>
    <?php require 'includes/shop_about.php'; ?>
    <script>
        const inventoryUnitDefinitions = <?= json_encode($inventoryUnitDefinitions, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
        const ingredientItem = document.getElementById('ingredient-item');
        const ingredientQuantity = document.getElementById('ingredient-quantity');
        const ingredientUnit = document.getElementById('ingredient-unit');
        const ingredientConversion = document.getElementById('ingredient-conversion');

        function updateIngredientConversion() {
            if (!ingredientItem || !ingredientQuantity || !ingredientUnit || !ingredientConversion) return;
            const selectedOption = ingredientItem.options[ingredientItem.selectedIndex];
            const stockUnit = selectedOption ? selectedOption.dataset.stockUnit : '';
            const quantity = Number(ingredientQuantity.value);
            const enteredUnit = ingredientUnit.value.trim().toLowerCase();
            const normalizedStockUnit = (stockUnit || '').trim().toLowerCase();
            if (!stockUnit || !Number.isFinite(quantity) || quantity <= 0 || !enteredUnit) {
                ingredientConversion.textContent = 'Select an ingredient and enter its recipe quantity to preview the stock deduction.';
                ingredientConversion.style.color = '#666';
                return;
            }

            const enteredDefinition = inventoryUnitDefinitions[enteredUnit] || null;
            const stockDefinition = inventoryUnitDefinitions[normalizedStockUnit] || null;
            if (enteredDefinition && stockDefinition && enteredDefinition.dimension === stockDefinition.dimension) {
                const stockQuantity = quantity * enteredDefinition.factor / stockDefinition.factor;
                if (stockQuantity < 0.000000005) {
                    ingredientConversion.textContent = 'This quantity is too small to represent in the inventory unit.';
                    ingredientConversion.style.color = '#dc3545';
                } else {
                    ingredientConversion.textContent = `${quantity} ${ingredientUnit.value.trim()} per product = ${stockQuantity.toFixed(8).replace(/0+$/, '').replace(/\.$/, '')} ${stockUnit} deducted from stock.`;
                    ingredientConversion.style.color = '#1a472a';
                }
            } else if (!enteredDefinition && !stockDefinition && enteredUnit === normalizedStockUnit) {
                ingredientConversion.textContent = `${quantity} ${ingredientUnit.value.trim()} per product will be deducted from stock.`;
                ingredientConversion.style.color = '#1a472a';
            } else {
                ingredientConversion.textContent = `Cannot convert ${ingredientUnit.value.trim()} to ${stockUnit}. Use compatible measurement units.`;
                ingredientConversion.style.color = '#dc3545';
            }
        }

        if (ingredientItem && ingredientQuantity && ingredientUnit) {
            [ingredientItem, ingredientQuantity, ingredientUnit].forEach(function (input) {
                input.addEventListener('input', updateIngredientConversion);
                input.addEventListener('change', updateIngredientConversion);
            });
        }

        function showTab(tab, button) {
            document.querySelectorAll('.tab-btn').forEach(function (item) { item.classList.remove('active'); });
            document.querySelectorAll('.tab-content').forEach(function (item) { item.classList.remove('active'); });
            button.classList.add('active');
            document.getElementById(tab + '-tab').classList.add('active');
            const tabParam = new URLSearchParams(window.location.search);
            tabParam.set('tab', tab);
            history.replaceState(null, '', window.location.pathname + '?' + tabParam.toString() + '#' + tab + '-tab');
        }
    </script>
</body>
</html>
