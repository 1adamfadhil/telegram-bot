$ErrorActionPreference = 'Stop'

$botDir = Join-Path $env:USERPROFILE 'telegram-bot'
$tokenPath = Join-Path $botDir 'telegram_token.dpapi'

if (-not (Test-Path -LiteralPath $botDir -PathType Container)) {
    throw "Folder bot tidak ditemukan: $botDir"
}

$secureToken = Read-Host 'Masukkan token bot baru (input tersembunyi)' -AsSecureString
if ($secureToken.Length -le 0) {
    throw 'Token tidak boleh kosong.'
}

# Tanpa parameter Key, Windows DPAPI melindungi nilai untuk akun Windows ini.
$protectedToken = ConvertFrom-SecureString -SecureString $secureToken
Set-Content -LiteralPath $tokenPath -Value $protectedToken -Encoding ASCII

Remove-Variable secureToken, protectedToken -ErrorAction SilentlyContinue
Write-Host 'Token tersimpan dalam file terenkripsi untuk akun Windows ini.'
Write-Host 'Jangan mengirim atau membagikan telegram_token.dpapi.'
