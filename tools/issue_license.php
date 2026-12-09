<?php
$isCli = PHP_SAPI === 'cli';
if (!$isCli) {
    require_once __DIR__ . '/../includes/auth.php';
    requireLogin(false);
    if (!hasRole('admin')) {
        http_response_code(403);
        exit('Admin access required.');
    }

    if (!isset($_SESSION['license_issue_csrf_token'])) {
        $_SESSION['license_issue_csrf_token'] = bin2hex(random_bytes(32));
    }
}

function fail(string $message): void
{
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $message . PHP_EOL);
        exit(1);
    }

    throw new RuntimeException($message);
}

function encodeLicensePart(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function writeNewFile(string $path, string $contents): bool
{
    $handle = @fopen($path, 'x');
    if ($handle === false) {
        return false;
    }

    $written = fwrite($handle, $contents);
    $flushed = fflush($handle);
    fclose($handle);

    if ($written !== strlen($contents) || !$flushed) {
        @unlink($path);
        return false;
    }

    return true;
}

function getDefaultPrivateKeyPath(): string
{
    $appData = getenv('APPDATA');
    if (is_string($appData) && $appData !== '') {
        return rtrim($appData, '\\/') . DIRECTORY_SEPARATOR .
            'DeshBusiness' . DIRECTORY_SEPARATOR . 'license-private.pem';
    }

    $home = getenv('HOME');
    if (is_string($home) && $home !== '') {
        return rtrim($home, '\\/') . DIRECTORY_SEPARATOR .
            '.config' . DIRECTORY_SEPARATOR . 'desh-business' . DIRECTORY_SEPARATOR . 'license-private.pem';
    }

    fail('Set DESH_LICENSE_PRIVATE_KEY or configure APPDATA/HOME for private key storage.');
}

function loadOrCreateSigningKey(string $privateKeyPath, string $publicKeyPath)
{
    $publicKeyFileExists = is_file($publicKeyPath);
    if (!is_file($privateKeyPath)) {
        if ($publicKeyFileExists) {
            fail('The public activation key exists but its private signing key is missing. Restore the private key backup; generating a new key would invalidate existing activations.');
        }

        $directory = dirname($privateKeyPath);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            fail('Could not create the private key directory: ' . $directory);
        }

        $keyOptions = [
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048
        ];
        $opensslConfigPath = getenv('OPENSSL_CONF');
        if (!$opensslConfigPath) {
            $defaultConfigPath = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR .
                'extras' . DIRECTORY_SEPARATOR . 'ssl' . DIRECTORY_SEPARATOR . 'openssl.cnf';
            if (is_file($defaultConfigPath)) {
                $opensslConfigPath = $defaultConfigPath;
            }
        }
        if ($opensslConfigPath) {
            $keyOptions['config'] = $opensslConfigPath;
        }
        $key = openssl_pkey_new($keyOptions);
        if ($key === false || !openssl_pkey_export($key, $privatePem, null, $keyOptions)) {
            $opensslError = openssl_error_string();
            fail('Could not generate the activation signing keypair.' .
                ($opensslError ? ' OpenSSL: ' . $opensslError : ''));
        }
        $details = openssl_pkey_get_details($key);
        if (!is_array($details) || empty($details['key'])) {
            fail('Could not export the activation verification key.');
        }

        if (!writeNewFile($privateKeyPath, $privatePem)) {
            fail('Could not save the private signing key. Check its directory permissions.');
        }
        @chmod($privateKeyPath, 0600);

        if (!writeNewFile($publicKeyPath, $details['key'])) {
            fail('Could not save the public verification key. Keep the private key safe and check the project config directory permissions.');
        }

        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, 'Created a new signing keypair. Keep the private key backed up; losing it prevents future key issuance.' . PHP_EOL);
        }
        return $key;
    }

    if (!is_readable($privateKeyPath)) {
        fail('The private signing key is not readable: ' . $privateKeyPath);
    }

    $privateKey = openssl_pkey_get_private(file_get_contents($privateKeyPath));
    if ($privateKey === false) {
        fail('The configured signing key could not be loaded.');
    }

    $details = openssl_pkey_get_details($privateKey);
    if (!is_array($details) || empty($details['key'])) {
        fail('Could not export the activation verification key.');
    }

    if (!$publicKeyFileExists) {
        if (!writeNewFile($publicKeyPath, $details['key'])) {
            fail('Could not save the public verification key. Check the project config directory permissions.');
        }
    } else {
        $configuredPublicKey = openssl_pkey_get_public(file_get_contents($publicKeyPath));
        $configuredDetails = $configuredPublicKey === false
            ? false
            : openssl_pkey_get_details($configuredPublicKey);
        if (!is_array($configuredDetails) || $configuredDetails['key'] !== $details['key']) {
            fail('The private signing key does not match config/license_public.pem.');
        }
    }

    return $privateKey;
}

function issueActivationKey(string $expiryText, string $licensedTo): string
{
    $privateKeyPath = getenv('DESH_LICENSE_PRIVATE_KEY');
    if (!$privateKeyPath) {
        $privateKeyPath = getDefaultPrivateKeyPath();
    }
    $publicKeyPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' .
        DIRECTORY_SEPARATOR . 'license_public.pem';
    $projectRoot = realpath(dirname(__DIR__));
    $resolvedPrivatePath = realpath(dirname($privateKeyPath));
    if ($projectRoot !== false && $resolvedPrivatePath !== false &&
        strncmp(
            strtolower($resolvedPrivatePath . DIRECTORY_SEPARATOR),
            strtolower($projectRoot . DIRECTORY_SEPARATOR),
            strlen($projectRoot . DIRECTORY_SEPARATOR)
        ) === 0) {
        fail('Store the private signing key outside the web project directory.');
    }
    $privateKey = loadOrCreateSigningKey($privateKeyPath, $publicKeyPath);

    $payload = json_encode([
        'product' => 'desh_business',
        'licensed_to' => $licensedTo,
        'issued_at' => gmdate('c'),
        'expires_at' => $expiryText
    ], JSON_UNESCAPED_SLASHES);
    if ($payload === false || !openssl_sign($payload, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
        fail('Unable to sign the activation key.');
    }

    return encodeLicensePart($payload) . '.' . encodeLicensePart($signature);
}

$expiryText = $isCli
    ? ($argv[1] ?? '')
    : (new DateTimeImmutable('+30 days'))->format('Y-m-d');
$licensedTo = $isCli ? ($argv[2] ?? '') : 'Gods Firm Ltd';
$key = '';
$error = '';

if (!$isCli && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['csrf_token'] ?? '';
    $expiryText = isset($_POST['expires_at']) && is_string($_POST['expires_at'])
        ? trim($_POST['expires_at'])
        : '';
    $licensedTo = isset($_POST['licensed_to']) && is_string($_POST['licensed_to'])
        ? trim($_POST['licensed_to'])
        : '';

    if (!is_string($postedToken) ||
        !hash_equals($_SESSION['license_issue_csrf_token'], $postedToken)) {
        $error = 'The form expired. Reload the page and try again.';
    } elseif (strlen($licensedTo) > 100) {
        $error = 'The licensee name must be 100 characters or fewer.';
    } else {
        $expiry = DateTimeImmutable::createFromFormat('!Y-m-d', $expiryText);
        $dateErrors = DateTimeImmutable::getLastErrors();
        if (!$expiry || ($dateErrors !== false &&
            ($dateErrors['warning_count'] || $dateErrors['error_count'])) ||
            $expiry->format('Y-m-d') !== $expiryText ||
            $expiry < new DateTimeImmutable('today')) {
            $error = 'Choose a valid expiry date that is today or later.';
        } else {
            try {
                $key = issueActivationKey($expiryText, $licensedTo);
            } catch (RuntimeException $exception) {
                $error = $exception->getMessage();
            }
        }
    }
} elseif ($isCli) {
    $expiry = DateTimeImmutable::createFromFormat('!Y-m-d', $expiryText);
    $dateErrors = DateTimeImmutable::getLastErrors();
    if (!$expiry || ($dateErrors !== false &&
        ($dateErrors['warning_count'] || $dateErrors['error_count'])) ||
        $expiry->format('Y-m-d') !== $expiryText ||
        $expiry < new DateTimeImmutable('today')) {
        fail('Usage: php tools/issue_license.php YYYY-MM-DD [licensed-to]');
    }
    $key = issueActivationKey($expiryText, $licensedTo);
    echo $key . PHP_EOL;
    exit;
}

function escapeIssuerValue(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Generate Activation Key</title>
    <link rel="stylesheet" href="../css/style.css">
</head>
<body>
    <div class="container">
        <div class="login-form" style="max-width: 720px;">
            <h1>Generate Activation Key</h1>
            <p>Choose when this license expires, then generate a signed key. The key can be entered on the <a href="../admin/license.php">Software Activation</a> page.</p>
            <?php if ($error !== ''): ?>
                <div class="error-message"><?php echo escapeIssuerValue($error); ?></div>
            <?php endif; ?>
            <?php if ($key !== ''): ?>
                <div class="success-message">Activation key generated. Keep a secure backup of the private signing key.</div>
                <div class="form-group">
                    <label for="activation_key">Activation key</label>
                    <textarea id="activation_key" rows="7" readonly onclick="this.select()"><?php echo escapeIssuerValue($key); ?></textarea>
                </div>
            <?php endif; ?>
            <form method="post">
                <div class="form-group">
                    <label for="expires_at">Expiry date</label>
                    <input type="date" id="expires_at" name="expires_at" required min="<?php echo date('Y-m-d'); ?>" value="<?php echo escapeIssuerValue($expiryText); ?>">
                </div>
                <div class="form-group">
                    <label for="licensed_to">Licensed to</label>
                    <input type="text" id="licensed_to" name="licensed_to" maxlength="100" value="<?php echo escapeIssuerValue($licensedTo); ?>">
                </div>
                <input type="hidden" name="csrf_token" value="<?php echo escapeIssuerValue($_SESSION['license_issue_csrf_token']); ?>">
                <button type="submit" class="btn btn-primary">Generate Activation Key</button>
            </form>
            <p><a href="../index.php">Back to home</a></p>
        </div>
    </div>
</body>
</html>
