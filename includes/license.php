<?php

const DESH_LICENSE_PRODUCT = 'desh_business';
const DESH_LICENSE_PUBLIC_KEY = <<<'PEM'
-----BEGIN PUBLIC KEY-----
MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAyorih9mbw7Rp7LPqrzKH
cB2yqPh58IZk7ZkSp9jfI/gND3hqOc1s+pag5JbjEbPDlSKTAwNI2lTCXspSd9Xd
Sc7AwGqUMDa0HnPK4k6fdZOWUGPuwer585RhLkRpT/G3MWBkx2+MN0ftD1nQuJJx
X+oV62w9myCtstGYYrzkFKF0toIHPfoZ+lHmPDgzwFq2HaihT5rZqce9Idz1OQ8F
eGXE3Kt00fGgkAe0IWqHxhueq3zv8SE2nzRAiXVKSppZ95h7YXlpKViZnEBpeWbS
1xAeBNDTHiZQcfVVrQ2fmTidI1pNikx+1EF9Yi2ZuVIf6VEPUVr1I3VOB+doCLkO
VQIDAQAB
-----END PUBLIC KEY-----
PEM;

function decodeLicensePart(string $part)
{
    $base64 = strtr($part, '-_', '+/');
    $base64 .= str_repeat('=', (4 - strlen($base64) % 4) % 4);

    return base64_decode($base64, true);
}

function getSoftwareLicensePublicKey(): string
{
    $publicKeyPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' .
        DIRECTORY_SEPARATOR . 'license_public.pem';
    if (is_file($publicKeyPath)) {
        $publicKey = file_get_contents($publicKeyPath);
        if ($publicKey === false) {
            throw new RuntimeException('The software activation public key could not be read.');
        }
        return $publicKey;
    }

    return DESH_LICENSE_PUBLIC_KEY;
}

function verifySoftwareActivationKey(string $key): array
{
    $parts = explode('.', trim($key));
    if (count($parts) !== 2) {
        return ['valid' => false, 'error' => 'The activation key format is invalid.'];
    }

    $payloadJson = decodeLicensePart($parts[0]);
    $signature = decodeLicensePart($parts[1]);
    if ($payloadJson === false || $signature === false) {
        return ['valid' => false, 'error' => 'The activation key encoding is invalid.'];
    }

    $publicKey = openssl_pkey_get_public(getSoftwareLicensePublicKey());
    if ($publicKey === false) {
        throw new RuntimeException('The software activation public key could not be loaded.');
    }

    $signatureStatus = openssl_verify($payloadJson, $signature, $publicKey, OPENSSL_ALGO_SHA256);
    if ($signatureStatus !== 1) {
        return ['valid' => false, 'error' => 'The activation key signature is invalid.'];
    }

    $payload = json_decode($payloadJson, true);
    if (!is_array($payload) || ($payload['product'] ?? '') !== DESH_LICENSE_PRODUCT) {
        return ['valid' => false, 'error' => 'This activation key is not for this software.'];
    }
    if (isset($payload['licensed_to']) && !is_string($payload['licensed_to'])) {
        return ['valid' => false, 'error' => 'The activation key licensee is invalid.'];
    }

    $expiryText = $payload['expires_at'] ?? '';
    $expiry = is_string($expiryText)
        ? DateTimeImmutable::createFromFormat('!Y-m-d', $expiryText)
        : false;
    $dateErrors = DateTimeImmutable::getLastErrors();
    if (!$expiry || ($dateErrors !== false && ($dateErrors['warning_count'] || $dateErrors['error_count'])) ||
        $expiry->format('Y-m-d') !== $expiryText) {
        return ['valid' => false, 'error' => 'The activation key has an invalid expiry date.'];
    }

    $issuedAt = $payload['issued_at'] ?? '';
    $issuedTimestamp = is_string($issuedAt) ? strtotime($issuedAt) : false;
    $issuedDate = $issuedTimestamp === false
        ? false
        : (new DateTimeImmutable('@' . $issuedTimestamp))
            ->setTimezone(new DateTimeZone(date_default_timezone_get()))
            ->setTime(0, 0);
    if ($issuedTimestamp === false || $issuedTimestamp > time() + 300 || $expiry < $issuedDate) {
        return ['valid' => false, 'error' => 'The activation key dates are invalid.'];
    }

    if ($expiry < new DateTimeImmutable('today')) {
        return ['valid' => false, 'error' => 'This activation key has already expired.'];
    }

    return ['valid' => true, 'payload' => $payload];
}

function ensureSoftwareLicenseStorage(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS software_license (
            id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
            activation_key TEXT NOT NULL,
            activated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8
    ");
}

function getSoftwareLicenseStatus(PDO $pdo): array
{
    $table = $pdo->query("SHOW TABLES LIKE 'software_license'")->fetchColumn();
    if (!$table) {
        return ['active' => false, 'expires_at' => null, 'licensed_to' => null];
    }

    $stmt = $pdo->query('SELECT activation_key FROM software_license WHERE id = 1');
    $key = $stmt->fetchColumn();
    if (!is_string($key) || $key === '') {
        return ['active' => false, 'expires_at' => null, 'licensed_to' => null];
    }

    $result = verifySoftwareActivationKey($key);
    if (!$result['valid']) {
        return ['active' => false, 'expires_at' => null, 'licensed_to' => null];
    }

    return [
        'active' => true,
        'expires_at' => $result['payload']['expires_at'],
        'licensed_to' => $result['payload']['licensed_to'] ?? ''
    ];
}

function requireActiveSoftwareLicense(PDO $pdo): void
{
    $scriptPath = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    if (preg_match('~/(?:admin/license|tools/issue_license)\.php$~', $scriptPath) ||
        getSoftwareLicenseStatus($pdo)['active']) {
        return;
    }

    $applicationBase = rtrim(str_replace('\\', '/', dirname(dirname($scriptPath))), '/');
    header('Location: ' . $applicationBase . '/admin/license.php');
    exit();
}
