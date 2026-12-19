<?php
require_once '../includes/auth.php';
requireLogin();
require_once '../includes/db_connect.php';
require_once '../includes/action_audit.php';

$pageTitle = 'Available Products';

$user = getCurrentUser();

// Get all available products
$products = $pdo->query("SELECT * FROM products WHERE stock_quantity > 0 ORDER BY name")->fetchAll();

// Handle order placement
$message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['place_order'])) {
    $product_id = intval($_POST['product_id']);
    $quantity = intval($_POST['quantity']);

    // Check if product exists and has enough stock
    $product = $pdo->prepare("SELECT * FROM products WHERE id = ? AND stock_quantity >= ?");
    $product->execute([$product_id, $quantity]);
    $product = $product->fetch();

    if ($product && $quantity > 0) {
        // Calculate total
        $total_amount = $product['minimum_selling_price'] * $quantity;

        // Start transaction
        $pdo->beginTransaction();

        try {
            // Insert order
            $stmt = $pdo->prepare("INSERT INTO orders (customer_id, total_amount) VALUES (?, ?)");
            $stmt->execute([$user['id'], $total_amount]);
            $order_id = $pdo->lastInsertId();

            // Insert order item
            $stmt = $pdo->prepare("INSERT INTO order_items (order_id, product_id, quantity, price) VALUES (?, ?, ?, ?)");
            $stmt->execute([$order_id, $product_id, $quantity, $product['minimum_selling_price']]);

            // Update product stock
            $stmt = $pdo->prepare("UPDATE products SET stock_quantity = stock_quantity - ? WHERE id = ?");
            $stmt->execute([$quantity, $product_id]);

            $pdo->commit();
            recordAction($pdo, 'Created order', 'order', (int) $order_id, 'Product: ' . $product['name'] . ', quantity: ' . $quantity);

            // Send email confirmation
            require_once '../includes/mailer.php';
            $orderDetails = "<tr><td>" . htmlspecialchars($product['name']) . "</td><td>$quantity</td><td>$" . number_format($product['minimum_selling_price'], 2) . "</td><td>$" . number_format($total_amount, 2) . "</td></tr>";
            sendOrderConfirmation($user['email'], $user['username'], $order_id, $orderDetails);

            // Send admin notification
            sendAdminNotification('New Order Placed', "Order #$order_id placed by " . $user['username'] . " for " . $product['name'] . " (Qty: $quantity, Price: " . number_format($product['minimum_selling_price'], 2) . " XAF)");

            $message = 'Order placed successfully! Order ID: ' . $order_id . '. Confirmation email sent.';
        } catch (Exception $e) {
            $pdo->rollBack();
            $message = 'Failed to place order. Please try again.';
        }
    } else {
        $message = 'Product not available or insufficient stock.';
    }
}
?>

<?php include '../includes/header.php'; ?>

<h2>Available Products</h2>

<?php if ($message): ?>
    <div class="success-message"><?php echo htmlspecialchars($message); ?></div>
<?php endif; ?>

<div class="products-grid" style="display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); gap: 20px;">
    <?php foreach ($products as $product): ?>
    <div class="card">
        <h3><?php echo htmlspecialchars($product['name']); ?></h3>
        <p><?php echo htmlspecialchars($product['description']); ?></p>
        <p><strong>Price:</strong> <?php echo number_format($product['minimum_selling_price'], 2); ?> XAF</p>
        <p><strong>Stock:</strong> <?php echo $product['stock_quantity']; ?></p>
        <p><strong>Category:</strong> <?php echo htmlspecialchars($product['category']); ?></p>

        <form method="POST" action="">
            <input type="hidden" name="product_id" value="<?php echo $product['id']; ?>">
            <div class="form-group">
                <label for="quantity_<?php echo $product['id']; ?>">Quantity:</label>
                <input type="number" id="quantity_<?php echo $product['id']; ?>" name="quantity" min="1" max="<?php echo $product['stock_quantity']; ?>" value="1" required>
            </div>
            <button type="submit" name="place_order" class="btn btn-primary">Order Now</button>
        </form>
    </div>
    <?php endforeach; ?>
</div>

<?php if (empty($products)): ?>
    <p>No products available at the moment.</p>
<?php endif; ?>

<?php include '../includes/footer.php'; ?>