param([switch] $ValidateOnly)

$ErrorActionPreference = 'Stop'
$hostName = 'localhost'
$source = [IO.Path]::GetFullPath($PSScriptRoot).TrimEnd('\')

function Test-Administrator {
    $identity = [Security.Principal.WindowsIdentity]::GetCurrent()
    $principal = New-Object Security.Principal.WindowsPrincipal($identity)
    return $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
}

function Get-LaragonRoot {
    $candidates = New-Object 'System.Collections.Generic.List[string]'
    if ($env:LARAGON_ROOT) { $candidates.Add($env:LARAGON_ROOT) }
    $directory = Get-Item -LiteralPath $source
    while ($directory) {
        if ($directory.Name -ieq 'laragon') { $candidates.Add($directory.FullName) }
        $directory = $directory.Parent
    }
    $candidates.Add('C:\laragon')
    $candidates.Add('D:\laragon')
    $candidates.Add((Join-Path $env:ProgramFiles 'Laragon'))
    foreach ($candidate in ($candidates | Select-Object -Unique)) {
        if ((Test-Path (Join-Path $candidate 'laragon.exe')) -and
            (Test-Path (Join-Path $candidate 'www'))) {
            return [IO.Path]::GetFullPath($candidate)
        }
    }
    while ($true) {
        $candidate = Read-Host 'Enter the Laragon folder (for example C:\laragon)'
        if ((Test-Path (Join-Path $candidate 'laragon.exe')) -and
            (Test-Path (Join-Path $candidate 'www'))) {
            return [IO.Path]::GetFullPath($candidate)
        }
        Write-Host 'The folder must contain laragon.exe and www.' -ForegroundColor Yellow
    }
}

function Write-AtomicText {
    param([string] $Path, [string] $Text)
    $temporary = Join-Path (Split-Path -Parent $Path) ('.setup-' + [guid]::NewGuid().ToString('N') + '.tmp')
    try {
        [IO.File]::WriteAllText($temporary, $Text, (New-Object Text.UTF8Encoding($false)))
        if (Test-Path $Path) {
            $backup = "$Path.replace-backup-$([guid]::NewGuid().ToString('N'))"
            [IO.File]::Replace($temporary, $Path, $backup)
            Remove-Item -LiteralPath $backup -Force
        } else {
            [IO.File]::Move($temporary, $Path)
        }
    } finally {
        if (Test-Path $temporary) { Remove-Item -LiteralPath $temporary -Force }
    }
}

function Get-DerLength {
    param([int] $Length)
    if ($Length -lt 128) { return ,([byte[]] @([byte] $Length)) }
    $bytes = New-Object 'System.Collections.Generic.List[byte]'
    while ($Length -gt 0) {
        $bytes.Insert(0, [byte] ($Length -band 0xff))
        $Length = $Length -shr 8
    }
    $result = New-Object 'System.Collections.Generic.List[byte]'
    $result.Add([byte] (0x80 -bor $bytes.Count))
    $result.AddRange($bytes)
    return ,($result.ToArray())
}

function ConvertTo-DerInteger {
    param([byte[]] $Value)
    $first = 0
    while ($first -lt ($Value.Length - 1) -and $Value[$first] -eq 0) { $first++ }
    $integer = [byte[]] $Value[$first..($Value.Length - 1)]
    $result = New-Object 'System.Collections.Generic.List[byte]'
    $result.Add([byte] 2)
    if (($integer[0] -band 0x80) -ne 0) {
        $result.AddRange((Get-DerLength ($integer.Length + 1)))
        $result.Add([byte] 0)
    } else {
        $result.AddRange((Get-DerLength $integer.Length))
    }
    $result.AddRange($integer)
    return ,($result.ToArray())
}

function Export-RsaPrivateKeyPem {
    param([Security.Cryptography.RSA] $Rsa)
    $p = $Rsa.ExportParameters($true)
    $components = @([byte[]] @(0), $p.Modulus, $p.Exponent, $p.D, $p.P, $p.Q, $p.DP, $p.DQ, $p.InverseQ)
    $integers = New-Object 'System.Collections.Generic.List[byte]'
    foreach ($component in $components) {
        $integers.AddRange((ConvertTo-DerInteger ([byte[]] $component)))
    }
    $content = $integers.ToArray()
    $sequence = New-Object 'System.Collections.Generic.List[byte]'
    $sequence.Add([byte] 0x30)
    $sequence.AddRange((Get-DerLength $content.Length))
    $sequence.AddRange($content)
    $base64 = [Convert]::ToBase64String($sequence.ToArray())
    $lines = for ($offset = 0; $offset -lt $base64.Length; $offset += 64) {
        $base64.Substring($offset, [Math]::Min(64, $base64.Length - $offset))
    }
    return "-----BEGIN RSA PRIVATE KEY-----`r`n$($lines -join "`r`n")`r`n-----END RSA PRIVATE KEY-----`r`n"
}

function Ensure-SiteCertificate {
    param([string] $LaragonRoot)
    $sslDirectory = Join-Path $LaragonRoot 'etc\ssl'
    if (-not (Test-Path $sslDirectory)) { throw "Laragon SSL folder not found: $sslDirectory" }
    $certPath = Join-Path $sslDirectory "$hostName.crt"
    $keyPath = Join-Path $sslDirectory "$hostName.key"
    $markerPath = "$certPath.setup-thumbprint"
    $cert = $null
    $validManagedCert = $false

    if ((Test-Path $certPath) -and (Test-Path $keyPath) -and (Test-Path $markerPath)) {
        $cert = [Security.Cryptography.X509Certificates.X509Certificate2]::new($certPath)
        $san = ($cert.Extensions | Where-Object { $_.Oid.Value -eq '2.5.29.17' } |
            ForEach-Object { $_.Format($false) }) -join ';'
        $validManagedCert = $cert.Subject -eq $cert.Issuer -and
            $cert.NotAfter -gt (Get-Date) -and
            $san -match [regex]::Escape("DNS Name=$hostName") -and
            (Get-Content -LiteralPath $markerPath -Raw).Trim() -eq $cert.Thumbprint
    }

    if (-not $validManagedCert) {
        if ($cert) { $cert.Dispose(); $cert = $null }
        foreach ($file in @($certPath, $keyPath, $markerPath)) {
            if (Test-Path $file) {
                $backup = "$file.setup-backup-$(Get-Date -Format 'yyyyMMdd-HHmmss')"
                Copy-Item -LiteralPath $file -Destination $backup
            }
        }

        $rsa = [Security.Cryptography.RSA]::Create(2048)
        try {
            $request = [Security.Cryptography.X509Certificates.CertificateRequest]::new(
                "CN=$hostName", $rsa, [Security.Cryptography.HashAlgorithmName]::SHA256,
                [Security.Cryptography.RSASignaturePadding]::Pkcs1
            )
            $sanBuilder = [Security.Cryptography.X509Certificates.SubjectAlternativeNameBuilder]::new()
            $sanBuilder.AddDnsName($hostName)
            $request.CertificateExtensions.Add($sanBuilder.Build())
            $request.CertificateExtensions.Add(
                [Security.Cryptography.X509Certificates.X509BasicConstraintsExtension]::new($false, $false, 0, $true)
            )
            $request.CertificateExtensions.Add(
                [Security.Cryptography.X509Certificates.X509KeyUsageExtension]::new(
                    [Security.Cryptography.X509Certificates.X509KeyUsageFlags]::DigitalSignature -bor
                        [Security.Cryptography.X509Certificates.X509KeyUsageFlags]::KeyEncipherment, $true
                )
            )
            $oids = [Security.Cryptography.OidCollection]::new()
            [void] $oids.Add([Security.Cryptography.Oid]::new('1.3.6.1.5.5.7.3.1'))
            $request.CertificateExtensions.Add(
                [Security.Cryptography.X509Certificates.X509EnhancedKeyUsageExtension]::new($oids, $true)
            )
            $now = [DateTimeOffset]::UtcNow
            $cert = $request.CreateSelfSigned($now.AddMinutes(-5), $now.AddYears(2))
            $certBase64 = [Convert]::ToBase64String($cert.RawData)
            $certLines = for ($offset = 0; $offset -lt $certBase64.Length; $offset += 64) {
                $certBase64.Substring($offset, [Math]::Min(64, $certBase64.Length - $offset))
            }
            $certPem = "-----BEGIN CERTIFICATE-----`r`n$($certLines -join "`r`n")`r`n-----END CERTIFICATE-----`r`n"
            Write-AtomicText -Path $certPath -Text $certPem
            Write-AtomicText -Path $keyPath -Text (Export-RsaPrivateKeyPem $rsa)
            Write-AtomicText -Path $markerPath -Text ($cert.Thumbprint + "`r`n")
        } finally {
            $rsa.Dispose()
        }
    } elseif ($cert) {
        $cert.Dispose()
        $cert = $null
    }

    $cert = [Security.Cryptography.X509Certificates.X509Certificate2]::new($certPath)
    try {
        $store = [Security.Cryptography.X509Certificates.X509Store]::new(
            [Security.Cryptography.X509Certificates.StoreName]::Root,
            [Security.Cryptography.X509Certificates.StoreLocation]::CurrentUser
        )
        try {
            $store.Open([Security.Cryptography.X509Certificates.OpenFlags]::ReadWrite)
            if (-not ($store.Certificates | Where-Object Thumbprint -eq $cert.Thumbprint | Select-Object -First 1)) {
                $store.Add($cert)
            }
        } finally {
            $store.Close()
        }
        $chain = [Security.Cryptography.X509Certificates.X509Chain]::new()
        try {
            $chain.ChainPolicy.RevocationMode = [Security.Cryptography.X509Certificates.X509RevocationMode]::NoCheck
            if (-not $chain.Build($cert)) { throw "Windows could not trust the certificate for $hostName." }
        } finally {
            $chain.Dispose()
        }
    } finally {
        $cert.Dispose()
    }
    return @{ Certificate = $certPath; PrivateKey = $keyPath }
}

function Ensure-ApacheSsl {
    param([string] $ApacheRoot, [string] $LaragonRoot)
    $config = Join-Path $ApacheRoot 'conf\httpd.conf'
    $text = [IO.File]::ReadAllText($config)
    $original = $text
    foreach ($module in @(
        @{ Name = 'ssl_module'; File = 'mod_ssl.so' },
        @{ Name = 'socache_shmcb_module'; File = 'mod_socache_shmcb.so' }
    )) {
        if ($text -match "(?im)^\s*LoadModule\s+$($module.Name)\s+") { continue }
        if ($text -match "(?im)^\s*#\s*LoadModule\s+$($module.Name)\s+") {
            $text = [regex]::Replace($text, "(?im)^(\s*)#\s*(LoadModule\s+$($module.Name)\s+[^\r\n]+)", '$1$2', 1)
        } else {
            $modulePath = Join-Path (Join-Path $ApacheRoot 'modules') $module.File
            if (-not (Test-Path $modulePath)) { throw "Apache SSL module is missing: $modulePath" }
            $text = "LoadModule $($module.Name) modules/$($module.File)`r`n" + $text
        }
    }

    $hasListen = $text -match '(?im)^\s*Listen\s+(?:\*:)?443(?:\s|$)'
    if (-not $hasListen) {
        $includes = [regex]::Matches($text, '(?im)^\s*Include(?:Optional)?\s+"?([^"\r\n]*httpd-ssl\.conf)"?')
        foreach ($include in $includes) {
            $path = $include.Groups[1].Value.Replace('/', '\')
            if (-not [IO.Path]::IsPathRooted($path)) { $path = Join-Path $ApacheRoot $path }
            if ((Test-Path $path) -and
                [IO.File]::ReadAllText($path) -match '(?im)^\s*Listen\s+(?:\*:)?443(?:\s|$)') {
                $hasListen = $true
                break
            }
        }
    }
    if (-not $hasListen) { $text += "`r`nListen 443`r`n" }

    if ($text -ne $original) {
        if ($ValidateOnly) {
            Write-Host 'Apache SSL modules or port 443 require configuration.'
        } else {
            $backup = "$config.setup-backup-$(Get-Date -Format 'yyyyMMdd-HHmmss')"
            Copy-Item -LiteralPath $config -Destination $backup
            [IO.File]::WriteAllText($config, $text, (New-Object Text.UTF8Encoding($false)))
            Write-Host "Enabled Apache SSL (backup: $backup)."
        }
    }
}

function Set-LocalHostName {
    $hostsPath = Join-Path $env:SystemRoot 'System32\drivers\etc\hosts'
    $lines = [IO.File]::ReadAllLines($hostsPath)
    $existing = @($lines | Where-Object {
        $tokens = (($_ -split '#', 2)[0] -split '\s+' | Where-Object { $_ })
        $tokens.Count -gt 1 -and $tokens[0] -eq '127.0.0.1' -and
            ($tokens | Where-Object { $_ -ieq $hostName })
    })
    if ($existing.Count) { return }
    $backup = "$hostsPath.setup-backup-$(Get-Date -Format 'yyyyMMdd-HHmmss')"
    Copy-Item -LiteralPath $hostsPath -Destination $backup
    [IO.File]::WriteAllLines(
        $hostsPath,
        @($lines) + "127.0.0.1`t$hostName",
        (New-Object Text.UTF8Encoding($false))
    )
}

if (-not (Test-Path (Join-Path $source 'index.php')) -or
    -not (Test-Path (Join-Path $source 'install.php')) -or
    -not (Test-Path (Join-Path $source 'includes\db_connect.php'))) {
    throw 'Run this setup from the Desh Business project folder.'
}

if (-not $ValidateOnly -and -not (Test-Administrator)) {
    $arguments = '-NoProfile -ExecutionPolicy Bypass -NoExit -File "' + $PSCommandPath + '"'
    Start-Process powershell.exe -Verb RunAs -ArgumentList $arguments | Out-Null
    Write-Host 'Approve the Windows administrator prompt to configure Laragon.'
    return
}

$laragon = Get-LaragonRoot
$project = Join-Path $laragon 'www\desh_business'
if ($source -ine [IO.Path]::GetFullPath($project).TrimEnd('\')) {
    if (Test-Path $project) {
        if (-not (Test-Path (Join-Path $project 'install.php'))) {
            throw "The project destination already exists: $project"
        }
        $answer = Read-Host "$project already exists. Use it without overwriting? (Y/N)"
        if ($answer -notmatch '^(y|yes)$') { throw 'Setup stopped without replacing the existing project.' }
    } elseif (-not $ValidateOnly) {
        $robocopy = Join-Path $env:SystemRoot 'System32\robocopy.exe'
        & $robocopy $source $project /E /COPY:DAT /DCOPY:DAT /R:2 /W:2 /XD '.git' '.qodo' /XF (Join-Path $source 'config\database.php') | Out-Host
        if ($LASTEXITCODE -ge 8) { throw "Project copy failed (Robocopy $LASTEXITCODE)." }
    }
}

$apacheDirectories = @(Get-ChildItem (Join-Path $laragon 'bin\apache') -Directory -ErrorAction SilentlyContinue)
$activeProcess = Get-CimInstance Win32_Process -Filter "Name='httpd.exe'" -ErrorAction SilentlyContinue |
    Where-Object { $_.ExecutablePath -and $_.ExecutablePath.StartsWith((Join-Path $laragon 'bin\apache') + '\', [StringComparison]::OrdinalIgnoreCase) } |
    Select-Object -First 1
if ($activeProcess) {
    $apacheRoot = Split-Path (Split-Path $activeProcess.ExecutablePath -Parent) -Parent
} else {
    $apacheRoot = ($apacheDirectories | Where-Object {
        Test-Path (Join-Path $_.FullName 'conf\httpd.conf')
    } | Sort-Object Name -Descending | Select-Object -First 1).FullName
}
if (-not $apacheRoot) { throw 'Laragon Apache was not found.' }
$httpd = Join-Path $apacheRoot 'bin\httpd.exe'
$httpdConfig = Join-Path $apacheRoot 'conf\httpd.conf'
$apacheText = [IO.File]::ReadAllText($httpdConfig)
$include = [regex]::Match($apacheText, '(?im)^\s*IncludeOptional\s+"?([^"\r\n]*sites-enabled[\\/]\*\.conf)"?')
if (-not $include.Success) { throw 'Apache does not include Laragon sites-enabled virtual hosts.' }
$sitesDirectory = Split-Path -Parent ($include.Groups[1].Value.Replace('/', '\'))
if (-not (Test-Path $sitesDirectory)) { throw "Apache virtual-host folder not found: $sitesDirectory" }

if ($ValidateOnly) {
    & $httpd -d $apacheRoot -f conf/httpd.conf -t
    if ($LASTEXITCODE -ne 0) { throw 'Apache configuration validation failed.' }
    Write-Host 'Validation complete; no files or services were changed.'
    return
}

Set-LocalHostName

$httpVhost = @"
# Managed by Desh Business Laragon Setup.
<VirtualHost *:80>
    ServerName $hostName
    DocumentRoot "$($project.Replace('\', '/'))"
    <Directory "$($project.Replace('\', '/'))">
        Options FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
"@

$httpConfigPath = Join-Path $sitesDirectory "auto.$hostName.conf"
if (-not (Test-Path $httpConfigPath)) { $httpConfigPath = Join-Path $sitesDirectory "$hostName.setup-http.conf" }
Write-AtomicText -Path $httpConfigPath -Text $httpVhost

& ipconfig.exe /flushdns | Out-Null
$checkOutput = & $httpd -d $apacheRoot -f conf/httpd.conf -t 2>&1
$checkCode = $LASTEXITCODE
$checkOutput | ForEach-Object { Write-Host $_ }
if ($checkCode -ne 0) { throw 'Apache configuration validation failed; Apache was not restarted.' }
& $httpd -d $apacheRoot -f conf/httpd.conf -S 2>&1 | ForEach-Object { Write-Host $_ }
if ($LASTEXITCODE -ne 0) { throw 'Apache virtual-host validation failed; Apache was not restarted.' }

$service = Get-CimInstance Win32_Service -ErrorAction SilentlyContinue |
    Where-Object { $_.PathName -and $_.PathName.IndexOf($httpd, [StringComparison]::OrdinalIgnoreCase) -ge 0 } |
    Select-Object -First 1
if ($service) {
    if ($service.State -eq 'Running') { Restart-Service -Name $service.Name -Force }
    else { Start-Service -Name $service.Name }
} else {
    $processes = @(Get-CimInstance Win32_Process -Filter "Name='httpd.exe'" -ErrorAction SilentlyContinue |
        Where-Object { $_.ExecutablePath -and $_.ExecutablePath -ieq $httpd })
    $ids = @($processes | ForEach-Object { [int] $_.ProcessId })
    foreach ($process in @(
        $processes | Where-Object { $ids -contains [int] $_.ParentProcessId }
        $processes | Where-Object { $ids -notcontains [int] $_.ParentProcessId }
    )) {
        Stop-Process -Id ([int] $process.ProcessId) -Force -ErrorAction SilentlyContinue
    }
    Start-Sleep -Seconds 2
    Start-Process -FilePath $httpd -ArgumentList "-d `"$apacheRoot`" -f `"conf/httpd.conf`"" `
        -WorkingDirectory $apacheRoot -WindowStyle Hidden | Out-Null
}

$deadline = (Get-Date).AddSeconds(30)
do {
    Start-Sleep -Seconds 1
    $port80 = (New-Object Net.Sockets.TcpClient)
    try {
        $port80.Connect('127.0.0.1', 80)
        $ready = $true
    } catch { $ready = $false }
    finally { $port80.Dispose() }
} while (-not $ready -and (Get-Date) -lt $deadline)
if (-not $ready) { throw 'Apache did not start on port 80; check Laragon and its Apache logs.' }

$installerUrl = "http://$hostName/install.php"
$response = Invoke-WebRequest -Uri $installerUrl -UseBasicParsing -TimeoutSec 20
if ($response.StatusCode -ne 200 -or
    $response.Content -notmatch '<h1>Install Gods Firm Ltd</h1>' -or
    $response.Content -match '<\?php') {
    throw 'The HTTP installer did not return the expected page.'
}

Write-Host ''
Write-Host 'HTTP is configured.' -ForegroundColor Green
Write-Host "Project: http://$hostName/"
Write-Host "Database installer: $installerUrl"
Start-Process $installerUrl
