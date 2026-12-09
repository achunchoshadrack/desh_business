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

    $sql = "ALTER TABLE users MODIFY COLUMN role ENUM('admin', 'boss_ceo', 'secretary', 'production_manager', 'worker', 'customer') NOT NULL";
    $pdo->exec($sql);

    echo "Database updated successfully! BOSS (CEO) and Secretary roles are now available.<br>";
    echo "You can create these accounts from the admin panel.";

} catch(PDOException $e) {
    echo "Database update failed: " . $e->getMessage() . "<br>";
    echo "Please make sure the database exists and you have the correct permissions.";
}
?>