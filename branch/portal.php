<?php
require_once __DIR__ . '/includes/bootstrap.php';
if (!branch_is_central()) { header('Location: login.php'); exit; }
$rows = $pdo->query("SELECT id, branch_code, branch_name, address, status FROM branches ORDER BY branch_name")->fetchAll();
branch_page_header('Branch Portal');
echo '<h2>Select a Branch</h2><p>Main Office access: choose an active branch to supervise or operate.</p><div class="dashboard">';
foreach ($rows as $b) {
  echo '<div class="card"><h3>'.branch_h($b['branch_name']).'</h3><p>'.branch_h($b['branch_code']).' · '.branch_h($b['status']).'</p>';
  if ($b['status']==='active') echo '<a class="btn btn-primary" href="enter.php?id='.(int)$b['id'].'">Open Branch</a>';
  echo '</div>';
}
echo '</div><p><a href="../admin/branches.php">Manage branches</a> · <a href="../admin/dashboard.php">Return to Main Office</a></p>';
branch_page_footer();
