<?php

date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// Ambil token dari environment variable yang disediakan launcher.
$token = getenv('TELEGRAM_BOT_TOKEN');
if (!$token) {
    fwrite(STDERR, "Token belum tersedia. Periksa konfigurasi token bot.\n");
    exit(1);
}

$apiBase = 'https://api.telegram.org/bot' . $token;
$verificationBaseUrl = rtrim(
    getenv('BOT_VERIFICATION_BASE_URL')
        ?: 'http://127.0.0.1/telegram-verifikasi/verifikasi_login.php',
    '/'
);
$stateFile = __DIR__ . '/status_registrasi.json';
$offsetFile = __DIR__ . '/telegram_update_offset.txt';

/** Membuat koneksi ke database lokal. */
function botDbConnect(): mysqli
{
    $conn = new mysqli('127.0.0.1', 'root', '', 'telegram_bot');
    $conn->set_charset('utf8mb4');
    return $conn;
}

/** Mencari apakah akun Telegram sudah pernah terdaftar. */
function findRegistrationByTelegramId(string $telegramUserId): ?array
{
    $conn = botDbConnect();
    try {
        $stmt = $conn->prepare(
            'SELECT id, nik_pegawai FROM registrasi_telegram WHERE telegram_user_id = ? LIMIT 1'
        );
        $stmt->bind_param('s', $telegramUserId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    } finally {
        $conn->close();
    }
}

/** Mencari apakah NIK sudah terhubung ke akun Telegram lain. */
function findRegistrationByNik(string $nik): ?array
{
    $conn = botDbConnect();
    try {
        $stmt = $conn->prepare(
            'SELECT id, telegram_user_id FROM registrasi_telegram WHERE nik_pegawai = ? LIMIT 1'
        );
        $stmt->bind_param('s', $nik);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    } finally {
        $conn->close();
    }
}

/** Menyimpan registrasi baru tanpa memperbarui registrasi lama. */
function insertRegistration(
    string $telegramUserId,
    string $chatId,
    ?string $username,
    ?string $firstName,
    string $nik
): void {
    $conn = botDbConnect();
    try {
        $sql = 'INSERT INTO registrasi_telegram
                (telegram_user_id, chat_id, username, first_name, nik_pegawai)
                VALUES (?, ?, ?, ?, ?)';
        $stmt = $conn->prepare($sql);
        $stmt->bind_param(
            'sssss',
            $telegramUserId,
            $chatId,
            $username,
            $firstName,
            $nik
        );
        $stmt->execute();
        $stmt->close();
    } finally {
        $conn->close();
    }
}


/** Membuat permintaan verifikasi NIK dengan token sekali pakai (10 menit). */
function createVerificationRequest(
    string $telegramUserId,
    string $chatId,
    ?string $username,
    ?string $firstName,
    string $nik,
    ?int $replyToMessageId
): string {
    $conn = botDbConnect();
    try {
        // Batalkan permintaan lama yang belum selesai untuk akun Telegram ini.
        $cancel = $conn->prepare(
            "UPDATE telegram_verification_requests
             SET status = 'cancelled'
             WHERE telegram_user_id = ? AND status = 'pending'"
        );
        $cancel->bind_param('s', $telegramUserId);
        $cancel->execute();
        $cancel->close();

        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $sql = "INSERT INTO telegram_verification_requests
                (token_hash, telegram_user_id, chat_id, username, first_name,
                 nik_pegawai, reply_to_message_id, status, expires_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', DATE_ADD(NOW(), INTERVAL 10 MINUTE))";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param(
            'ssssssi',
            $tokenHash,
            $telegramUserId,
            $chatId,
            $username,
            $firstName,
            $nik,
            $replyToMessageId
        );
        $stmt->execute();
        $stmt->close();
        return $rawToken;
    } finally {
        $conn->close();
    }
}

/** Batalkan permintaan verifikasi yang masih pending untuk suatu akun. */
function cancelPendingVerifications(string $telegramUserId): void
{
    $conn = botDbConnect();
    try {
        $stmt = $conn->prepare(
            "UPDATE telegram_verification_requests
             SET status = 'cancelled'
             WHERE telegram_user_id = ? AND status = 'pending'"
        );
        $stmt->bind_param('s', $telegramUserId);
        $stmt->execute();
        $stmt->close();
    } finally {
        $conn->close();
    }
}

/** Mengirim hasil verifikasi yang dicatat halaman login ke Telegram. */
function notifyVerificationResults(string $apiBase): void
{
    $conn = null;
    try {
        $conn = botDbConnect();
        $sql = "SELECT id, chat_id, reply_to_message_id, notification_code
                FROM telegram_verification_requests
                WHERE notification_code IS NOT NULL
                  AND notification_sent_at IS NULL
                ORDER BY id ASC
                LIMIT 20";
        $result = $conn->query($sql);
        $items = $result->fetch_all(MYSQLI_ASSOC);

        foreach ($items as $item) {
            $messages = [
                'verification_success' => "Verifikasi berhasil! NIK kamu sudah sesuai dengan username dan password yang ada di database. NIK berhasil didaftarkan ke akun Telegram ini.",
                'nik_mismatch' => "Maaf, akun login tersebut tidak sesuai dengan NIK yang kamu masukkan. Silakan kembali ke halaman verifikasi dan login dengan akun yang sesuai.",
                'nik_already_registered' => "Maaf, NIK tersebut sudah terdaftar pada akun Telegram lain. Registrasi ditolak.",
                'telegram_already_registered' => "Akun Telegram ini sudah terdaftar. Kamu tidak perlu registrasi lagi.",
                'verification_expired' => "Link verifikasi sudah kedaluwarsa. Silakan kirim /registrasi untuk mencoba kembali."
            ];
            $notice = $messages[$item['notification_code']] ?? null;
            if ($notice === null) {
                continue;
            }

            $replyTo = $item['reply_to_message_id'] !== null
                ? (int) $item['reply_to_message_id']
                : null;

            if (sendReply($apiBase, (string)$item['chat_id'], $notice, $replyTo)) {
                $mark = $conn->prepare(
                    "UPDATE telegram_verification_requests
                     SET notification_sent_at = NOW()
                     WHERE id = ? AND notification_sent_at IS NULL"
                );
                $id = (int)$item['id'];
                $mark->bind_param('i', $id);
                $mark->execute();
                $mark->close();
            }
        }
    } catch (Throwable $e) {
        // Jangan log token, NIK, username, atau password.
        fwrite(STDERR, "Gagal memeriksa notifikasi verifikasi. Kode error: " . $e->getCode() . PHP_EOL);
    } finally {
        if ($conn instanceof mysqli) {
            $conn->close();
        }
    }
}

/** Mengirim permintaan ke Telegram Bot API. */
function telegramRequest(
    string $apiBase,
    string $method,
    array $params = [],
    int $timeout = 10
): ?array {
    $options = [
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => http_build_query($params),
            'timeout' => $timeout,
            'ignore_errors' => true
        ]
    ];

    $raw = @file_get_contents(
        $apiBase . '/' . $method,
        false,
        stream_context_create($options)
    );

    if ($raw === false) {
        return null;
    }

    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

/** Menyimpan status percakapan sementara, bukan NIK. */
function saveStates(string $path, array $states): bool
{
    $json = json_encode($states, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        return false;
    }
    return file_put_contents($path, $json, LOCK_EX) !== false;
}

/** Mengirim balasan sebagai reply ke pesan pemicu dan menampilkan tombol jika diperlukan. */
function sendReply(
    string $apiBase,
    string $chatId,
    string $text,
    ?int $replyToMessageId = null,
    ?array $replyMarkup = null
): bool {
    $params = [
        'chat_id' => $chatId,
        'text' => $text
    ];

    if ($replyToMessageId !== null) {
        $params['reply_parameters'] = json_encode([
            'message_id' => $replyToMessageId
        ]);
    }

    if ($replyMarkup !== null) {
        $params['reply_markup'] = json_encode(
            $replyMarkup,
            JSON_UNESCAPED_UNICODE
        );
    }

    $result = telegramRequest($apiBase, 'sendMessage', $params);
    return is_array($result) && ($result['ok'] ?? false);
}

// Muat status percakapan yang masih berlangsung.
$states = [];
if (is_file($stateFile)) {
    $saved = json_decode(file_get_contents($stateFile), true);
    if (is_array($saved)) {
        $states = $saved;
    }
}

// Tentukan posisi update. Saat peluncuran pertama, lewati pesan latihan yang lama.
if (is_file($offsetFile)) {
    $savedOffset = trim(file_get_contents($offsetFile));
    $offset = ctype_digit($savedOffset) ? (int) $savedOffset : 0;
} else {
    $offset = 0;
    $skipped = 0;
    $initial = telegramRequest($apiBase, 'getUpdates', ['timeout' => 0]);

    if ($initial === null || !($initial['ok'] ?? false)) {
        fwrite(STDERR, "Gagal menyiapkan pembacaan pesan Telegram.\n");
        exit(1);
    }

    $pending = $initial['result'] ?? [];
    while (!empty($pending)) {
        foreach ($pending as $item) {
            $offset = max($offset, (int) $item['update_id'] + 1);
        }
        $skipped += count($pending);

        $initial = telegramRequest(
            $apiBase,
            'getUpdates',
            ['offset' => $offset, 'timeout' => 0]
        );
        if ($initial === null || !($initial['ok'] ?? false)) {
            fwrite(STDERR, "Gagal menyiapkan update Telegram.\n");
            exit(1);
        }
        $pending = $initial['result'] ?? [];
    }

    if (file_put_contents($offsetFile, (string) $offset, LOCK_EX) === false) {
        fwrite(STDERR, "Gagal menyimpan posisi update Telegram.\n");
        exit(1);
    }
    if ($skipped > 0) {
        echo "Update lama yang dilewati: $skipped\n";
    }
}

echo "Bot listener aktif.\n";
echo "Kirim /registrasi untuk memulai; /start juga tersedia.\n";
echo "Tekan Ctrl+C untuk menghentikan bot.\n";

// Long polling: menunggu pesan atau klik tombol baru.
while (true) {
    $result = telegramRequest(
        $apiBase,
        'getUpdates',
        ['offset' => $offset, 'timeout' => 25],
        40
    );

    if ($result === null) {
        fwrite(STDERR, "Koneksi Telegram gagal. Mencoba kembali...\n");
        sleep(2);
        continue;
    }

    if (!($result['ok'] ?? false)) {
        $description = $result['description'] ?? 'Kesalahan tidak diketahui';
        fwrite(STDERR, "Telegram API: $description\n");
        if (str_contains($description, 'Conflict')) {
            fwrite(STDERR, "Kemungkinan ada listener lain yang memakai getUpdates. Hentikan proses ganda.\n");
            exit(20);
        }
        sleep(2);
        continue;
    }

    foreach (($result['result'] ?? []) as $update) {
        $updateId = (int) $update['update_id'];
        $callbackQuery = $update['callback_query'] ?? null;
        $isCallback = is_array($callbackQuery);
        $message = $isCallback
            ? ($callbackQuery['message'] ?? null)
            : ($update['message'] ?? null);

        if ($isCallback && isset($callbackQuery['id'])) {
            telegramRequest(
                $apiBase,
                'answerCallbackQuery',
                ['callback_query_id' => $callbackQuery['id']]
            );
        }

        if (!$message || !isset($message['chat']['id'])) {
            $offset = $updateId + 1;
            file_put_contents($offsetFile, (string) $offset, LOCK_EX);
            continue;
        }

        $chatId = (string) $message['chat']['id'];
        $chatKey = $chatId;
        $telegramUserId = (string) (
            $isCallback
            ? ($callbackQuery['from']['id'] ?? '')
            : ($message['from']['id'] ?? '')
        );
        $incomingText = $isCallback
            ? (string) ($callbackQuery['data'] ?? '')
            : trim((string) ($message['text'] ?? ''));
        $replyToMessageId = isset($message['message_id'])
            ? (int) $message['message_id']
            : null;
        $replyMarkup = null;
        $replyText = '';

        if (($message['chat']['type'] ?? '') !== 'private') {
            $replyText = 'Untuk menjaga kerahasiaan data, gunakan bot melalui chat pribadi.';
        } elseif ($telegramUserId === '') {
            $replyText = 'Identitas akun Telegram tidak terbaca. Silakan coba lagi.';
        } elseif ($incomingText === '') {
            $replyText = 'Saat ini bot hanya menerima pesan teks.';
        } elseif ($incomingText === '/start') {
            try {
                $existingUser = findRegistrationByTelegramId($telegramUserId);
                unset($states[$chatKey]);
                if (!saveStates($stateFile, $states)) {
                    throw new RuntimeException('Gagal menyimpan status percakapan.');
                }
                if ($existingUser !== null) {
                    $replyText = 'Akun Telegram ini sudah terdaftar. Kamu tidak perlu registrasi lagi.';
                } else {
                    // Teks ini dipertahankan sesuai perubahan manual Adam.
                    $replyText = 'Silahkan klik /registrasi.';
                }
            } catch (Throwable $e) {
                fwrite(STDERR, 'Gagal memeriksa status akun Telegram. Kode: ' . $e->getCode() . "\n");
                $replyText = 'Status akun belum bisa diperiksa. Silakan coba lagi beberapa saat.';
            }
        } elseif ($incomingText === '/registrasi') {
            try {
                // Akun yang sudah terdaftar tidak boleh memulai registrasi ulang.
                $existingUser = findRegistrationByTelegramId($telegramUserId);

                if ($existingUser !== null) {
                    unset($states[$chatKey]);
                    if (!saveStates($stateFile, $states)) {
                        throw new RuntimeException('Gagal menyimpan status percakapan.');
                    }

                    $replyText = 'Akun Telegram ini sudah terdaftar. Kamu tidak perlu registrasi lagi.';
                } else {
                    // Langsung minta NIK, tanpa tombol atau pilihan tambahan.
                    $states[$chatKey] = ['status' => 'menunggu_nik'];
                    if (!saveStates($stateFile, $states)) {
                        throw new RuntimeException('Gagal menyimpan status percakapan.');
                    }

                    $replyText = "Silakan kirim NIK yang ingin didaftarkan.\n";
                    $replyText .= 'Pastikan NIK yang kamu masukkan benar. Ketik /cancel untuk membatalkan.';
                }
            } catch (Throwable $e) {
                fwrite(STDERR, 'Gagal memeriksa status akun Telegram. Kode: ' . $e->getCode() . "\n");
                $replyText = 'Registrasi belum bisa dimulai. Silakan coba lagi beberapa saat.';
            }
        } elseif ($incomingText === '/cancel') {
            cancelPendingVerifications($telegramUserId);
            unset($states[$chatKey]);
            if (!saveStates($stateFile, $states)) {
                fwrite(STDERR, "Gagal menyimpan status registrasi.\n");
                exit(1);
            }
            $replyText = 'Registrasi dibatalkan. Kirim /registrasi jika ingin mencoba lagi.';
        } elseif (($states[$chatKey]['status'] ?? '') === 'menunggu_nik' && !$isCallback) {
            $nik = trim($incomingText);

            if ($nik === '' || str_starts_with($nik, '/')) {
                $replyText = 'Silakan kirim NIK sebagai teks, atau /cancel untuk membatalkan.';
            } elseif (strlen($nik) > 100) {
                $replyText = 'Input terlalu panjang. Silakan periksa kembali.';
            } else {
                try {
                    // Cek ulang status akun untuk mencegah registrasi ulang.
                    $existingUser = findRegistrationByTelegramId($telegramUserId);
                    if ($existingUser !== null) {
                        unset($states[$chatKey]);
                        cancelPendingVerifications($telegramUserId);
                        if (!saveStates($stateFile, $states)) {
                            throw new RuntimeException('Gagal menyimpan status percakapan.');
                        }
                        $replyText = 'Akun Telegram ini sudah terdaftar. Kamu tidak perlu registrasi lagi.';
                    } else {
                        // NIK yang sudah terdaftar tidak boleh diajukan kembali.
                        $existingNik = findRegistrationByNik($nik);
                        if ($existingNik !== null) {
                            $replyText = 'Maaf, NIK tersebut sudah terdaftar. Silakan masukkan NIK yang lain.';
                        } else {
                            $username = isset($message['from']['username'])
                                ? (string) $message['from']['username']
                                : null;
                            $firstName = isset($message['from']['first_name'])
                                ? (string) $message['from']['first_name']
                                : null;

                            $rawToken = createVerificationRequest(
                                $telegramUserId,
                                $chatId,
                                $username,
                                $firstName,
                                $nik,
                                $replyToMessageId
                            );

                            unset($states[$chatKey]);
                            if (!saveStates($stateFile, $states)) {
                                cancelPendingVerifications($telegramUserId);
                                throw new RuntimeException('Gagal menyimpan status percakapan.');
                            }

                            $verificationUrl = $verificationBaseUrl
                                . '?token=' . rawurlencode($rawToken);
                            $replyText = "NIK diterima. Untuk memverifikasi bahwa NIK tersebut sesuai dengan akun database kamu, buka halaman berikut:\n";
                            $replyText .= $verificationUrl . "\n\n";
                            $replyText .= 'Silahkan login menggunakan username dan password yang terdaftar untuk NIK ini. Registrasi hanya disimpan setelah berhasil verifikasi login.';
                        }
                    }
                } catch (Throwable $e) {
                    fwrite(STDERR, 'Gagal memulai verifikasi. Kode error: ' . $e->getCode() . "\n");
                    $replyText = 'Verifikasi belum bisa dimulai. Silakan coba lagi beberapa saat.';
                }
            }
        } else {
            try {
                $existingUser = findRegistrationByTelegramId($telegramUserId);
                if ($existingUser !== null) {
                    $replyText = 'Akun Telegram ini sudah terdaftar. Kamu tidak perlu registrasi lagi.';
                } else {
                    $replyText = 'Untuk memulai, kirim /registrasi.';
                }
            } catch (Throwable $e) {
                fwrite(STDERR, 'Gagal memeriksa status akun Telegram. Kode: ' . $e->getCode() . "\n");
                $replyText = 'Status akun belum bisa diperiksa. Silakan coba lagi beberapa saat.';
            }
        }

        if (!sendReply($apiBase, $chatId, $replyText, $replyToMessageId, $replyMarkup)) {
            fwrite(STDERR, "Gagal mengirim balasan Telegram.\n");
        }

        $offset = $updateId + 1;
        if (file_put_contents($offsetFile, (string) $offset, LOCK_EX) === false) {
            fwrite(STDERR, "Gagal menyimpan posisi update.\n");
            exit(1);
        }

        echo "Update $updateId selesai diproses.\n";
    }

    // Notifikasi dari halaman login akan dikirim paling lambat setelah satu siklus polling.
    notifyVerificationResults($apiBase);
}
