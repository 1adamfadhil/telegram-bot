<?php

// Konfigurasi koneksi MySQL lokal
$host = '127.0.0.1';
$user = 'root';
$password = '';
$database = 'telegram_bot';

try {
    // Membuka koneksi ke MySQL
    $conn = new mysqli(
        $host,
        $user,
        $password,
        $database
    );

    // Mengatur karakter agar mendukung Unicode
    $conn->set_charset('utf8mb4');

    // Memeriksa database yang sedang digunakan
    $result = $conn->query('SELECT DATABASE() AS nama_database');
    $row = $result->fetch_assoc();

    echo "Koneksi PHP ke MySQL berhasil!\n";
    echo "Database aktif: " . $row['nama_database'] . "\n";

    // Memeriksa apakah tabel registrasi tersedia
    $result = $conn->query(
        "SHOW TABLES LIKE 'registrasi_telegram'"
    );

    if ($result->num_rows > 0) {
        echo "Tabel registrasi_telegram ditemukan.\n";
    } else {
        echo "Tabel registrasi_telegram belum ditemukan.\n";
    }

    $conn->close();

} catch (mysqli_sql_exception $e) {
    exit("Koneksi gagal: " . $e->getMessage() . "\n");
}