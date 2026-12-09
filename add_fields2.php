<?php
require_once "includes/db_connect.php";
$cols = ['qty_received','qty_not_received','amount_owed'];
foreach ($cols as $c) {
    try {
        if ($c == 'amount_owed') {
            $pdo->exec("ALTER TABLE sales ADD $c DECIMAL(10,2) DEFAULT 0.00");
        } else {
            $pdo->exec("ALTER TABLE sales ADD $c INT DEFAULT 0");
        }
        echo "Added $c\n";
    } catch (Exception $e) {
        echo "Err $c: ".$e->getMessage()."\n";
    }
}