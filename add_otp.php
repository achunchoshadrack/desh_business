<?php
require_once 'includes/db_connect.php';
try { $pdo->exec("ALTER TABLE users ADD COLUMN otp_code VARCHAR(6)"); } catch(Exception $e){}
try { $pdo->exec("ALTER TABLE users ADD COLUMN otp_expiry DATETIME"); } catch(Exception $e){}
echo "done";
