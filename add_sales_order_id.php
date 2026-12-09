<?php
require_once 'includes/auth.php';
requireRole('admin');
require_once 'includes/db_connect.php';

try {
    $column = $pdo->query("SHOW COLUMNS FROM sales LIKE 'sale_order_id'")->fetch();
    if (!$column) {
        $pdo->exec('ALTER TABLE sales ADD COLUMN sale_order_id INT NULL AFTER id');
    }

    echo 'Sales order grouping is ready.';
} catch (PDOException $e) {
    http_response_code(500);
    echo 'Failed to update the sales table: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
}