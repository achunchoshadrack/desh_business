<?php
require_once 'includes/db_connect.php';
try { $pdo->exec("ALTER TABLE workers ADD COLUMN full_name VARCHAR(255)"); } catch(Exception $e){}
try { $pdo->exec("ALTER TABLE workers ADD COLUMN id_number VARCHAR(100)"); } catch(Exception $e){}
try { $pdo->exec("ALTER TABLE workers ADD COLUMN date_of_birth DATE"); } catch(Exception $e){}
try { $pdo->exec("ALTER TABLE workers ADD COLUMN photo VARCHAR(255)"); } catch(Exception $e){}
try { $pdo->exec("ALTER TABLE workers ADD COLUMN phone VARCHAR(50)"); } catch(Exception $e){}
try { $pdo->exec("ALTER TABLE workers ADD COLUMN address TEXT"); } catch(Exception $e){}
echo "done";
