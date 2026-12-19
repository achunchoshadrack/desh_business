<?php
require_once __DIR__ . '/includes/bootstrap.php';
if (branch_is_central()) {
    unset($_SESSION['branch_id'], $_SESSION['branch_name'], $_SESSION['branch_central_access']);
    header('Location: portal.php'); exit;
}
unset($_SESSION['branch_id'], $_SESSION['branch_name'], $_SESSION['branch_user_id'], $_SESSION['branch_role'], $_SESSION['branch_username'], $_SESSION['branch_central_access']);
header('Location: login.php'); exit;
