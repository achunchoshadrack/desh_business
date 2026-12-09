<?php
// Sample data population script
// Run this to add sample data for testing the dashboard recent lists

$host = 'localhost';
$dbname = 'desh_business';
$username = 'root';
$password = '';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // Sample products
    $products = [
        ['Laptop Computer', 'High-performance laptop', 999.99, 'Electronics', 50],
        ['Office Chair', 'Ergonomic office chair', 199.99, 'Furniture', 25],
        ['Coffee Maker', 'Professional coffee maker', 149.99, 'Appliances', 15],
        ['Printer Paper', 'A4 printer paper pack', 9.99, 'Office Supplies', 100],
        ['Wireless Mouse', 'Bluetooth wireless mouse', 29.99, 'Electronics', 40]
    ];

    echo "Adding sample products...<br>";
    foreach ($products as $product) {
        $stmt = $pdo->prepare("INSERT IGNORE INTO products (name, description, price, category, stock_quantity, created_at) VALUES (?, ?, ?, ?, ?, NOW())");
        $stmt->execute($product);
    }

    // Sample suppliers
    $suppliers = [
        ['TechCorp Inc', 'tech@techcorp.com', '123 Tech Street, Silicon Valley, CA'],
        ['Office Supplies Co', 'sales@officesupplies.com', '456 Business Ave, New York, NY'],
        ['Global Electronics', 'contact@globalelec.com', '789 Industrial Blvd, Chicago, IL']
    ];

    echo "Adding sample suppliers...<br>";
    foreach ($suppliers as $supplier) {
        $stmt = $pdo->prepare("INSERT IGNORE INTO suppliers (name, contact_info, address, created_at) VALUES (?, ?, ?, NOW())");
        $stmt->execute($supplier);
    }

    // Sample customers
    $customers = [
        ['john_doe', password_hash('pass123', PASSWORD_DEFAULT), 'john@example.com', 'customer'],
        ['jane_smith', password_hash('pass123', PASSWORD_DEFAULT), 'jane@example.com', 'customer'],
        ['bob_johnson', password_hash('pass123', PASSWORD_DEFAULT), 'bob@example.com', 'customer']
    ];

    echo "Adding sample customers...<br>";
    foreach ($customers as $customer) {
        $stmt = $pdo->prepare("INSERT IGNORE INTO users (username, password, email, role, created_at) VALUES (?, ?, ?, ?, NOW())");
        $stmt->execute($customer);
    }

    // Sample orders
    $orders = [
        [1, '2024-01-15 10:30:00', 'delivered', 999.99], // John Doe - Laptop
        [2, '2024-01-16 14:20:00', 'processing', 199.99], // Jane Smith - Chair
        [3, '2024-01-17 09:15:00', 'shipped', 149.99], // Bob Johnson - Coffee Maker
        [1, '2024-01-18 16:45:00', 'pending', 39.98] // John Doe - 4 packs of paper
    ];

    echo "Adding sample orders...<br>";
    foreach ($orders as $order) {
        $stmt = $pdo->prepare("INSERT INTO orders (customer_id, order_date, status, total_amount) VALUES (?, ?, ?, ?)");
        $stmt->execute($order);
    }

    // Sample order items
    $orderItems = [
        [1, 1, 1, 999.99], // Order 1 - Laptop
        [2, 2, 1, 199.99], // Order 2 - Chair
        [3, 3, 1, 149.99], // Order 3 - Coffee Maker
        [4, 4, 4, 9.99]  // Order 4 - 4 packs of paper
    ];

    echo "Adding sample order items...<br>";
    foreach ($orderItems as $item) {
        $stmt = $pdo->prepare("INSERT INTO order_items (order_id, product_id, quantity, price) VALUES (?, ?, ?, ?)");
        $stmt->execute($item);
    }

    // Sample sales (for worker dashboard)
    $sales = [
        [1, 1, 1, 999.99, '2024-01-15'], // John bought laptop
        [2, 2, 1, 199.99, '2024-01-16'], // Jane bought chair
        [3, 3, 1, 149.99, '2024-01-17'], // Bob bought coffee maker
        [1, 5, 2, 29.99, '2024-01-18']  // John bought 2 mice
    ];

    echo "Adding sample sales...<br>";
    foreach ($sales as $sale) {
        $stmt = $pdo->prepare("INSERT INTO sales (customer_id, product_id, quantity, sale_price, sale_date) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute($sale);
    }

    // Sample production runs (for production manager)
    $production = [
        [1, '{"raw_materials": "plastic, metal, electronics"}', 10, '2024-01-10'], // Produced 10 laptops
        [2, '{"raw_materials": "fabric, metal, foam"}', 5, '2024-01-11'], // Produced 5 chairs
        [3, '{"raw_materials": "plastic, metal, heating element"}', 8, '2024-01-12'], // Produced 8 coffee makers
        [5, '{"raw_materials": "plastic, electronics"}', 15, '2024-01-13'] // Produced 15 mice
    ];

    echo "Adding sample production runs...<br>";
    foreach ($production as $prod) {
        $stmt = $pdo->prepare("INSERT INTO production (product_id, materials_used, quantity_produced, production_date) VALUES (?, ?, ?, ?)");
        $stmt->execute($prod);
    }

    // Update product stock to reflect sales
    echo "Updating product stock levels...<br>";
    $pdo->exec("UPDATE products SET stock_quantity = stock_quantity - 1 WHERE id = 1"); // Laptop
    $pdo->exec("UPDATE products SET stock_quantity = stock_quantity - 1 WHERE id = 2"); // Chair
    $pdo->exec("UPDATE products SET stock_quantity = stock_quantity - 1 WHERE id = 3"); // Coffee maker
    $pdo->exec("UPDATE products SET stock_quantity = stock_quantity - 4 WHERE id = 4"); // Paper
    $pdo->exec("UPDATE products SET stock_quantity = stock_quantity - 2 WHERE id = 5"); // Mice

    echo "<br><strong>Sample data populated successfully!</strong><br>";
    echo "You can now see recent updates on all dashboards:<br>";
    echo "- Admin Dashboard: Recent Orders<br>";
    echo "- Worker Dashboard: Recent Sales<br>";
    echo "- Production Manager Dashboard: Recent Production<br>";
    echo "<br><em>Note: Login credentials for sample customers: username/password123</em>";

} catch(PDOException $e) {
    echo "Error populating sample data: " . $e->getMessage();
}
?>