<?php
require_once "includes/db_connect.php";
try {
    $pdo->exec("ALTER TABLE payments ADD COLUMN IF NOT EXISTS incentives DECIMAL(10,2) DEFAULT 0.00");
    echo "Done";
} catch (Exception $e) {
    echo $e->getMessage();
}