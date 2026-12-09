<?php
// Database cleanup script to delete all data except admin login information
// Run this once to clear the database while keeping admin users

$host = 'localhost';
$dbname = 'desh_business';
$username = 'root';
$password = '';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // Start transaction for safety
    $pdo->beginTransaction();

    echo "Starting database cleanup...<br>";

    // Delete in order to respect foreign key constraints
    $tablesToClear = [
        'production_materials', // Must be deleted before production
        'financial_reports',    // Independent table
        'receipts',            // References orders
        'order_items',         // References orders and products
        'orders',              // Referenced by order_items and receipts
        'payments',            // References workers
        'production',          // References products
        'supplies',            // References products and suppliers
        'sales',               // References products and users
        'inventory',           // References products
        'purchases',           // References products and suppliers
        'assets',              // Independent table
        'workers',             // Referenced by payments
        'products',            // Referenced by many tables
        'suppliers'            // Referenced by purchases and supplies
    ];

    foreach ($tablesToClear as $table) {
        $pdo->exec("DELETE FROM $table");
        echo "Cleared table: $table<br>";
    }

    // Keep all users with admin-level access.
    $stmt = $pdo->prepare("DELETE FROM users WHERE role NOT IN ('admin', 'boss_ceo', 'secretary')");
    $stmt->execute();
    $deletedUsers = $stmt->rowCount();
    echo "Deleted $deletedUsers non-admin users<br>";

    // Check how many admin users remain
    $stmt = $pdo->query("SELECT COUNT(*) as admin_count FROM users WHERE role IN ('admin', 'boss_ceo', 'secretary')");
    $adminCount = $stmt->fetch()['admin_count'];
    echo "Kept $adminCount admin-level user(s)<br>";

    // Reset auto-increment counters for all tables
    $tablesToReset = array_merge($tablesToClear, ['users']);
    foreach ($tablesToReset as $table) {
        $pdo->exec("ALTER TABLE $table AUTO_INCREMENT = 1");
        echo "Reset auto-increment for: $table<br>";
    }

    // Commit the transaction
    $pdo->commit();

    echo "<br><strong>Database cleanup completed successfully!</strong><br>";
    echo "All business data has been deleted while preserving admin login information.<br>";
    echo "You can now repopulate the database with fresh data if needed.";

} catch(PDOException $e) {
    // Rollback on error
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo "Database cleanup failed: " . $e->getMessage() . "<br>";
    echo "Please make sure the database exists and you have the correct permissions.";
}
?>