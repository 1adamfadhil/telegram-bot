<?php
// Jalankan dari CLI saja: php setup_verifikasi_dummy.php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Skrip setup hanya boleh dijalankan melalui CLI.\n");
}

date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$conn = new mysqli('127.0.0.1', 'root', '', 'telegram_bot');
$conn->set_charset('utf8mb4');

$conn->query("CREATE TABLE IF NOT EXISTS dummy_login_accounts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(100) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    nik_pegawai VARCHAR(100) NOT NULL UNIQUE,
    display_name VARCHAR(150) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$conn->query("CREATE TABLE IF NOT EXISTS telegram_verification_requests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    token_hash CHAR(64) NOT NULL UNIQUE,
    telegram_user_id VARCHAR(32) NOT NULL,
    chat_id VARCHAR(32) NOT NULL,
    username VARCHAR(255) NULL,
    first_name VARCHAR(255) NULL,
    nik_pegawai VARCHAR(100) NOT NULL,
    reply_to_message_id BIGINT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    notification_code VARCHAR(50) NULL,
    notification_sent_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME NOT NULL,
    verified_at DATETIME NULL,
    login_username VARCHAR(100) NULL,
    INDEX idx_verify_status_expiry (status, expires_at),
    INDEX idx_verify_notification (notification_sent_at, notification_code),
    INDEX idx_verify_telegram (telegram_user_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$accounts = [
    ['demo001', 'DemoLogin123!', 'NIK-DUMMY-001', 'Akun Demo Satu'],
    ['demo002', 'DemoLogin123!', 'NIK-DUMMY-002', 'Akun Demo Dua'],
    ['demo003', 'DemoLogin123!', 'NIK-DUMMY-003', 'Akun Demo Tiga']
];

$stmt = $conn->prepare("INSERT INTO dummy_login_accounts
    (username, password_hash, nik_pegawai, display_name, is_active)
    VALUES (?, ?, ?, ?, 1)");

foreach ($accounts as [$username, $password, $nik, $displayName]) {
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $stmt->bind_param('ssss', $username, $hash, $nik, $displayName);
    try {
        $stmt->execute();
    } catch (mysqli_sql_exception $e) {
        if ((int)$e->getCode() === 1062) {
            fwrite(STDERR, "Akun demo $username dilewati karena username/NIK sudah ada. Data yang ada dipertahankan.\n");
        } else {
            throw $e;
        }
    }
}
$stmt->close();
$conn->close();

echo "Tabel dummy_login_accounts dan telegram_verification_requests siap.\n";
echo "Akun dummy (semua password: DemoLogin123!):\n";
echo "  demo001 -> NIK-DUMMY-001\n";
echo "  demo002 -> NIK-DUMMY-002\n";
echo "  demo003 -> NIK-DUMMY-003\n";
echo "Semua ini data fiktif untuk pengujian lokal.\n";
