<?php
/**
 * Smart Secure Storage Box - Endpoint Telemetry, Sensor DHT11/Door, Auto-Close Forget-to-Close, Offline Sync & Remote Command Queue
 * POST /api/telemetry.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../config.php';

$in  = json_in();
$dev = device_auth($in);
$pdo = db();

$deviceId = (int)$dev['id'];

$locked         = !empty($in['locked']) ? 1 : 0;
$doorClosed     = array_key_exists('door_closed', $in) ? (!empty($in['door_closed']) ? 1 : 0) : 1;
$doorAlarm      = !empty($in['door_alarm']) ? 1 : 0;
$vibrationAlarm = (!empty($in['vibration_alarm']) || !empty($in['vibration'])) ? 1 : 0;
$autoClosed     = !empty($in['auto_closed']) ? 1 : 0;
$securityAlarm  = array_key_exists('security_alarm', $in) ? (!empty($in['security_alarm']) ? 1 : 0) : (int)$dev['security_alarm'];
if ($vibrationAlarm === 1) {
    $securityAlarm = 1;
}
$temp           = (isset($in['temperature']) && is_numeric($in['temperature'])) ? round((float)$in['temperature'], 2) : null;
$hum            = (isset($in['humidity']) && is_numeric($in['humidity'])) ? round((float)$in['humidity'], 2) : null;
$rssi           = (isset($in['rssi']) && is_numeric($in['rssi'])) ? (int)$in['rssi'] : null;

// Abaikan frame kosong [0,0,0,0,0] dari DHT11 (ketika pembacaan 0.00°C / 0% akibat glitch/kabel longgar)
if (($temp !== null && $temp <= 0.5) || ($hum !== null && $hum <= 1.0)) {
    $temp = null;
    $hum  = null;
}

// Hitung durasi pintu terbuka
$doorOpenSec = 0;
if ($doorClosed === 0) {
    if (isset($in['door_open_sec']) && is_numeric($in['door_open_sec'])) {
        $doorOpenSec = max(0, (int)$in['door_open_sec']);
    } else {
        $prevSec     = (int)($dev['door_open_seconds'] ?? 0);
        $doorOpenSec = ((int)$dev['door_closed'] === 0) ? ($prevSec + 2) : 1;
    }
}

$doorTimeoutSec = max(5, (int)($dev['door_timeout_sec'] ?? 30));
if (!array_key_exists('door_alarm', $in) && $doorClosed === 0 && $doorOpenSec >= $doorTimeoutSec) {
    $doorAlarm = 1;
}
if ($doorClosed === 1) {
    $doorAlarm   = 0;
    $doorOpenSec = 0;
}

// 0. Proses Konfirmasi Eksekusi Perintah Jarak Jauh (ACK dari ESP32) Terlebih Dahulu
if (isset($in['ack']) && is_array($in['ack'])) {
    $cmdId  = (int)($in['ack']['id'] ?? 0);
    $status = (string)($in['ack']['status'] ?? '');
    $msg    = substr(trim((string)($in['ack']['message'] ?? '')), 0, 250);

    if ($cmdId > 0 && in_array($status, ['SUCCESS', 'FAILED'], true)) {
        $cmdStmt = $pdo->prepare('SELECT command_type, requested_by FROM commands WHERE id = ? AND device_id = ? LIMIT 1');
        $cmdStmt->execute([$cmdId, $deviceId]);
        $cmdRow = $cmdStmt->fetch();

        $pdo->prepare(
            "UPDATE commands
             SET status = ?, result_message = ?, completed_at = NOW()
             WHERE id = ? AND device_id = ?"
        )->execute([$status, $msg, $cmdId, $deviceId]);

        $cmdType = $cmdRow['command_type'] ?? 'COMMAND';
        $reqBy   = isset($cmdRow['requested_by']) ? (int)$cmdRow['requested_by'] : null;

        if ($cmdType === 'ALARM_OFF' && $status === 'SUCCESS') {
            $pdo->prepare('UPDATE devices SET security_alarm = 0, door_alarm = 0, vibration_alarm = 0 WHERE id = ?')->execute([$deviceId]);
            $pdo->prepare('UPDATE pin_attempts SET failures = 0, blocked_until = NULL WHERE device_id = ?')->execute([$deviceId]);
            resolve_alerts($deviceId);
        }

        log_event(
            $deviceId,
            $reqBy,
            null,
            'REMOTE_ACK',
            $status,
            "ESP32 konfirmasi {$cmdType} (#{$cmdId}): {$msg}",
            ($cmdType === 'EMERGENCY_UNLOCK' ? 'EMERGENCY' : 'REMOTE')
        );
    }
}

// Status aktual Buzzer dari ESP32 (Notifikasi alarm web HANYA muncul saat buzzer ESP32 benar-benar berbunyi)
$tempThreshold = (float)($dev['temp_threshold'] ?? 35.0);
$humThreshold  = (float)($dev['humidity_threshold'] ?? 80.0);
$effTemp       = $temp ?? ($dev['temperature'] !== null ? (float)$dev['temperature'] : null);
$effHum        = $hum ?? ($dev['humidity'] !== null ? (float)$dev['humidity'] : null);

$isTempDanger  = ($effTemp !== null && $effTemp >= $tempThreshold);
$isHumDanger   = ($effHum !== null && $effHum >= $humThreshold);
$isEnvDanger   = ($isTempDanger || $isHumDanger);
$envAlarmMuted = (int)($dev['env_alarm_muted'] ?? 0);

// Jika suhu & kelembapan sudah kembali aman di bawah ambang batas, reset status mute
if (!$isEnvDanger && $envAlarmMuted === 1) {
    $envAlarmMuted = 0;
    $pdo->prepare('UPDATE devices SET env_alarm_muted = 0 WHERE id = ?')->execute([$deviceId]);
}

// Jika sebelumnya buzzer menyala karena TEMP_WARNING dan sekarang suhu/kelembapan sudah kembali aman, kirim ALARM_OFF ke ESP32
$hadActiveTempAlert = (bool)$pdo->query("SELECT id FROM alerts WHERE device_id = {$deviceId} AND alert_type = 'TEMP_WARNING' AND status = 'ACTIVE' LIMIT 1")->fetchColumn();
if (!$isEnvDanger && $hadActiveTempAlert && $doorAlarm === 0 && $vibrationAlarm === 0) {
    $securityAlarm = 0;
    $hasPendingCmd = (bool)$pdo->query("SELECT id FROM commands WHERE device_id = {$deviceId} AND status = 'PENDING' LIMIT 1")->fetchColumn();
    if (!$hasPendingCmd) {
        $pdo->prepare("INSERT INTO commands (device_id, command_type, status, reason) VALUES (?, 'ALARM_OFF', 'PENDING', 'Suhu & kelembapan kembali normal')")
            ->execute([$deviceId]);
    }
}

$hasBuzzerField = array_key_exists('buzzer_active', $in);
$buzzerActive   = $hasBuzzerField
    ? (!empty($in['buzzer_active']) ? 1 : 0)
    : (($doorAlarm === 1 || $vibrationAlarm === 1 || $securityAlarm === 1) ? 1 : 0);

$buzzerCode   = strtoupper(trim((string)($in['buzzer_code'] ?? '')));
$buzzerTitle  = trim((string)($in['buzzer_title'] ?? ''));
$buzzerReason = trim((string)($in['buzzer_reason'] ?? ''));

// Jika suhu atau kelembapan masuk zona bahaya dan belum di-mute Admin, aktifkan buzzer ESP32 & notifikasi
if ($isEnvDanger && $envAlarmMuted === 0) {
    $buzzerActive  = 1;
    $securityAlarm = 1;

    // Kirim perintah ALARM_ON ke ESP32 jika buzzer di ESP32 belum aktif
    $espBuzzerCurrentlyOn = $hasBuzzerField ? !empty($in['buzzer_active']) : !empty($in['security_alarm']);
    if (!$espBuzzerCurrentlyOn) {
        $hasPendingAlarmOn = (bool)$pdo->query("SELECT id FROM commands WHERE device_id = {$deviceId} AND status = 'PENDING' LIMIT 1")->fetchColumn();
        if (!$hasPendingAlarmOn) {
            $pdo->prepare("INSERT INTO commands (device_id, command_type, status, reason) VALUES (?, 'ALARM_ON', 'PENDING', 'Suhu/Kelembapan melewati batas aman')")
                ->execute([$deviceId]);
        }
    }

    if ($buzzerCode === '' || $buzzerCode === 'REMOTE_ALARM' || $buzzerCode === 'FAILED_ACCESS') {
        $buzzerCode = 'TEMP_WARNING';
        if ($isTempDanger && $isHumDanger) {
            $buzzerTitle  = "Buzzer Berbunyi: Suhu ({$effTemp}°C) & Kelembapan ({$effHum}%) Bahaya";
            $buzzerReason = "Buzzer aktif karena suhu {$effTemp}°C (batas {$tempThreshold}°C) & kelembapan {$effHum}% (batas {$humThreshold}%) melewati batas aman.";
        } elseif ($isTempDanger) {
            $buzzerTitle  = "Buzzer Berbunyi: Suhu Kotak Bahaya ({$effTemp}°C)";
            $buzzerReason = "Buzzer aktif karena sensor DHT11 mendeteksi suhu {$effTemp}°C (melebihi batas aman {$tempThreshold}°C).";
        } else {
            $buzzerTitle  = "Buzzer Berbunyi: Kelembapan Kotak Bahaya ({$effHum}%)";
            $buzzerReason = "Buzzer aktif karena sensor DHT11 mendeteksi kelembapan {$effHum}% (melebihi batas aman {$humThreshold}%).";
        }
    }
}

if ($buzzerActive === 0) {
    $doorAlarm      = 0;
    $vibrationAlarm = 0;
    $securityAlarm  = 0;
}

// 1. Update status live perangkat di tabel devices
$upd = $pdo->prepare(
    'UPDATE devices
     SET locked = ?,
         door_closed = ?,
         door_open_seconds = ?,
         door_alarm = ?,
         vibration_alarm = ?,
         last_vibration_at = IF(? = 1, NOW(), last_vibration_at),
         security_alarm = ?,
         temperature = COALESCE(?, temperature),
         humidity = COALESCE(?, humidity),
         rssi = COALESCE(?, rssi),
         last_seen = NOW()
     WHERE id = ?'
);
$upd->execute([
    $locked,
    $doorClosed,
    $doorOpenSec,
    $doorAlarm,
    $vibrationAlarm,
    $vibrationAlarm,
    $securityAlarm,
    $temp,
    $hum,
    $rssi,
    $deviceId
]);

// 2. Catat log jika pintu baru saja selesai menutup otomatis (Forget to Close Auto-Close)
if ($autoClosed === 1) {
    log_event(
        $deviceId,
        null,
        null,
        'AUTO_CLOSE_FORGOT',
        'SUCCESS',
        "Pintu terbuka > {$doorTimeoutSec} detik — Servo otomatis menutup & mengunci kotak (Forget to Close)",
        'SENSOR'
    );
}

// 3. Sinkronisasi Notifikasi Alarm Web HANYA Ketika Buzzer Berbunyi (Berdasarkan Penyebab Bunyi Buzzer)
if ($buzzerActive === 1) {
    if ($buzzerCode === '') {
        if ($vibrationAlarm === 1) {
            $buzzerCode   = 'VIBRATION_ALERT';
            $buzzerTitle  = 'Buzzer Berbunyi: Sensor Getaran Terpicu';
            $buzzerReason = "Buzzer aktif karena sensor getaran mendeteksi guncangan/benturan fisik pada Storage Box ({$dev['code']}).";
        } elseif ($doorAlarm === 1) {
            $buzzerCode   = 'FORGOT_CLOSE';
            $buzzerTitle  = "Buzzer Berbunyi: Pintu Terbuka > {$doorTimeoutSec} Detik";
            $buzzerReason = "Buzzer peringatan aktif karena pintu dibiarkan terbuka lebih dari {$doorTimeoutSec} detik.";
        } else {
            $buzzerCode   = 'FAILED_ACCESS';
            $buzzerTitle  = "Buzzer Berbunyi: Peringatan Keamanan ({$dev['code']})";
            $buzzerReason = "Buzzer keamanan aktif pada {$dev['code']} akibat salah input PIN berulang atau alarm jarak jauh.";
        }
    } else {
        if ($buzzerTitle === '') {
            $buzzerTitle = "Buzzer Berbunyi ({$buzzerCode})";
        }
        if ($buzzerReason === '') {
            $buzzerReason = "Buzzer peringatan sedang berbunyi pada Storage Box ({$dev['code']}).";
        }
    }

    // Selesaikan alert aktif lain yang penyebab buzzernya sudah berganti
    $pdo->prepare("UPDATE alerts SET status = 'RESOLVED', resolved_at = NOW() WHERE device_id = ? AND status = 'ACTIVE' AND alert_type != ?")
        ->execute([$deviceId, $buzzerCode]);

    // Buat notifikasi aktif sesuai penyebab bunyi buzzer saat ini
    trigger_alert($deviceId, $buzzerCode, $buzzerTitle, $buzzerReason);

    // Catat ke riwayat log saat transisi mulai bunyi
    if ($vibrationAlarm === 1 && (int)($dev['vibration_alarm'] ?? 0) === 0) {
        log_event(
            $deviceId,
            null,
            null,
            ($buzzerCode === 'FORCED_OPEN' ? 'FORCED_OPEN_ALARM' : 'VIBRATION_ALARM'),
            'FAILED',
            $buzzerReason,
            'SENSOR'
        );
    } elseif ($doorAlarm === 1 && (int)$dev['door_alarm'] === 0) {
        log_event(
            $deviceId,
            null,
            null,
            ($buzzerCode === 'DOOR_CLOSE_FAILED' ? 'DOOR_CLOSE_FAILED' : 'DOOR_TIMEOUT_ALARM'),
            'FAILED',
            $buzzerReason,
            'SENSOR'
        );
    }
} else {
    // Buzzer ESP32 tidak berbunyi: pastikan seluruh notifikasi alarm berstatus RESOLVED
    resolve_alerts($deviceId);
}

// 4. Sinkronisasi Data Offline dari Memori ESP32 saat Koneksi Kembali Tersedia (Hanya Masuk Riwayat Log)
if (!empty($in['offline_logs']) && is_array($in['offline_logs'])) {
    foreach ($in['offline_logs'] as $item) {
        if (!is_array($item)) {
            continue;
        }
        $uName   = isset($item['username']) ? trim((string)$item['username']) : null;
        $act     = trim((string)($item['action'] ?? 'OFFLINE_AUTH'));
        $res     = in_array(($item['result'] ?? ''), ['SUCCESS', 'FAILED', 'INFO'], true) ? $item['result'] : 'INFO';
        $agoSec  = isset($item['ago_sec']) ? max(0, (int)$item['ago_sec']) : 0;
        $details = trim((string)($item['details'] ?? 'Sinkronisasi data offline ESP32'));
        if ($agoSec > 0) {
            $details .= " (terjadi {$agoSec} detik lalu saat offline)";
        }

        $uId = null;
        if ($uName !== null && $uName !== '') {
            $uSt = $pdo->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
            $uSt->execute([$uName]);
            $uId = (int)$uSt->fetchColumn() ?: null;
        }

        log_event($deviceId, $uId, $uName, $act, $res, $details, 'OFFLINE_SYNC');
    }
}

// 6. Ambil Perintah Jarak Jauh Berikutnya yang Berstatus PENDING
$nextCmdStmt = $pdo->prepare(
    "SELECT id, command_type, reason
     FROM commands
     WHERE device_id = ? AND status = 'PENDING'
     ORDER BY id ASC
     LIMIT 1"
);
$nextCmdStmt->execute([$deviceId]);
$nextCommand = $nextCmdStmt->fetch() ?: null;

// 7. Ambil Daftar Hash PIN Aktif pada Device ini untuk Disimpan di Memori Lokal ESP32 (NVS Offline Auth)
$pinsStmt = $pdo->prepare(
    "SELECT u.username AS u, du.role AS r, du.pin_sha256 AS h
     FROM device_users du
     INNER JOIN users u ON u.id = du.user_id
     WHERE du.device_id = ?
       AND du.status = 'APPROVED'
       AND u.active = 1
       AND du.pin_sha256 IS NOT NULL
       AND du.pin_sha256 != ''"
);
$pinsStmt->execute([$deviceId]);
$offlinePins = $pinsStmt->fetchAll();

$tempThreshold = (float)($dev['temp_threshold'] ?? 35.0);
$humThreshold  = (float)($dev['humidity_threshold'] ?? 80.0);

json_out([
    'ok'                 => true,
    'device_matched'     => true,
    'command'            => $nextCommand,
    'device_credentials' => [
        'device_code' => (string)$dev['code'],
        'api_key'     => (string)$dev['api_key'],
        'device_name' => (string)$dev['name'],
    ],
    'settings'           => [
        'door_timeout_sec'   => $doorTimeoutSec,
        'auto_lock_sec'      => max(3, (int)($dev['auto_lock_sec'] ?? 10)),
        'max_pin_attempts'   => max(1, (int)($dev['max_pin_attempts'] ?? 3)),
        'temp_threshold'     => $tempThreshold,
        'hum_threshold'      => $humThreshold,
        'humidity_threshold' => $humThreshold,
    ],
    'offline_pins'       => $offlinePins
]);
