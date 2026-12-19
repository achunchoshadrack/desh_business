<?php
require_once __DIR__ . '/includes/bootstrap.php';
if (!branch_is_central()) { http_response_code(403); exit('Only the Main Office Admin or Boss can enter a branch from the central portal.'); }
$id = (int)($_GET['id'] ?? 0);
$stmt = $pdo->prepare("SELECT id, branch_name, status FROM branches WHERE id=?");
$stmt->execute([$id]); $b = $stmt->fetch();
if (!$b || $b['status'] !== 'active') { http_response_code(404); exit('Branch not found or inactive.'); }
$_SESSION['branch_id'] = (int)$b['id'];
$_SESSION['branch_name'] = $b['branch_name'];
$_SESSION['branch_central_access'] = true;
$log = $pdo->prepare("INSERT INTO branch_access_log (branch_id, actor_type, actor_id, action) VALUES (?, 'central', ?, 'central_enter')");
$log->execute([$id, (int)$_SESSION['user_id']]);
header('Location: dashboard.php'); exit;
