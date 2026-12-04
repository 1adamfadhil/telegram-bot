$ErrorActionPreference = 'Continue'

$botDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$tokenPath = Join-Path $botDir 'telegram_token.dpapi'
$botFile = Join-Path $botDir 'bot_listener.php'
$verificationUrlFile = Join-Path $botDir 'verification_base_url.txt'
$logDir = Join-Path $botDir 'logs'
$logFile = Join-Path $logDir 'bot_listener.log'

New-Item -ItemType Directory -Path $logDir -Force | Out-Null

function Write-BotLog([string]$Message) {
    $line = '[{0}] {1}' -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), $Message
    Add-Content -LiteralPath $logFile -Value $line -Encoding UTF8
}

if (-not (Test-Path -LiteralPath $tokenPath -PathType Leaf)) {
    Write-BotLog 'ERROR: Token terenkripsi tidak ditemukan. Jalankan simpan_token_bot.ps1 terlebih dahulu.'
    exit 1
}

if (-not (Test-Path -LiteralPath $botFile -PathType Leaf)) {
    Write-BotLog "ERROR: File bot tidak ditemukan: $botFile"
    exit 1
}

try {
    $protectedToken = (Get-Content -LiteralPath $tokenPath -Raw).Trim()
    $secureToken = ConvertTo-SecureString -String $protectedToken
    $token = (New-Object System.Net.NetworkCredential('', $secureToken)).Password
    if ([string]::IsNullOrWhiteSpace($token)) {
        throw 'Token kosong.'
    }
    $env:TELEGRAM_BOT_TOKEN = $token
    Remove-Variable protectedToken, secureToken, token -ErrorAction SilentlyContinue
}
catch {
    Write-BotLog 'ERROR: Token tidak dapat dibaca oleh akun Windows ini. Jalankan ulang simpan_token_bot.ps1 dengan akun Windows yang sama.'
    exit 1
}

$phpCommand = Get-Command php.exe -ErrorAction SilentlyContinue
if (-not $phpCommand) {
    $phpCommand = Get-Command php -ErrorAction SilentlyContinue
}
if (-not $phpCommand -or [string]::IsNullOrWhiteSpace($phpCommand.Source)) {
    Write-BotLog 'ERROR: php.exe tidak ditemukan melalui PATH. Pastikan PHP Laragon tersedia di PATH Windows.'
    exit 1
}
$phpPath = $phpCommand.Source
$verificationBaseUrl = 'http://127.0.0.1/telegram-verifikasi/verifikasi_login.php'
if (Test-Path -LiteralPath $verificationUrlFile -PathType Leaf) {
    $configuredUrl = (Get-Content -LiteralPath $verificationUrlFile -Raw).Trim()
    if (-not [string]::IsNullOrWhiteSpace($configuredUrl)) {
        if ($configuredUrl -match '^https?://') {
            $verificationBaseUrl = $configuredUrl
        }
        else {
            Write-BotLog 'ERROR: verification_base_url.txt harus berisi URL yang diawali http:// atau https://.'
            exit 1
        }
    }
}
$env:BOT_VERIFICATION_BASE_URL = $verificationBaseUrl
Write-BotLog "Launcher aktif. PHP: $phpPath"
Write-BotLog "URL verifikasi: $verificationBaseUrl"

function Test-MySqlPort {
    $client = New-Object System.Net.Sockets.TcpClient
    try {
        $asyncResult = $client.BeginConnect('127.0.0.1', 3306, $null, $null)
        $connected = $asyncResult.AsyncWaitHandle.WaitOne(2500, $false)
        if (-not $connected) { return $false }
        $client.EndConnect($asyncResult)
        return $true
    }
    catch {
        return $false
    }
    finally {
        $client.Close()
    }
}

$lastWaitLog = Get-Date
while (-not (Test-MySqlPort)) {
    if (((Get-Date) - $lastWaitLog).TotalSeconds -ge 60) {
        Write-BotLog 'MySQL lokal belum tersedia di 127.0.0.1:3306; menunggu MySQL Laragon aktif.'
        $lastWaitLog = Get-Date
    }
    Start-Sleep -Seconds 10
}

Write-BotLog 'MySQL lokal tersedia. Memulai listener Telegram.'
while ($true) {
    Write-BotLog 'Menjalankan bot_listener.php.'

    & $phpPath $botFile 2>&1 | ForEach-Object {
        $text = $_.ToString()
        $line = '[{0}] {1}' -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), $text
        Add-Content -LiteralPath $logFile -Value $line -Encoding UTF8
    }

    $exitCode = $LASTEXITCODE
    Write-BotLog "bot_listener.php berhenti dengan exit code $exitCode."

    if ($exitCode -eq 20) {
        Write-BotLog 'Listener dihentikan karena Telegram melaporkan Conflict. Pastikan hanya satu listener menggunakan getUpdates.'
        exit 20
    }

    Write-BotLog 'Mencoba menjalankan ulang listener dalam 5 detik.'
    Start-Sleep -Seconds 5
}
