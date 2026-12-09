<?php
function getCompanyInfo($pdo) {
    $defaults = [
        'company_name' => 'Gods Firm Ltd',
        'logo' => 'logo.png',
        'slogan' => 'Dealer in Roofing Sheets, Accessories of all qualities and thickness and building materials',
        'contact_info' => '+237 674 290 419 / 652 462 625 / 673 689 292',
        'address' => 'Meta Quarters (behind crystal hotel)',
        'registration_name' => '',
        'registration_documents' => ''
    ];

    try {
        $stmt = $pdo->query("SELECT * FROM company_settings ORDER BY id DESC LIMIT 1");
        $company = $stmt->fetch() ?: [];
        if (strcasecmp(trim((string) ($company['company_name'] ?? '')), 'Desh Business') === 0) {
            $company['company_name'] = $defaults['company_name'];
        }
        foreach ($defaults as $key => $value) {
            if (!isset($company[$key]) || trim((string) $company[$key]) === '') {
                $company[$key] = $value;
            }
        }
        return $company;
    } catch (Exception $e) {
        return $defaults;
    }
}

function getCompanyLogoPath($company): string
{
    $logo = trim(str_replace('\\', '/', (string) ($company['logo'] ?? '')));
    $relativePath = ltrim($logo, '/');
    if ($relativePath !== '' && !preg_match('#(^|/)\.\.(/|$)#', $relativePath)) {
        $filePath = dirname(__DIR__) . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        if (is_file($filePath)) {
            return $relativePath;
        }
    }

    return 'logo.png';
}

function getCompanyLogoDataUri($company): string
{
    $logoPath = dirname(__DIR__) . DIRECTORY_SEPARATOR
        . str_replace('/', DIRECTORY_SEPARATOR, getCompanyLogoPath($company));
    if (!is_readable($logoPath)) {
        throw new RuntimeException('The company logo file is missing or unreadable.');
    }

    $logoData = file_get_contents($logoPath);
    if ($logoData === false) {
        throw new RuntimeException('The company logo file could not be read.');
    }

    $mimeType = function_exists('mime_content_type') ? mime_content_type($logoPath) : 'image/png';
    if (!is_string($mimeType) || strpos($mimeType, 'image/') !== 0) {
        $mimeType = 'image/png';
    }

    return 'data:' . $mimeType . ';base64,' . base64_encode($logoData);
}