<?php
session_start();
require_once __DIR__ . '/post_redirect.php';
startPostRedirectBuffer();

// Include database connection
require_once 'db_connect.php';
require_once __DIR__ . '/license.php';

// Ensure status column exists
try { $pdo->exec("ALTER TABLE users ADD COLUMN status VARCHAR(10) DEFAULT 'active'"); } catch (Exception $e) {}
try { $pdo->exec("ALTER TABLE users MODIFY COLUMN role ENUM('admin', 'boss_ceo', 'secretary', 'production_manager', 'production_sales_delivery_manager', 'cashier', 'worker', 'sales_agent', 'customer') NOT NULL"); } catch (Exception $e) {}
try { $pdo->exec("ALTER TABLE sales MODIFY COLUMN delivery_status ENUM('loading', 'on_road', 'delivered', 'pending', 'cancelled') NOT NULL DEFAULT 'loading'"); } catch (Exception $e) {}
replayPostResult($pdo);

// Function to check if user is logged in
function isLoggedIn(): bool {
    return isset($_SESSION['user_id']);
}

function isAdminRole(string $role): bool {
    return in_array($role, ['admin', 'boss_ceo', 'secretary'], true);
}

function isAccountCreatingAdmin(): bool {
    return ($_SESSION['role'] ?? null) === 'admin';
}

function isValidUserRole(string $role): bool {
    return in_array($role, ['admin', 'boss_ceo', 'secretary', 'production_manager', 'production_sales_delivery_manager', 'cashier', 'worker', 'sales_agent', 'customer'], true);
}

// Function to check user role
function hasRole(string $role): bool {
    if ($role === 'admin') {
        return isset($_SESSION['role']) && isAdminRole($_SESSION['role']);
    }

    return isset($_SESSION['role']) && $_SESSION['role'] === $role;
}

// Function to require login
function requireLogin(bool $requireLicense = true): void {
    $scriptPath = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    $applicationBase = rtrim(str_replace('\\', '/', dirname(dirname($scriptPath))), '/');
    if (!isLoggedIn()) {
        header('Location: ' . $applicationBase . '/login.php');
        exit();
    }

    // Auto sign out after 12 hours if user has not signed out
    $loginTime = $_SESSION['login_time'] ?? 0;
    if ($loginTime > 0 && (time() - $loginTime) > (12 * 60 * 60)) {
        session_destroy();
        header('Location: ' . $applicationBase . '/login.php?expired=1');
        exit();
    }

    global $pdo;
    $stmt = $pdo->prepare("SELECT status FROM users WHERE id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $row = $stmt->fetch();
    if (!$row || ($row['status'] ?? 'active') !== 'active') {
        session_destroy();
        header('Location: ' . $applicationBase . '/login.php');
        exit();
    }

    if ($requireLicense) {
        requireActiveSoftwareLicense($pdo);
    }
}

// Function to require specific role
/** @param string|string[] $role */
function requireRole($role): void {
    requireLogin();
    
    // Handle array of roles
    if (is_array($role)) {
        $hasValidRole = false;
        foreach ($role as $validRole) {
            if (hasRole($validRole)) {
                $hasValidRole = true;
                break;
            }
        }
        if (!$hasValidRole) {
            header('Location: index.php');
            exit();
        }
    } else {
        // Handle single role (backward compatibility)
        if (!hasRole($role)) {
            header('Location: index.php');
            exit();
        }
    }
}

// Function to login user
function loginUser(string $username, string $password): bool {
    global $pdo;

$stmt = $pdo->prepare("SELECT id, username, password, role, status FROM users WHERE username = ?");
$stmt->execute([$username]);
$user = $stmt->fetch();

if ($user && password_verify($password, $user['password']) && ($user['status'] ?? 'active') === 'active') {
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['role'] = $user['role'];
        return true;
    }
    return false;
}

// Function to logout user
function logoutUser() {
    session_destroy();
    header('Location: index.php');
    exit();
}

// Function to register new user (for customers)
function registerUser(string $username, string $password, string $email, string $role = 'customer'): bool {
    global $pdo;

    // Check if username or email already exists
    $stmt = $pdo->prepare("SELECT id FROM users WHERE username = ? OR email = ?");
    $stmt->execute([$username, $email]);
    if ($stmt->fetch()) {
        return false; // User already exists
    }

    $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
    $stmt = $pdo->prepare("INSERT INTO users (username, password, email, role) VALUES (?, ?, ?, ?)");
    return $stmt->execute([$username, $hashedPassword, $email, $role]);
}

// Function to get current user info
function getCurrentUser() {
    if (!isLoggedIn()) return null;

    global $pdo;
    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    return $stmt->fetch();
}
?>