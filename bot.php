<?php

// 1. Ambil token dari environment variable
$token = getenv('TELEGRAM_BOT_TOKEN');

// 2. Pastikan token tersedia
if (!$token) {
    exit("Token bot belum disiapkan.\n");
}

// 3. Siapkan URL untuk memeriksa identitas bot
$url = "https://api.telegram.org/bot" . $token . "/getMe";

// 4. Kirim permintaan ke Telegram
$response = file_get_contents($url);

// 5. Pastikan permintaan berhasil mendapatkan respons
if ($response === false) {
    exit("Gagal menghubungi Telegram API.\n");
}

// 6. Ubah JSON menjadi array PHP
$data = json_decode($response, true);

// 7. Periksa jawaban Telegram
if (!is_array($data) || !($data['ok'] ?? false)) {
    exit("Telegram API mengembalikan respons gagal.\n");
}

// 8. Tampilkan informasi bot
echo "Koneksi Telegram berhasil!\n";
echo "Nama bot: " . $data['result']['first_name'] . "\n";
echo "Username bot: @" . $data['result']['username'] . "\n";