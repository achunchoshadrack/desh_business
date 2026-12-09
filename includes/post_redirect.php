<?php

function startPostRedirectBuffer(): void
{
    $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' ||
        stripos($accept, 'text/html') === false ||
        !empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
        return;
    }

    ob_start();
    register_shutdown_function('redirectPostResult');
}

function replayPostResult(PDO $pdo): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        return;
    }

    $token = $_GET['__post_result'] ?? '';
    if (!is_string($token) || !preg_match('/^[a-f0-9]{32}$/', $token)) {
        return;
    }

    $result = $_SESSION['__post_redirect_results'][$token] ?? null;
    unset($_SESSION['__post_redirect_results'][$token]);
    if (!is_array($result) || ($result['expires'] ?? 0) < time() ||
        ($result['user_id'] ?? null) !== ($_SESSION['user_id'] ?? null) ||
        ($result['role'] ?? null) !== ($_SESSION['role'] ?? null)) {
        return;
    }

    if (isset($_SESSION['user_id'])) {
        $stmt = $pdo->prepare('SELECT status FROM users WHERE id = ?');
        $stmt->execute([$_SESSION['user_id']]);
        $user = $stmt->fetch();
        if (!$user || ($user['status'] ?? 'active') !== 'active') {
            return;
        }

        requireActiveSoftwareLicense($pdo);
    }

    echo $result['body'];
    exit();
}

function redirectPostResult(): void
{
    if (http_response_code() !== 200 || headers_sent()) {
        return;
    }

    foreach (headers_list() as $header) {
        if (stripos($header, 'Location:') === 0 ||
            (stripos($header, 'Content-Type:') === 0 && stripos($header, 'text/html') === false)) {
            return;
        }
    }

    $body = ob_get_contents();
    if (!is_string($body) || !preg_match('/<html\b/i', $body)) {
        return;
    }

    $requestUri = $_SERVER['REQUEST_URI'] ?? '';
    if (!is_string($requestUri) || $requestUri === '' || $requestUri[0] !== '/' ||
        preg_match('/[\r\n]/', $requestUri)) {
        return;
    }

    $fatalError = error_get_last();
    if ($fatalError && in_array($fatalError['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        return;
    }

    $token = bin2hex(random_bytes(16));
    $_SESSION['__post_redirect_results'] = [
        $token => [
            'body' => $body,
            'expires' => time() + 300,
            'user_id' => $_SESSION['user_id'] ?? null,
            'role' => $_SESSION['role'] ?? null
        ]
    ];

    $parts = explode('?', $requestUri, 2);
    $query = $parts[1] ?? '';
    $query = preg_replace('/(?:^|&)__post_result=[^&]*/', '', $query);
    $query = trim($query, '&');
    $query .= ($query === '' ? '' : '&') . '__post_result=' . $token;

    ob_end_clean();
    header('Location: ' . $parts[0] . '?' . $query, true, 303);
}
