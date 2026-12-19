<?php
require_once __DIR__ . '/includes/bootstrap.php';
branch_require_roles(['central_admin','branch_boss','branch_admin','sales_agent','cashier']);
branch_page_header('Profile');
$name=branch_is_central()?'Main Office Supervisor':($_SESSION['branch_username']??'Branch User');
echo'<h2>Profile</h2><div class="card"><p><strong>User:</strong> '.branch_h($name).'</p><p><strong>Role:</strong> '.branch_h(branch_role()).'</p><p><strong>Branch:</strong> '.branch_h($_SESSION['branch_name']??'').'</p></div>';
branch_page_footer();
