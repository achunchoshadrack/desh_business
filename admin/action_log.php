<?php
require_once '../includes/auth.php';
requireRole('admin');
require_once '../includes/db_connect.php';
require_once '../includes/action_audit.php';
ensureActionAuditTable($pdo);

$pageTitle = 'Action Log';
$actions = $pdo->query("
    SELECT a.*, u.username, u.full_name
    FROM action_audit a
    LEFT JOIN users u ON u.id = a.user_id
    ORDER BY a.created_at DESC, a.id DESC
")->fetchAll();

include '../includes/header.php';
?>
<h2>System Action Log</h2>
<div class="card">
    <div class="table-responsive">
        <table class="table">
            <thead>
                <tr>
                    <th>Date &amp; Time</th>
                    <th>User</th>
                    <th>Action</th>
                    <th>Record</th>
                    <th>Details</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$actions): ?>
                    <tr><td colspan="5">No recorded actions.</td></tr>
                <?php else: ?>
                    <?php foreach ($actions as $action): ?>
                        <tr>
                            <td><?php echo htmlspecialchars($action['created_at']); ?></td>
                            <td><?php echo htmlspecialchars(trim((string) ($action['full_name'] ?: $action['username'] ?: 'System'))); ?></td>
                            <td><?php echo htmlspecialchars($action['action']); ?></td>
                            <td><?php echo htmlspecialchars($action['entity_type']); ?><?php echo $action['entity_id'] ? ' #' . (int) $action['entity_id'] : ''; ?></td>
                            <td><?php echo htmlspecialchars($action['details'] ?? ''); ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php include '../includes/footer.php'; ?>
