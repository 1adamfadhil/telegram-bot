<?php
date_default_timezone_set('Asia/Jakarta');

$token = getenv('TELEGRAM_BOT_TOKEN');

if (!$token) {
    exit("Token bot belum disiapkan.\n");
}

$baseUrl = "https://api.telegram.org/bot" . $token;

$response = file_get_contents($baseUrl . "/getUpdates");

if ($response === false) {
    exit("Gaga; mengambil pesan dari Telegram.\n");
}

$data = json_decode($response, true);

if (!is_array($data) || !($data['ok'] ?? false)) {
    exit("Response Telegram tidak valid.\n");
}

$updates = $data['result'] ?? [];

if (empty($updates)) {
    exit("Belum ada pesan masuk. Kirim pesan baru ke bot.\n");
}

$lastUpdate = $updates[count($updates) - 1];
$message = $lastUpdate['message'] ?? null;

if (!$message || !isset($message['chat']['id'])) {
    exit("Pembaruan terakhir bukan pesan chat biasa.\n");
}

$chatId = $message['chat']['id'];
$incomingText = $message['text'] ?? '(pesan tanpa teks)';

// Siapkan file untuk menyimpan status registrasi sementara
$stateFile = __DIR__ . '/status_registrasi.json';
$states = [];

if (file_exists($stateFile)) {
    $savedStates = json_decode(
        file_get_contents($stateFile),
        true
    );

    if (is_array($savedStates)) {
        $states = $savedStates;
    }
}

// Gunakan ID chat sebagai identitas percakapan
$chatKey = (string) $chatId;

// Tentukan tindakan berdasarkan pesan dan status pengguna
if ($incomingText === '/start') {
    $states[$chatKey] = [
        'status' => 'menunggu_nik'
    ];

    $replyText = "Halo! Selamat datang.\n";
    $replyText .= "Silakan kirim NIK pegawai kamu.";
} elseif (($states[$chatKey]['status'] ?? '') === 'menunggu_nik') {

    $nik = trim($incomingText);

    if ($nik === '' || str_starts_with($nik, '/')) {
        $replyText = "Input belum sesuai.\n";
        $replyText .= "Silakan kirim NIK pegawai sebagai teks.";
    } elseif (strlen($nik) > 100) {
        $replyText = "NIK terlalu panjang. Silakan periksa kembali.";
    } else {
        $conn = null;
        $stmt = null;

        try {
            mysqli_report(
                MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT
            );

            // Identitas akun Telegram
            $telegramUserId = (string) ($message['from']['id'] ?? '');
            $username = $message['from']['username'] ?? null;
            $firstName = $message['from']['first_name'] ?? null;

            if ($telegramUserId === '') {
                throw new RuntimeException(
                    'ID pengguna Telegram tidak ditemukan.'
                );
            }

            // Koneksi ke MySQL lokal Laragon
            $conn = new mysqli(
                '127.0.0.1',
                'root',
                '',
                'telegram_bot'
            );

            $conn->set_charset('utf8mb4');

            // Simpan registrasi atau perbarui data akun yang sama
            $sql = "INSERT INTO registrasi_telegram
                    (
                        telegram_user_id,
                        chat_id,
                        username,
                        first_name,
                        nik_pegawai
                    )
                    VALUES (?, ?, ?, ?, ?) AS data_baru
                    ON DUPLICATE KEY UPDATE
                        chat_id = data_baru.chat_id,
                        username = data_baru.username,
                        first_name = data_baru.first_name,
                        nik_pegawai = data_baru.nik_pegawai,
                        registered_at = CURRENT_TIMESTAMP";

            $stmt = $conn->prepare($sql);

            $chatIdString = (string) $chatId;

            $stmt->bind_param(
                'sssss',
                $telegramUserId,
                $chatIdString,
                $username,
                $firstName,
                $nik
            );

            $stmt->execute();

            $stmt->close();
            $conn->close();

            // Hapus status menunggu setelah penyimpanan berhasil.
            // NIK tidak lagi disimpan di file status JSON.
            unset($states[$chatKey]);

            $replyText = "Registrasi berhasil dicatat di MySQL lokal.\n";
            $replyText .= "NIK belum dicocokkan dengan database pegawai.";
        } catch (Throwable $e) {
            if ($stmt instanceof mysqli_stmt) {
                $stmt->close();
            }

            if ($conn instanceof mysqli) {
                $conn->close();
            }

            // Catat detail error di terminal, bukan di chat pengguna.
            fwrite(
                STDERR,
                "Gagal menyimpan registrasi: "
                    . $e->getMessage()
                    . PHP_EOL
            );

            $replyText = "Registrasi belum berhasil disimpan. Silakan coba lagi.";
        }
    }
} else {
    $replyText = "Untuk memulai registrasi NIK, kirim /start.";
}

// Simpan status terbaru ke file
$savedJson = json_encode(
    $states,
    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
);

if (
    $savedJson === false ||
    file_put_contents($stateFile, $savedJson, LOCK_EX) === false
) {
    exit("Gagal menyimpan status registrasi.\n");
}

$postData = http_build_query([
    'chat_id' => $chatId,
    'text' => $replyText
]);

$option = [
    'http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
        'content' => $postData,
        'timeout' => 10,
        'ignore_errors' => true
    ]
];

$sendResponse = file_get_contents(
    $baseUrl . "/sendMessage",
    false,
    stream_context_create($option)
);

if ($sendResponse === false) {
    exit("Gagal mengirim balasan.\n");
}

$sendData = json_decode($sendResponse, true);

if (!is_array($sendData) || !($sendData['ok'] ?? false)) {
    exit("Telegram gagal mengirim balasan.\n");
}

$nextOffset = (int)$lastUpdate['update_id'] + 1;
file_get_contents($baseUrl . "/getUpdates?offset=" . $nextOffset);

echo "Balasan berhasi dikirim ke Telegram.\n";
echo "pesan yang dibalas; " . $incomingText . "\n";
