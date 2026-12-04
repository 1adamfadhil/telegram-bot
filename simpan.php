<?php

// 1. Konfigurasi database lokal
$conn = new mysqli(
    '127.0.0.1',
    'root',
    '',
    'telegram_bot'
);

$conn->set_charset('utf8mb4');

// 2. Siapkan data dummy untuk pengujian
$telegramUserId = '987654321012345678';
$chatId = '987654321012345678';
$username = 'user_tes';
$firstName = 'User Tes';
$nik = 'NIK-TEST-DB-001';

// 3. Siapkan perintah SQL
$sql = "INSERT INTO registrasi_telegram
        (telegram_user_id, chat_id, username, first_name, nik_pegawai)
        VALUES (?, ?, ?, ?, ?)";

// 4. Siapkan statement agar data diisi secara aman
$stmt = $conn->prepare($sql);

// 5. Hubungkan parameter dengan nilai data
$stmt->bind_param(
    'sssss',
    $telegramUserId,
    $chatId,
    $username,
    $firstName,
    $nik
);

// 6. Jalankan perintah penyimpanan
if ($stmt->execute()) {
    echo "Data dummy berhasil disimpan!\n";
    echo "ID data: " . $stmt->insert_id . "\n";
} else {
    echo "Data gagal disimpan.\n";
}

$stmt->close();
$conn->close();
