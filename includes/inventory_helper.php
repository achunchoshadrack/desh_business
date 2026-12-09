<?php

function recordProducedProductInventory(PDO $pdo, int $productId, int $quantityProduced): void
{
    $stmt = $pdo->prepare("
        SELECT id
        FROM inventory
        WHERE product_id = ?
        ORDER BY last_updated DESC, id DESC
        LIMIT 1
        FOR UPDATE
    ");
    $stmt->execute([$productId]);
    $inventoryId = $stmt->fetchColumn();

    if ($inventoryId !== false) {
        $stmt = $pdo->prepare("
            UPDATE inventory
            SET quantity = quantity + ?, location = 'Main Warehouse',
                last_updated = CURRENT_TIMESTAMP
            WHERE id = ?
        ");
        $stmt->execute([$quantityProduced, $inventoryId]);
        return;
    }

    $stmt = $pdo->prepare("
        INSERT INTO inventory (product_id, quantity, location)
        VALUES (?, ?, 'Main Warehouse')
    ");
    $stmt->execute([$productId, $quantityProduced]);
}
