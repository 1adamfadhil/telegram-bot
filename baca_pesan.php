<?php

$token = getenv('TELEGRAM_BOT_TOKEN');

if (empty($token)) {
    exit("Token bot belum disiapkan.\n");
}

$url = "https://api.telegram.org/bot" . $token . "/getUpdates";

$response = file_get_contents($url);

if ($response === false) {
    exit("Gagal mengambil pesan dari Telegram.\n");
}

$data = json_decode($response, true);

if(!is_array($data) || !($data['ok'] ?? false)) {
    exit("Respons Telegram tidak valid.\n");
}

$updates = $data['result'] ?? [];

if (empty($updates)) {
    echo "Belum ada pesan untuk dibaca.\n";
    exit;
}

foreach ($updates as $update) {
    $message = $update["message"] ?? null;

    if (!$message) {
        continue;
    }

    $chartId = $message['chat']['id'] ?? '-';
    $username = $message['from']['username'] ?? '(tanpa username)';
    $text = $message['text'] ?? '(bukan teks)';

    echo "Chat ID : " . $chartId . "\n";
    echo "Username: " . $username . "\n";
    echo "Pesan   : " . $text . "\n";
    echo "-------------------------\n";
}