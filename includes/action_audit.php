<?php

function ensureActionAuditTable(PDO $pdo): void
{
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
}

function recordAction(PDO $pdo, string $action, string $entityType, ?int $entityId = null, ?string $details = null): void
{
    ensureActionAuditTable($pdo);
    $userId = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
    $stmt = $pdo->prepare("
        INSERT INTO action_audit (user_id, action, entity_type, entity_id, details)
        VALUES (?, ?, ?, ?, ?)
    ");
    $stmt->execute([$userId, $action, $entityType, $entityId, $details]);
}
