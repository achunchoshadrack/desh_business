<?php
// Database update script to add quality and minimum_selling_price fields to products table
// Run this once to update the products table

$host = 'localhost';
$dbname = 'desh_business';
$username = 'root';
$password = '';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // Add quality column
    $sql1 = "ALTER TABLE products MODIFY COLUMN quality VARCHAR(100) DEFAULT 'good'";
    $pdo->exec($sql1);
    echo "Added quality column to products table<br>";

    // Add minimum_selling_price column
    $sql2 = "ALTER TABLE products ADD COLUMN minimum_selling_price DECIMAL(10,2) DEFAULT 0.00 AFTER quality";
    $pdo->exec($sql2);
    echo "Added minimum_selling_price column to products table<br>";

    echo "<br><strong>Database update completed successfully!</strong><br>";
    echo "Products table now includes quality and minimum_selling_price fields.<br>";
    echo "You can now use the updated product management system.";

} catch(PDOException $e) {
    echo "Database update failed: " . $e->getMessage() . "<br>";
    echo "Please make sure the database exists and you have the correct permissions.";
}
?>