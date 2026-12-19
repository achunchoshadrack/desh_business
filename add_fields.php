<?php
require_once "includes/db_connect.php";
try {
    $pdo->exec("ALTER TABLE sales ADD COLUMN IF NOT EXISTS qty_received INT DEFAULT 0");
    $pdo->exec("ALTER TABLE sales ADD COLUMN IF NOT EXISTS qty_not_received INT DEFAULT 0");
    $pdo->exec("ALTER TABLE sales ADD COLUMN IF NOT EXISTS amount_owed DECIMAL(10,2) DEFAULT 0.00");
    $pdo->exec("ALTER TABLE sales ADD COLUMN IF NOT EXISTS debts DECIMAL(10,2) DEFAULT 0.00");
    echo "Done";
} catch (Exception $e) {
    echo $e->getMessage();
}