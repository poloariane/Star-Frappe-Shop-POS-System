<?php
require_once '../config/database.php';
requireLogin();

header('Content-Type: application/json');

$action = $_GET['action'] ?? '';

// ============================================
// CREATE SALE
// ============================================
if ($action === 'create' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (!is_array($input) || empty($input['items']) || !is_array($input['items'])) {
        echo json_encode(['success' => false, 'error' => 'No items in order']);
        exit;
    }
    
    if (!is_array($input) || !isset($input['payment_method']) || !isset($input['amount_tendered'])) {
        echo json_encode(['success' => false, 'error' => 'Missing payment information']);
        exit;
    }
    
    try {
        $pdo->beginTransaction();
        
        $staffId = $_SESSION['staff_id'];
        $paymentMethod = $input['payment_method'];
        $amountTendered = floatval($input['amount_tendered']);
        $discountAmount = floatval($input['discount_amount'] ?? 0);
        $referenceNumber = '';
        $validPaymentMethods = ['Cash', 'E-Wallet (GCash)', 'E-Wallet (Maya)', 'E-Wallet (MariBank)', 'E-Wallet (Other E-Wallet)'];
        if (isAdmin()) {
            $validPaymentMethods[] = 'Card';
        }
        if (!in_array($paymentMethod, $validPaymentMethods, true)) {
            throw new InvalidArgumentException('Choose a valid payment method');
        }
        $isEWallet = strpos($paymentMethod, 'E-Wallet (') === 0;
        if ($isEWallet) {
            $referenceNumber = is_string($input['reference_number'] ?? null)
                ? trim($input['reference_number'])
                : '';
            if ($referenceNumber === '' || strlen($referenceNumber) > 120) {
                throw new InvalidArgumentException('Enter a valid e-wallet reference number (up to 120 characters)');
            }
        }
        if (!is_finite($amountTendered) || !is_finite($discountAmount) || $amountTendered < 0 || $discountAmount < 0) {
            throw new InvalidArgumentException('Payment and discount amounts must be valid non-negative amounts');
        }

        $productStmt = $pdo->prepare("SELECT price, default_variant_name, status FROM product WHERE product_id = ? FOR UPDATE");
        $variantStmt = $pdo->prepare("SELECT variant_name, price FROM product_variant WHERE variant_id = ? AND product_id = ?");
        $addonStmt = $pdo->prepare("SELECT addon_name, price FROM product_addon WHERE addon_id = ? AND product_id = ?");
        $normalizedItems = [];
        $grossTotalCents = 0;
        foreach ($input['items'] as $item) {
            if (!is_array($item)) {
                throw new InvalidArgumentException('The order contains an invalid item');
            }
            $productId = filter_var($item['id'] ?? null, FILTER_VALIDATE_INT);
            $quantity = filter_var($item['qty'] ?? null, FILTER_VALIDATE_INT);
            if (!$productId || !$quantity || $quantity < 1) {
                throw new InvalidArgumentException('The order contains an invalid product or quantity');
            }
            $productStmt->execute([$productId]);
            $product = $productStmt->fetch();
            if (!$product || $product['status'] !== 'Available') {
                throw new InvalidArgumentException('A product in this order is unavailable');
            }
            $variantId = null;
            $variantName = $product['default_variant_name'] ?: 'Default';
            $unitPrice = (float)$product['price'];
            if (isset($item['variant_id']) && $item['variant_id'] !== '' && $item['variant_id'] !== null) {
                $variantId = filter_var($item['variant_id'], FILTER_VALIDATE_INT);
                if (!$variantId || $variantId < 1) {
                    throw new InvalidArgumentException('The order contains an invalid product variant');
                }
                $variantStmt->execute([$variantId, $productId]);
                $variant = $variantStmt->fetch();
                if (!$variant) {
                    throw new InvalidArgumentException('A product variant in this order is no longer available');
                }
                $variantName = $variant['variant_name'];
                $unitPrice = (float)$variant['price'];
            }
            $unitPriceCents = (int)round($unitPrice * 100);
            $itemAddons = $item['addons'] ?? [];
            if (!is_array($itemAddons)) {
                throw new InvalidArgumentException('The order contains invalid product add-ons');
            }
            $normalizedAddons = [];
            $seenAddonIds = [];
            foreach ($itemAddons as $selectedAddon) {
                $addonId = filter_var(is_array($selectedAddon) ? ($selectedAddon['id'] ?? null) : null, FILTER_VALIDATE_INT);
                if (!$addonId || $addonId < 1 || isset($seenAddonIds[$addonId])) {
                    throw new InvalidArgumentException('The order contains an invalid or duplicate product add-on');
                }
                $seenAddonIds[$addonId] = true;
                $addonStmt->execute([$addonId, $productId]);
                $addon = $addonStmt->fetch();
                if (!$addon) {
                    throw new InvalidArgumentException('A product add-on in this order is no longer available');
                }
                $addonPriceCents = (int)round((float)$addon['price'] * 100);
                $unitPriceCents += $addonPriceCents;
                $normalizedAddons[] = [
                    'name' => $addon['addon_name'],
                    'price_cents' => $addonPriceCents
                ];
            }
            $lineGrossCents = $unitPriceCents * $quantity;
            $grossTotalCents += $lineGrossCents;
            $normalizedItems[] = [
                'id' => $productId,
                'variant_id' => $variantId,
                'variant_name' => $variantName,
                'addons' => $normalizedAddons,
                'qty' => $quantity,
                'unit_price_cents' => $unitPriceCents,
                'gross_cents' => $lineGrossCents
            ];
        }
        if ($grossTotalCents <= 0) {
            throw new InvalidArgumentException('The order total must be greater than zero');
        }

        $discountCents = (int)round($discountAmount * 100);
        if ($discountCents > $grossTotalCents) {
            throw new InvalidArgumentException('Discount cannot exceed the order subtotal');
        }
        $totalCents = $grossTotalCents - $discountCents;
        $amountTenderedCents = (int)round($amountTendered * 100);
        if ($amountTenderedCents < $totalCents) {
            throw new InvalidArgumentException('Amount received is less than the amount due');
        }
        if ($paymentMethod !== 'Cash' && $amountTenderedCents !== $totalCents) {
            throw new InvalidArgumentException('Non-cash payment amount must match the amount due');
        }
        $changeAmount = $paymentMethod === 'Cash' ? ($amountTenderedCents - $totalCents) / 100 : 0;
        
        $receiptNumber = generateReceiptNumber($pdo);
        $stmt = $pdo->prepare("
            INSERT INTO sale (staff_id, receipt_number, total_amount, status)
            VALUES (?, ?, ?, 'Completed')
        ");
        $stmt->execute([$staffId, $receiptNumber, $totalCents / 100]);
        $receiptId = $pdo->lastInsertId();
        
        // Walang variant_name dito! variant_id lang
        $stmtItem = $pdo->prepare("
            INSERT INTO sale_item (receipt_id, product_id, variant_id, quantity, unit_price, subtotal)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $stmtItemAddon = $pdo->prepare("
            INSERT INTO sale_item_addon (sale_item_id, addon_name, unit_price)
            VALUES (?, ?, ?)
        ");
        
        $allocatedDiscountCents = 0;
        $cumulativeGrossCents = 0;
        $lastItemIndex = count($normalizedItems) - 1;
        foreach ($normalizedItems as $index => $item) {
            $cumulativeGrossCents += $item['gross_cents'];
            $targetAllocatedCents = $index === $lastItemIndex
                ? $discountCents
                : (int)round($discountCents * $cumulativeGrossCents / $grossTotalCents);
            $lineDiscountCents = $targetAllocatedCents - $allocatedDiscountCents;
            $allocatedDiscountCents = $targetAllocatedCents;
            $lineNetCents = $item['gross_cents'] - $lineDiscountCents;

            $stmtItem->execute([
                $receiptId,
                $item['id'],
                $item['variant_id'],
                $item['qty'],
                $item['unit_price_cents'] / 100,
                $lineNetCents / 100
            ]);

            $saleItemId = $pdo->lastInsertId();
            foreach ($item['addons'] as $addon) {
                $stmtItemAddon->execute([$saleItemId, $addon['name'], $addon['price_cents'] / 100]);
            }
            
        }
        
        $stmt = $pdo->prepare("
            INSERT INTO payment (receipt_id, payment_method, amount_received, change_amount, reference_number)
            VALUES (?, ?, ?, ?, ?)
        ");
        $stmt->execute([$receiptId, $paymentMethod, $amountTenderedCents / 100, $changeAmount, $isEWallet ? $referenceNumber : null]);
        
        $pdo->commit();
        
        echo json_encode([
            'success' => true, 
            'receipt_id' => $receiptId,
            'receipt_number' => $receiptNumber
        ]);
    } catch (Exception $e) {
        $pdo->rollBack();
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// ============================================
// VOID SALE
// ============================================
if ($action === 'void' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    $receiptId = intval($input['receipt_id'] ?? 0);
    $reason = trim($input['reason'] ?? 'No reason provided');
    
    if ($receiptId <= 0) {
        echo json_encode(['success' => false, 'error' => 'Invalid receipt ID']);
        exit;
    }
    
    $stmt = $pdo->prepare("SELECT status FROM sale WHERE receipt_id = ?");
    $stmt->execute([$receiptId]);
    $sale = $stmt->fetch();
    
    if (!$sale) {
        echo json_encode(['success' => false, 'error' => 'Sale not found']);
        exit;
    }
    
    if ($sale['status'] === 'Void') {
        echo json_encode(['success' => false, 'error' => 'Sale is already voided']);
        exit;
    }
    
    $success = voidSale($pdo, $receiptId, $reason, $_SESSION['staff_id']);
    
    if ($success) {
        echo json_encode(['success' => true, 'message' => 'Sale voided successfully']);
    } else {
        echo json_encode(['success' => false, 'error' => 'Failed to void sale']);
    }
    exit;
}

// ============================================
// LIST ALL SALES
// ============================================
if ($action === 'list') {
    $stmt = $pdo->query("
        SELECT 
            s.receipt_id,
            s.sale_date,
            s.total_amount,
            s.status,
            s.receipt_number,
            st.name as staff_name,
            p.payment_method
        FROM sale s 
        LEFT JOIN staff st ON s.staff_id = st.staff_id 
        LEFT JOIN payment p ON s.receipt_id = p.receipt_id
        ORDER BY s.sale_date DESC 
        LIMIT 100
    ");
    echo json_encode($stmt->fetchAll());
    exit;
}

// ============================================
// GET SINGLE SALE
// ============================================
if ($action === 'get' && isset($_GET['id'])) {
    $receiptId = intval($_GET['id']);
    
    $stmt = $pdo->prepare("
        SELECT s.receipt_id, s.sale_date, s.total_amount, s.status, s.receipt_number,
               s.void_reason, s.void_date, s.void_by, st.name AS staff_name
        FROM sale s
        LEFT JOIN staff st ON s.staff_id = st.staff_id
        WHERE s.receipt_id = ?
    ");
    $stmt->execute([$receiptId]);
    $sale = $stmt->fetch();
    
    if (!$sale) {
        echo json_encode(['error' => 'Sale not found']);
        exit;
    }
    
    // variant_name ay galing na sa product_variant via LEFT JOIN
    $stmt = $pdo->prepare("
        SELECT 
            si.sale_item_id,
            si.product_id,
            p.product_name,
            p.emoji,
            pv.variant_name,
            si.quantity,
            si.unit_price,
            si.subtotal
        FROM sale_item si 
        JOIN product p ON si.product_id = p.product_id 
        LEFT JOIN product_variant pv ON si.variant_id = pv.variant_id
        WHERE si.receipt_id = ?
    ");
    $stmt->execute([$receiptId]);
    $sale['items'] = $stmt->fetchAll();
    
    $stmt = $pdo->prepare("SELECT * FROM payment WHERE receipt_id = ?");
    $stmt->execute([$receiptId]);
    $sale['payment'] = $stmt->fetch();
    
    $sale['receipt'] = [
        'receipt_number' => $sale['receipt_number'],
        'is_void' => $sale['status'] === 'Void',
        'void_reason' => $sale['void_reason'],
        'void_date' => $sale['void_date'],
        'void_by' => $sale['void_by']
    ];
    
    echo json_encode($sale);
    exit;
}

echo json_encode(['error' => 'Invalid action']);
?>