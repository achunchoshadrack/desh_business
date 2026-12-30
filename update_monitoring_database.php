<?php
require_once 'includes/db_connect.php';
require_once 'includes/sales_payment_schema.php';

try {
    // Check if columns exist before adding them
    $columns_to_add = [
        'payment_status' => "ENUM('pending', 'partial', 'paid', 'overdue') DEFAULT 'pending'",
        'amount_paid' => "DECIMAL(10,2) DEFAULT 0.00",
        'delivery_status' => "ENUM('loading', 'on_road', 'delivered', 'pending', 'cancelled') DEFAULT 'loading'",
        'due_date' => "DATE",
        'notes' => "TEXT"
    ];
    
    foreach ($columns_to_add as $column => $definition) {
        // Check if column exists
        $result = $pdo->query("SHOW COLUMNS FROM sales LIKE '$column'");
        if ($result->rowCount() == 0) {
            $pdo->exec("ALTER TABLE sales ADD COLUMN $column $definition");
            echo "Added column '$column' to sales table.\n";
        } else {
            echo "Column '$column' already exists in sales table.\n";
        }
    }
    
    // Create payments table
    $pdo->exec("CREATE TABLE IF NOT EXISTS payments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        sale_id INT NOT NULL,
        customer_id INT NOT NULL,
        amount DECIMAL(10,2) NOT NULL,
        payment_method ENUM('cash', 'bank_transfer', 'mobile_money', 'credit') DEFAULT 'cash',
        payment_date DATETIME DEFAULT CURRENT_TIMESTAMP,
        received_by INT,
        notes TEXT,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (sale_id) REFERENCES sales(id) ON DELETE CASCADE,
        FOREIGN KEY (customer_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY (received_by) REFERENCES users(id) ON DELETE SET NULL
    )");
    ensureSalesPaymentSchema($pdo);
    echo "Created payments table.\n";
    
    // Create debt_management table
    $pdo->exec("CREATE TABLE IF NOT EXISTS debt_management (
        id INT AUTO_INCREMENT PRIMARY KEY,
        customer_id INT NOT NULL UNIQUE,
        total_debt DECIMAL(10,2) DEFAULT 0.00,
        last_payment_date DATE,
        payment_plan TEXT,
        status ENUM('active', 'settled', 'defaulted') DEFAULT 'active',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY (customer_id) REFERENCES users(id) ON DELETE CASCADE
    )");
    echo "Created debt_management table.\n";
    
    // Create order_tracking table for detailed monitoring
    $pdo->exec("CREATE TABLE IF NOT EXISTS order_tracking (
        id INT AUTO_INCREMENT PRIMARY KEY,
        sale_id INT NOT NULL,
        status ENUM('ordered', 'confirmed', 'prepared', 'delivered', 'cancelled') DEFAULT 'ordered',
        quantity_delivered INT DEFAULT 0,
        delivery_date DATETIME,
        worker_id INT,
        notes TEXT,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (sale_id) REFERENCES sales(id) ON DELETE CASCADE,
        FOREIGN KEY (worker_id) REFERENCES users(id) ON DELETE SET NULL
    )");
    echo "Created order_tracking table.\n";
    
    // Update existing sales to have default values
    $pdo->exec("UPDATE sales SET payment_status = 'paid', amount_paid = (quantity * sale_price), delivery_status = 'delivered' WHERE payment_status IS NULL OR payment_status = ''");
    echo "Updated existing sales with default payment and delivery status.\n";
    
    echo "Database updated successfully for monitoring system!\n";
    
} catch (PDOException $e) {
    echo "Error updating database: " . $e->getMessage() . "\n";
}
?>