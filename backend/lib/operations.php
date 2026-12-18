<?php
/** Shared operational records for stock changes and administrator actions. */

function recordInventoryMovement(
    PDO $pdo,
    int $productId,
    int $quantityDelta,
    string $movementType,
    string $referenceType,
    ?int $referenceId,
    string $actor,
    ?int $variantId = null,
    ?string $note = null
): int {
    if ($productId < 1 || $quantityDelta === 0) {
        throw new InvalidArgumentException('Invalid inventory movement.');
    }

    $stmt = $pdo->prepare(
        'INSERT INTO inventory_movements
            (product_id, variant_id, quantity_delta, movement_type, reference_type, reference_id, actor, note)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $productId,
        $variantId,
        $quantityDelta,
        $movementType,
        $referenceType,
        $referenceId,
        mb_substr($actor, 0, 100, 'UTF-8'),
        $note,
    ]);
    return (int)$pdo->lastInsertId();
}

function recordAdminActivity(
    PDO $pdo,
    string $action,
    string $entityType,
    ?int $entityId,
    array $details = []
): void {
    $stmt = $pdo->prepare(
        'INSERT INTO admin_activity_logs
            (admin_id, admin_username, action, entity_type, entity_id, details_json, ip_address)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $detailsJson = json_encode(
        $details,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'cli');

    $stmt->execute([
        isset($_SESSION['admin_id']) ? (int)$_SESSION['admin_id'] : null,
        mb_substr((string)($_SESSION['admin_username'] ?? 'system'), 0, 100, 'UTF-8'),
        mb_substr($action, 0, 100, 'UTF-8'),
        mb_substr($entityType, 0, 60, 'UTF-8'),
        $entityId,
        $detailsJson === false ? null : $detailsJson,
        mb_substr($ip, 0, 45, 'UTF-8'),
    ]);
}
