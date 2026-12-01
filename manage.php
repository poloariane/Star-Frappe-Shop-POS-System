<?php
require_once 'config/database.php';
requireAdmin();

$message = ''; $messageType = '';
$currentPage = basename($_SERVER['PHP_SELF']);

// ============================================
// ADD PRODUCT (With Image Upload)
// ============================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_product'])) {
    $name = trim($_POST['product_name']);
    $categoryId = intval($_POST['category_id']);
    $price = floatval($_POST['price']);
    $description = trim($_POST['description']);
    $emoji = trim($_POST['emoji']);
    $imagePath = NULL; 
    $defaultVariantName = trim((string)($_POST['default_variant_name'] ?? ''));
    if ($defaultVariantName === '') {
        $defaultVariantName = 'Default';
    }
    $variantNames = $_POST['variant_name'] ?? [];
    $variantPrices = $_POST['variant_price'] ?? [];
    $variants = [];
    $variantError = '';
    $addonNames = $_POST['addon_name'] ?? [];
    $addonPrices = $_POST['addon_price'] ?? [];
    $addons = [];

    if (!is_array($variantNames) || !is_array($variantPrices) || count($variantNames) !== count($variantPrices)) {
        $variantError = 'Invalid product variants';
    } else {
        $seenVariants = [strtolower($defaultVariantName) => true];
        foreach ($variantNames as $index => $variantName) {
            $variantName = trim((string)$variantName);
            $variantPrice = trim((string)$variantPrices[$index]);
            if ($variantName === '' && $variantPrice === '') {
                continue;
            }
            if ($variantName === '' || $variantPrice === '' || !is_numeric($variantPrice) || !is_finite((float)$variantPrice) || (float)$variantPrice <= 0) {
                $variantError = 'Each variant needs a name and a price greater than zero';
                break;
            }
            $variantKey = strtolower($variantName);
            if (strlen($variantName) > 80 || strlen($defaultVariantName) > 80 || isset($seenVariants[$variantKey])) {
                $variantError = 'Option names must be unique and no longer than 80 characters';
                break;
            }
            $seenVariants[$variantKey] = true;
            $variants[] = ['name' => $variantName, 'price' => (float)$variantPrice];
        }
    }
    if (!is_array($addonNames) || !is_array($addonPrices) || count($addonNames) !== count($addonPrices)) {
        $variantError = 'Invalid product add-ons';
    } else {
        $seenAddons = [];
        foreach ($addonNames as $index => $addonName) {
            $addonName = trim((string)$addonName);
            $addonPrice = trim((string)$addonPrices[$index]);
            if ($addonName === '' && $addonPrice === '') {
                continue;
            }
            if ($addonName === '' || $addonPrice === '' || !is_numeric($addonPrice) || !is_finite((float)$addonPrice) || (float)$addonPrice < 0) {
                $variantError = 'Each add-on needs a name and a valid non-negative price';
                break;
            }
            $addonKey = strtolower($addonName);
            if (strlen($addonName) > 80 || isset($seenAddons[$addonKey])) {
                $variantError = 'Add-on names must be unique and no longer than 80 characters';
                break;
            }
            $seenAddons[$addonKey] = true;
            $addons[] = ['name' => $addonName, 'price' => (float)$addonPrice];
        }
    }

    // Image Upload Logic (Inayos ang quotes dito)
    if (isset($_FILES['product_image']) && $_FILES['product_image']['error'] === UPLOAD_ERR_OK) {
        $uploadDir = 'uploads/';
        if (!is_dir($uploadDir)) { 
            mkdir($uploadDir, 0777, true); 
        }
        
        $fileInfo = pathinfo($_FILES['product_image']['name']);
        $ext = strtolower($fileInfo['extension']);
        $allowed = ['jpg', 'jpeg', 'png', 'webp'];
        
        if (in_array($ext, $allowed)) {
            $newFileName = uniqid('prod_') . '.' . $ext;
            $targetFile = $uploadDir . $newFileName;
            
            if (move_uploaded_file($_FILES['product_image']['tmp_name'], $targetFile)) {
                $imagePath = $targetFile; 
            }
        }
    }
    
    if (empty($name) || $price <= 0 || $categoryId <= 0 || strlen($defaultVariantName) > 80 || $variantError !== '') {
        $message = $variantError !== '' ? $variantError : 'Please provide valid product details';
        $messageType = 'error';
    } else {
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("
                INSERT INTO product (product_name, category_id, price, default_variant_name, description, emoji, image_path, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, 'Available')
            ");
            $stmt->execute([$name, $categoryId, $price, $defaultVariantName, $description, $emoji, $imagePath]);
            $productId = (int)$pdo->lastInsertId();
            if ($variants) {
                $variantStmt = $pdo->prepare("INSERT INTO product_variant (product_id, variant_name, price) VALUES (?, ?, ?)");
                foreach ($variants as $variant) {
                    $variantStmt->execute([$productId, $variant['name'], $variant['price']]);
                }
            }
            if ($addons) {
                $addonStmt = $pdo->prepare("INSERT INTO product_addon (product_id, addon_name, price) VALUES (?, ?, ?)");
                foreach ($addons as $addon) {
                    $addonStmt->execute([$productId, $addon['name'], $addon['price']]);
                }
            }
            $pdo->commit();
            $message = 'Product added successfully!';
            $messageType = 'success';
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Product creation failed: ' . $e->getMessage());
            $message = 'Failed to save product and variants. Please try again.';
            $messageType = 'error';
        }
    }
}

// ============================================
// ADD STAFF
// ============================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_staff'])) {
    $username = trim($_POST['username']); $password = $_POST['password']; $name = trim($_POST['name']); $email = trim($_POST['email']); $phone = trim($_POST['phone']); $role = $_POST['role'] ?? 'Staff';
    if (empty($username) || empty($password) || empty($name)) { $message = 'Please fill in all required fields'; $messageType = 'error'; } 
    elseif (!in_array($role, ['Admin', 'Staff'])) { $message = 'Invalid role selected'; $messageType = 'error'; } 
    else {
        $stmt = $pdo->prepare("SELECT staff_id FROM staff WHERE username = ?"); $stmt->execute([$username]);
        if ($stmt->fetch()) { $message = 'Username already exists'; $messageType = 'error'; } 
        else {
            $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("INSERT INTO staff (name, username, password, email, phone, role, status) VALUES (?, ?, ?, ?, ?, ?, 'Active')");
            if ($stmt->execute([$name, $username, $hashedPassword, $email, $phone, $role])) { $message = 'Staff member added successfully!'; $messageType = 'success'; } 
            else { $message = 'Failed to add staff member'; $messageType = 'error'; }
        }
    }
}

// ============================================
// ADD CATEGORY
// ============================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_category'])) {
    $catName = trim($_POST['category_name']);
    if (empty($catName)) { $message = 'Category name is required'; $messageType = 'error'; } 
    else {
        try { $stmt = $pdo->prepare("INSERT INTO category (category_name) VALUES (?)"); $stmt->execute([$catName]); $message = 'Category added successfully!'; $messageType = 'success'; } 
        catch (PDOException $e) { $message = 'Category already exists'; $messageType = 'error'; }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_category'])) {
    $categoryId = intval($_POST['category_id'] ?? 0);
    if ($categoryId <= 0) {
        $message = 'Invalid category selected';
        $messageType = 'error';
    } else {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM product WHERE category_id = ?");
        $stmt->execute([$categoryId]);
        if ((int)$stmt->fetchColumn() > 0) {
            $message = 'This category is assigned to products. Reassign or delete those products before deleting the category.';
            $messageType = 'error';
        } else {
            $stmt = $pdo->prepare("DELETE FROM category WHERE category_id = ?");
            $stmt->execute([$categoryId]);
            if ($stmt->rowCount() > 0) {
                $message = 'Category deleted successfully!';
                $messageType = 'success';
            } else {
                $message = 'Category not found';
                $messageType = 'error';
            }
        }
    }
}

// ============================================
// DELETE & TOGGLE ACTIONS
// ============================================
if (isset($_GET['delete_staff'])) {
    $id = intval($_GET['delete_staff']);
    if ($id === $_SESSION['staff_id']) { $message = 'You cannot delete your own account'; $messageType = 'error'; } 
    else { $stmt = $pdo->prepare("DELETE FROM staff WHERE staff_id = ?"); $stmt->execute([$id]); header('Location: manage.php?deleted=staff#staff'); exit; }
}

if (isset($_GET['delete_product'])) { $stmt = $pdo->prepare("DELETE FROM product WHERE product_id = ?"); $stmt->execute([intval($_GET['delete_product'])]); header('Location: manage.php?deleted=product#products'); exit; }

if (isset($_GET['toggle_staff'])) {
    $id = intval($_GET['toggle_staff']);
    if ($id === $_SESSION['staff_id']) { $message = 'You cannot deactivate your own account'; $messageType = 'error'; } 
    else { $stmt = $pdo->prepare("UPDATE staff SET status = IF(status = 'Active', 'Inactive', 'Active') WHERE staff_id = ?"); $stmt->execute([$id]); header('Location: manage.php#staff'); exit; }
}

if (isset($_GET['toggle_product'])) { $stmt = $pdo->prepare("UPDATE product SET status = IF(status = 'Available', 'Unavailable', 'Available') WHERE product_id = ?"); $stmt->execute([intval($_GET['toggle_product'])]); header('Location: manage.php#products'); exit; }

// ============================================
// LOAD DATA
// ============================================
$staffList = $pdo->query("SELECT * FROM staff ORDER BY created_at DESC")->fetchAll();
$productList = $pdo->query("
    SELECT p.*, c.category_name
    FROM product p
    LEFT JOIN category c ON p.category_id = c.category_id
    ORDER BY c.category_name, p.product_name
")->fetchAll();
$productVariants = $pdo->query("SELECT product_id, variant_name, price FROM product_variant ORDER BY variant_name")->fetchAll();
$variantsByProduct = [];
foreach ($productVariants as $variant) {
    $variantsByProduct[$variant['product_id']][] = $variant;
}
$productAddons = $pdo->query("SELECT product_id, addon_name, price FROM product_addon ORDER BY addon_name")->fetchAll();
$addonsByProduct = [];
foreach ($productAddons as $addon) {
    $addonsByProduct[$addon['product_id']][] = $addon;
}
$categories = $pdo->query("SELECT c.category_id, c.category_name, COUNT(p.product_id) AS product_count FROM category c LEFT JOIN product p ON p.category_id = c.category_id GROUP BY c.category_id, c.category_name ORDER BY c.category_name")->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Star Frappe Shop - Manage</title>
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
        
        .tabs { display: flex; gap: 10px; margin-bottom: 25px; }
        .tab-btn { padding: 15px 30px; background: white; border: 2px solid #e8f0e8; border-radius: 12px; cursor: pointer; font-weight: 600; font-size: 15px; transition: all 0.3s; color: #666; display: flex; align-items: center; gap: 10px; }
        .tab-btn.active, .tab-btn:hover { background: #1a472a; color: white; border-color: #1a472a; }
        .tab-content { display: none; }
        .tab-content.active { display: block; }
        
        .grid-2 { display: grid; grid-template-columns: 1fr 1.5fr; gap: 25px; }
        .form-card, .list-card { background: white; padding: 30px; border-radius: 15px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); overflow-x: auto; }
        .form-card h2, .list-card h2 { color: #1a1a1a; margin-bottom: 25px; display: flex; align-items: center; gap: 10px; font-size: 20px; }
        .form-card h2 i, .list-card h2 i { color: #1a472a; }
        
        .form-group { margin-bottom: 18px; }
        .form-group label { display: block; color: #1a1a1a; font-weight: 600; margin-bottom: 8px; font-size: 14px; }
        .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 12px 16px; border: 2px solid #e8f0e8; border-radius: 10px; font-size: 15px; transition: all 0.3s; background: #f8faf8; font-family: inherit; }
        .form-group input:focus, .form-group select:focus, .form-group textarea:focus { outline: none; border-color: #1a472a; background: white; box-shadow: 0 0 0 4px rgba(26, 71, 42, 0.1); }
        .variant-editor { margin: 18px 0; padding: 16px; border: 1px solid #e8f0e8; border-radius: 12px; background: #f8faf8; }
        .variant-editor h3 { margin-bottom: 5px; color: #1a472a; font-size: 15px; }
        .variant-help { margin-bottom: 12px; color: #6d776d; font-size: 12px; line-height: 1.5; }
        .variant-row { display: grid; grid-template-columns: 1fr 1fr auto; gap: 8px; align-items: end; margin-bottom: 10px; }
        .variant-row .form-group { margin: 0; }
        .variant-row label { font-size: 11px; }
        .variant-row input { padding: 9px 10px; }
        .variant-remove { width: 38px; height: 38px; border: 0; border-radius: 8px; background: #f8d7da; color: #a32830; cursor: pointer; }
        .variant-add { padding: 9px 12px; border: 1px solid #1a472a; border-radius: 8px; color: #1a472a; background: white; font-weight: 700; cursor: pointer; }
        .variant-summary { margin-top: 5px; color: #667166; font-size: 12px; }
        /* Product Table Responsive Fix */
.product-list-table { 
    table-layout: auto; 
    min-width: 700px; /* Sapat na para hindi magdikit-dikit */
}

.product-list-table th, 
.product-list-table td { 
    vertical-align: middle; 
    padding: 12px 10px; 
    white-space: normal; /* Payagan mag-wrap ang text kung kinakailangan */
}

.product-list-table td:nth-child(1) { min-width: 150px; } /* Product Name */
.product-list-table td:nth-child(2) { min-width: 140px; } /* Options */
.product-list-table td:nth-child(3) { min-width: 100px; } /* Category */
.product-list-table td:nth-child(4) { min-width: 80px; }  /* Price */
.product-list-table td:nth-child(5) { min-width: 100px; } /* Status */
.product-list-table td:nth-child(6) { min-width: 90px; white-space: nowrap; } /* Actions */

/* Status Badge Fix */
.badge.Available, 
.badge.Unavailable { 
    white-space: nowrap; 
    display: inline-block;
}

/* Product Options Fix */
.product-option-list { 
    display: grid; 
    gap: 4px; 
}

.product-option { 
    line-height: 1.3; 
}

.product-option strong { font-weight: 600; }
.product-option small { color: #667166; margin-left: 5px; white-space: nowrap; }

/* Actions Buttons Fix */
.btn-toggle, .btn-delete {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    margin-bottom: 4px; /* Para hindi magdikit kung mag-wrap man */
}
        .product-option-list { display: grid; gap: 5px; min-width: 0; }
        .product-option { min-width: 0; overflow-wrap: anywhere; word-break: break-word; line-height: 1.35; }
        .product-option strong { font-weight: 600; }
        .product-option small { white-space: nowrap; color: #667166; }
        
        .btn-submit { width: 100%; padding: 14px; background: linear-gradient(135deg, #1a472a 0%, #2d5a27 100%); color: white; border: none; border-radius: 10px; font-size: 15px; font-weight: 700; cursor: pointer; transition: all 0.3s; display: flex; align-items: center; justify-content: center; gap: 10px; }
        .btn-submit:hover { transform: translateY(-2px); box-shadow: 0 10px 30px rgba(26, 71, 42, 0.3); }
        
        .data-table { width: 100%; border-collapse: collapse; }
        .data-table th { text-align: left; padding: 12px; background: #f8faf8; color: #666; font-size: 13px; font-weight: 600; text-transform: uppercase; }
        .data-table td { padding: 14px 12px; border-bottom: 1px solid #f0f0f0; color: #1a1a1a; font-size: 14px; }
        .data-table tr:hover { background: #f8faf8; }
        
        .badge { padding: 4px 12px; border-radius: 20px; font-size: 12px; font-weight: 600; }
        .badge.Drink { background: #e8f0e8; color: #1a472a; }
        .badge.Waffle { background: #fff3e0; color: #e65100; }
        .badge.Admin { background: #ffd700; color: #1a1a1a; }
        .badge.Staff { background: #e8f0e8; color: #1a472a; }
        .badge.Active { background: #d4edda; color: #1a472a; }
        .badge.Inactive { background: #f8d7da; color: #dc3545; }
        .badge.Available { background: #d4edda; color: #1a472a; }
        .badge.Unavailable { background: #f8d7da; color: #dc3545; }
        
        .btn-delete { padding: 6px 12px; background: #f8d7da; color: #dc3545; border: none; border-radius: 8px; cursor: pointer; font-size: 13px; transition: all 0.3s; text-decoration: none; display: inline-block; }
        .btn-delete:hover { background: #dc3545; color: white; }
        .btn-toggle { padding: 6px 12px; background: #fff3cd; color: #856404; border: none; border-radius: 8px; cursor: pointer; font-size: 12px; transition: all 0.3s; text-decoration: none; display: inline-block; margin-right: 4px; }
        .btn-toggle:hover { background: #856404; color: white; }
        
        .alert { padding: 15px 20px; border-radius: 10px; margin-bottom: 20px; display: flex; align-items: center; gap: 10px; }
        .alert.success { background: #d4edda; color: #1a472a; border: 1px solid #c3e6cb; }
        .alert.error { background: #f8d7da; color: #dc3545; border: 1px solid #f5c6cb; }
        
        .section-divider { margin-top: 30px; padding-top: 25px; border-top: 2px solid #f0f0f0; }
        
        @media (max-width: 992px) { 
            .sidebar { width: 70px; } 
            .sidebar-brand span, .sidebar-nav a span { display: none; } 
            .sidebar-nav a i { margin-right: 0; font-size: 22px; } 
            .main-wrapper { margin-left: 70px; } 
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
            <a href="dashboard.php" class="<?= $currentPage == 'dashboard.php' ? 'active' : '' ?>">
                <i class="fas fa-chart-pie"></i> <span>Dashboard</span>
            </a>
            <?php if (isStaff()): ?>
            <a href="pos.php" class="<?= $currentPage == 'pos.php' ? 'active' : '' ?>">
                <i class="fas fa-cash-register"></i> <span>POS System</span>
            </a>
            <?php endif; ?>
            <?php if (isAdmin()): ?>
            <a href="manage.php" class="<?= $currentPage == 'manage.php' ? 'active' : '' ?>">
                <i class="fas fa-users-cog"></i> <span>Manage Staff/Products</span>
            </a>
            <?php endif; ?>
            <a href="inventory.php" class="<?= $currentPage == 'inventory.php' ? 'active' : '' ?>">
                <i class="fas fa-boxes"></i> <span>Inventory</span>
            </a>
            <a href="expenses.php" class="<?= $currentPage == 'expenses.php' ? 'active' : '' ?>">
                <i class="fas fa-money-bill-transfer"></i> <span>Expenses</span>
            </a>
            <a href="receipt.php" class="<?= $currentPage == 'receipt.php' ? 'active' : '' ?>">
                <i class="fas fa-receipt"></i> <span>Receipts</span>
            </a>
            <?php if (isAdmin()): ?>
            <a href="revenue_reports.php" class="<?= $currentPage == 'revenue_reports.php' ? 'active' : '' ?>">
                <i class="fas fa-chart-line"></i> <span>Revenue Reports</span>
            </a>
            <?php endif; ?>
            <a href="logout.php" class="logout-link">
                <i class="fas fa-sign-out-alt"></i> <span>Logout</span>
            </a>
        </nav>
        <?php require 'includes/shop_sidebar_account.php'; ?>
    </div>
    <?php require 'includes/mobile_navigation.php'; ?>

    <div class="main-wrapper">
        <div class="header">
            <h1><i class="fas fa-users-cog"></i> Manage Staff & Products</h1>
        </div>
        
        <?php if ($message): ?>
            <div class="alert <?= $messageType ?>"><i class="fas fa-<?= $messageType === 'success' ? 'check-circle' : 'exclamation-circle' ?>"></i> <?= htmlspecialchars($message) ?></div>
        <?php endif; ?>
        <?php if (isset($_GET['deleted'])): ?>
            <div class="alert success"><i class="fas fa-check-circle"></i> <?= ucfirst(htmlspecialchars($_GET['deleted'])) ?> deleted successfully!</div>
        <?php endif; ?>
        
        <div class="tabs">
            <button class="tab-btn active" onclick="showTab('staff', this)"><i class="fas fa-users"></i> Staff Management</button>
            <button class="tab-btn" onclick="showTab('products', this)"><i class="fas fa-box"></i> Product Management</button>
        </div>
        
        <!-- STAFF TAB -->
        <div class="tab-content active" id="staff-tab">
            <div class="grid-2">
                <div class="form-card">
                    <h2><i class="fas fa-user-plus"></i> Add New Staff</h2>
                    <form method="POST" action="manage.php#staff">
                        <div class="form-group"><label>Full Name *</label><input type="text" name="name" placeholder="Enter full name" required></div>
                        <div class="form-group"><label>Username *</label><input type="text" name="username" placeholder="Enter username" required></div>
                        <div class="form-group"><label>Password *</label><input type="password" name="password" placeholder="Enter password" required minlength="6"></div>
                        <div class="form-group"><label>Role *</label><select name="role" required><option value="Staff">Staff</option><option value="Admin">Admin</option></select></div>
                        <div class="form-group"><label>Email</label><input type="email" name="email" placeholder="Enter email"></div>
                        <div class="form-group"><label>Phone</label><input type="text" name="phone" placeholder="Enter phone number"></div>
                        <button type="submit" name="add_staff" class="btn-submit"><i class="fas fa-plus"></i> Add Staff Member</button>
                    </form>
                </div>
                <div class="list-card">
                    <h2><i class="fas fa-users"></i> Staff Members</h2>
                    <?php if (empty($staffList)): ?>
                        <p style="color: #999; text-align: center; padding: 40px;">No staff members yet</p>
                    <?php else: ?>
                    <table class="data-table">
                        <thead><tr><th>Name</th><th>Username</th><th>Role</th><th>Status</th><th>Actions</th></tr></thead>
                        <tbody>
                            <?php foreach ($staffList as $s): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($s['name']) ?></strong><?php if ($s['email']): ?><div style="font-size: 12px; color: #999;"><?= htmlspecialchars($s['email']) ?></div><?php endif; ?></td>
                                <td><?= htmlspecialchars($s['username']) ?></td>
                                <td><span class="badge <?= $s['role'] ?>"><?= $s['role'] ?></span></td>
                                <td><span class="badge <?= $s['status'] ?>"><?= $s['status'] ?></span></td>
                                <td>
                                    <a href="?toggle_staff=<?= $s['staff_id'] ?>#staff" class="btn-toggle" onclick="return confirm('Toggle status?')"><i class="fas fa-power-off"></i></a>
                                    <a href="?delete_staff=<?= $s['staff_id'] ?>#staff" class="btn-delete" onclick="return confirm('Delete?')"><i class="fas fa-trash"></i></a>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        
        <!-- PRODUCTS TAB -->
        <div class="tab-content" id="products-tab">
            <div class="grid-2">
                <div class="form-card">
                    <h2><i class="fas fa-plus-circle"></i> Add New Product</h2>
                    <form method="POST" action="manage.php#products" enctype="multipart/form-data">
                        <div class="form-group"><label>Product Name *</label><input type="text" name="product_name" placeholder="Enter product name" required></div>
                        <div class="form-group"><label>Category *</label><select name="category_id" required><option value="">-- Select category --</option><?php foreach ($categories as $c): ?><option value="<?= $c['category_id'] ?>"><?= htmlspecialchars($c['category_name']) ?></option><?php endforeach; ?></select></div>
                        <div class="form-group"><label>Price (₱) *</label><input type="number" name="price" placeholder="0.00" step="0.01" min="0" required></div>
                        <div class="form-group"><label>Default option name (optional)</label><input type="text" name="default_variant_name" maxlength="80" placeholder="Leave blank to use Default"><small>For example: Regular or Medium. Blank uses “Default”.</small></div>
                        <section class="variant-editor" aria-labelledby="variant-editor-title">
                            <h3 id="variant-editor-title">Product variants (optional)</h3>
                            <p class="variant-help">Add sizes or other options with their own price. The product’s price above belongs to the default option.</p>
                            <div id="product-variant-rows"></div>
                            <button type="button" class="variant-add" id="add-product-variant"><i class="fas fa-plus"></i> Add variant</button>
                        </section>
                        <section class="variant-editor" aria-labelledby="product-addon-title">
                            <h3 id="product-addon-title">Product add-ons (optional)</h3>
                            <p class="variant-help">Add optional extras customers can select in the POS. Each add-on price is charged per product.</p>
                            <div id="product-addon-rows"></div>
                            <button type="button" class="variant-add" id="add-product-addon"><i class="fas fa-plus"></i> Add add-on</button>
                        </section>
                        
                        <div class="form-group">
                            <label>Product Image (Optional)</label>
                            <input type="file" name="product_image" accept="image/*">
                        </div>
                        <div class="form-group">
                            <label>Emoji (Fallback kung walang image)</label>
                            <input type="text" name="emoji" placeholder="e.g., 🥤" maxlength="5">
                        </div>
                        
                        <div class="form-group"><label>Description</label><textarea name="description" rows="3" placeholder="Product description"></textarea></div>
                        <button type="submit" name="add_product" class="btn-submit"><i class="fas fa-plus"></i> Add Product</button>
                    </form>
                    
                    <div class="section-divider">
                        <h2><i class="fas fa-tag"></i> Add New Category</h2>
                        <form method="POST" action="manage.php#products">
                            <div class="form-group"><label>Category Name *</label><input type="text" name="category_name" placeholder="e.g., Cake" required></div>
                            <button type="submit" name="add_category" class="btn-submit"><i class="fas fa-plus"></i> Add Category</button>
                        </form>
                        <h3 style="margin: 22px 0 10px; color: #1a472a;">Existing Categories</h3>
                        <?php if (empty($categories)): ?>
                            <p style="color: #999;">No categories have been added.</p>
                        <?php else: ?>
                        <table class="data-table">
                            <thead><tr><th>Category</th><th>Products</th><th>Action</th></tr></thead>
                            <tbody>
                                <?php foreach ($categories as $category): ?>
                                <tr>
                                    <td><?= htmlspecialchars($category['category_name']) ?></td>
                                    <td><?= (int)$category['product_count'] ?></td>
                                    <td>
                                        <form method="POST" action="manage.php#products" onsubmit="return confirm('Delete this category? Categories assigned to products cannot be deleted.');">
                                            <input type="hidden" name="category_id" value="<?= (int)$category['category_id'] ?>">
                                            <button type="submit" name="delete_category" class="btn-delete" aria-label="Delete <?= htmlspecialchars($category['category_name']) ?> category"><i class="fas fa-trash"></i> Delete</button>
                                        </form>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                        <?php endif; ?>
                    </div>
                </div>
                
                <div class="list-card">
                    <h2><i class="fas fa-box"></i> Product List (<?= count($productList) ?>)</h2>
                    <?php if (empty($productList)): ?>
                        <p style="color: #999; text-align: center; padding: 40px;">No products yet</p>
                    <?php else: ?>
                    <table class="data-table product-list-table">
                        <thead><tr><th>Product</th><th>Options</th><th>Category</th><th>Price</th><th>Status</th><th>Actions</th></tr></thead>
                        <tbody>
                            <?php foreach ($productList as $p): ?>
                            <tr>
                                <td>
                                    <?php if (!empty($p['image_path'])): ?>
                                        <img src="<?= htmlspecialchars($p['image_path']) ?>" style="width: 35px; height: 35px; object-fit: cover; border-radius: 6px; margin-right: 8px; vertical-align: middle;">
                                    <?php else: ?>
                                        <span style="font-size: 20px; margin-right: 8px;"><?= $p['emoji'] ?? '🍽️' ?></span>
                                    <?php endif; ?>
                                    <?= htmlspecialchars($p['product_name']) ?>
                                </td>
                                <td>
                                    <div class="product-option-list">
                                        <div class="product-option"><strong><?= htmlspecialchars($p['default_variant_name'] ?: 'Default') ?></strong> <small>₱<?= number_format($p['price'], 2) ?></small></div>
                                        <?php foreach ($variantsByProduct[$p['product_id']] ?? [] as $variant): ?>
                                            <div class="product-option"><strong><?= htmlspecialchars($variant['variant_name']) ?></strong> <small>₱<?= number_format($variant['price'], 2) ?></small></div>
                                        <?php endforeach; ?>
                                        <?php foreach ($addonsByProduct[$p['product_id']] ?? [] as $addon): ?>
                                            <div class="product-option"><strong>Add-on: <?= htmlspecialchars($addon['addon_name']) ?></strong> <small>₱<?= number_format($addon['price'], 2) ?></small></div>
                                        <?php endforeach; ?>
                                    </div>
                                </td>
                                <td><span class="badge <?= $p['category_name'] ?>"><?= htmlspecialchars($p['category_name']) ?></span></td>
                                <td>₱<?= number_format($p['price'], 2) ?></td>
                                <td><span class="badge <?= $p['status'] ?>"><?= $p['status'] ?></span></td>
                                <td>
    <div style="display: flex; gap: 6px; align-items: center; flex-wrap: nowrap;">
        <a href="?toggle_product=<?= $p['product_id'] ?>" class="btn-toggle" title="Toggle Availability" onclick="return confirm('Toggle availability?')"><i class="fas fa-power-off"></i></a>
        <a href="?delete_product=<?= $p['product_id'] ?>#products" class="btn-delete" title="Delete Product" onclick="return confirm('Delete?')"><i class="fas fa-trash"></i></a>
    </div>
</td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <script>
            const variantRows = document.getElementById('product-variant-rows');
            document.getElementById('add-product-variant').addEventListener('click', function () {
                const row = document.createElement('div');
                row.className = 'variant-row';
                row.innerHTML = `
                    <div class="form-group">
                        <label>Variant name</label>
                        <input type="text" name="variant_name[]" maxlength="80" placeholder="e.g., Large">
                    </div>
                    <div class="form-group">
                        <label>Variant price (₱)</label>
                        <input type="number" name="variant_price[]" min="0.01" step="0.01" placeholder="0.00">
                    </div>
                    <button type="button" class="variant-remove" aria-label="Remove variant"><i class="fas fa-trash"></i></button>
                `;
                row.querySelector('.variant-remove').addEventListener('click', function () {
                    row.remove();
                });
                variantRows.appendChild(row);
                row.querySelector('input').focus();
            });

            const addonRows = document.getElementById('product-addon-rows');
            document.getElementById('add-product-addon').addEventListener('click', function () {
                const row = document.createElement('div');
                row.className = 'variant-row';
                row.innerHTML = `
                    <div class="form-group">
                        <label>Add-on name</label>
                        <input type="text" name="addon_name[]" maxlength="80" placeholder="e.g., Tapioca pearls">
                    </div>
                    <div class="form-group">
                        <label>Add-on price (₱)</label>
                        <input type="number" name="addon_price[]" min="0" step="0.01" placeholder="0.00">
                    </div>
                    <button type="button" class="variant-remove" aria-label="Remove add-on"><i class="fas fa-trash"></i></button>
                `;
                row.querySelector('.variant-remove').addEventListener('click', function () {
                    row.remove();
                });
                addonRows.appendChild(row);
                row.querySelector('input').focus();
            });

            function showTab(tab, btn) {
                document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
                document.querySelectorAll('.tab-content').forEach(c => c.classList.remove('active'));
                btn.classList.add('active');
                document.getElementById(tab + '-tab').classList.add('active');
            }
            if (window.location.hash === '#products' || window.location.hash === '#staff') {
                const tab = window.location.hash.slice(1);
                const tabIndex = tab === 'products' ? 1 : 0;
                showTab(tab, document.querySelectorAll('.tab-btn')[tabIndex]);
            }
        </script>
    </div>
<?php require 'includes/shop_about.php'; ?>
</body>
</html>