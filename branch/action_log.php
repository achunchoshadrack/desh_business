<?php
require_once __DIR__ . '/includes/bootstrap.php';
branch_require_roles(['central_admin','branch_boss','branch_admin']);
$db=branch_db();
$db->exec("CREATE TABLE IF NOT EXISTS branch_action_log (id BIGINT PRIMARY KEY AUTO_INCREMENT, action VARCHAR(100) NOT NULL, details TEXT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
$rows=$db->query("SELECT * FROM branch_action_log ORDER BY id DESC LIMIT 200")->fetchAll();
branch_page_header('System Action Log');
echo'<h2>Branch System Action Log</h2><div class="card"><table class="table"><thead><tr><th>Date</th><th>Action</th><th>Details</th></tr></thead><tbody>';
foreach($rows as$r)echo'<tr><td>'.branch_h($r['created_at']).'</td><td>'.branch_h($r['action']).'</td><td>'.branch_h($r['details']).'</td></tr>';if(!$rows)echo'<tr><td colspan="3">No branch actions logged.</td></tr>';
echo'</tbody></table></div>';branch_page_footer();
