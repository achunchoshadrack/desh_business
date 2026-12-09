<?php
function ensureSaleDeletionRequestsTable(PDO $pdo) {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS sale_deletion_requests (
            id INT PRIMARY KEY AUTO_INCREMENT,
            sale_order_id INT NOT NULL,
            requested_by INT NOT NULL,
            status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
            reviewed_by INT NULL,
            requested_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            reviewed_at TIMESTAMP NULL DEFAULT NULL,
            INDEX idx_sale_deletion_requests_order_status (sale_order_id, status),
            INDEX idx_sale_deletion_requests_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}
