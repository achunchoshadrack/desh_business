<?php
// Database update script to add BOSS (CEO) and Secretary roles.
// Run this once to update the users table ENUM.

$host = 'localhost';
$dbname = 'desh_business';
$username = 'root';
$password = '';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $sql = "ALTER TABLE users MODIFY COLUMN role ENUM('admin', 'boss_ceo', 'secretary', 'production_manager', 'production_sales_delivery_manager', 'cashier', 'worker', 'sales_agent', 'customer') NOT NULL";
    $pdo->exec($sql);

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS action_audit (
            id INT PRIMARY KEY AUTO_INCREMENT,
            user_id INT NULL,
            action VARCHAR(100) NOT NULL,
            entity_type VARCHAR(50) NOT NULL,
            entity_id INT NULL,
            details TEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_action_audit_created_at (created_at),
            INDEX idx_action_audit_user_id (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    echo "Database updated successfully! BOSS (CEO), Secretary roles, and action audit logging are now available.<br>";
    echo "You can create these accounts from the admin panel.";

} catch(PDOException $e) {
    echo "Database update failed: " . $e->getMessage() . "<br>";
    echo "Please make sure the database exists and you have the correct permissions.";
}
?>