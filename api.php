<?php

ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/php_errors.log');
register_shutdown_function(function() {
    $error = error_get_last();

    if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json');
        }

        echo json_encode([
            'success' => false,
            'error' => 'Errore fatale del server durante l\'elaborazione (probabile timeout o memoria esaurita): ' . $error['message'],
            'fatal' => true,
        ]);
    }
});

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

$apiDebugLog = __DIR__ . '/api_debug.log';

if (is_file($apiDebugLog) && @filesize($apiDebugLog) > 524288) {
    @file_put_contents($apiDebugLog, '');
}

@file_put_contents(
    $apiDebugLog,
    date('H:i:s') . ' ' . ($_GET['action'] ?? '-') . ' ' . ($_SERVER['REMOTE_ADDR'] ?? '-') . "\n",
    FILE_APPEND
);

try {
    if (file_exists(__DIR__ . '/vendor/autoload.php')) {
        require_once __DIR__ . '/vendor/autoload.php';
    }

    require_once __DIR__ . '/includes/Database.php';
    require_once __DIR__ . '/includes/Auth.php';
    require_once __DIR__ . '/includes/StorageManager.php';
    require_once __DIR__ . '/includes/RemoteZipReader.php';

    if (!function_exists('revivoTempDir')) {
        function revivoTempDir() {
            static $dir = null;

            if ($dir !== null) {
                return $dir;
            }

            $candidate = __DIR__ . '/tmp';

            if (!is_dir($candidate)) {
                @mkdir($candidate, 0775, true);
            }

            if (is_dir($candidate) && is_writable($candidate)) {
                $dir = $candidate;
            } else {
                $dir = sys_get_temp_dir();
            }

            return $dir;
        }
    }

    $config = require __DIR__ . '/config/storage.php';
    $storageManager = new StorageManager($config);
    $baseDir = __DIR__ . '/chat-files';

    if (!file_exists($baseDir)) {
        mkdir($baseDir, 0777, true);
    }

    $fpDir = __DIR__ . '/fp';

    if (!file_exists($fpDir)) {
        mkdir($fpDir, 0777, true);
    }

    define('APP_BASE_URL_PATH', '');

    function getScriptDir() {
        return rtrim(APP_BASE_URL_PATH, '/');
    }

    function normalizeMediaUrl($url) {
        if (!$url || !is_string($url)) return $url;

        if (preg_match('#^(https?:)?//#i', $url) || strpos($url, 'data:') === 0) {
            return $url;
        }

        $clean = preg_replace('#^.*?(fp/|api\.php\?)#', '$1', ltrim($url, '/'));
        return getScriptDir() . '/' . $clean;
    }

    function toPublicUrl($absPath) {
        $rel = str_replace(__DIR__ . DIRECTORY_SEPARATOR, '', $absPath);
        $rel = str_replace(__DIR__ . '/', '', $rel);
        $rel = str_replace('\\', '/', $rel);
        $parts = explode('/', $rel);
        $parts = array_map('rawurlencode', $parts);
        $relPath = implode('/', $parts);
        return getScriptDir() . '/' . $relPath;
    }

    function isCapExceededError($exceptionOrMessage) {
        $message = $exceptionOrMessage instanceof Throwable
            ? $exceptionOrMessage->getMessage()
            : (string)$exceptionOrMessage;
        return preg_match('/cap[\s_]*exceeded|(?:download|storage|transaction)[\s_]*cap(?![a-z])/i', $message) === 1
            || (stripos($message, 'accessdenied') !== false && stripos($message, 'cap') !== false);
    }

    function formatWaitUntilMidnightPacific() {
        $nowPacific = new DateTime('now', new DateTimeZone('America/Los_Angeles'));
        $midnightPacific = new DateTime('tomorrow midnight', new DateTimeZone('America/Los_Angeles'));
        $secondsLeft = $midnightPacific->getTimestamp() - $nowPacific->getTimestamp();

        if ($secondsLeft < 0) {
            $secondsLeft = 0;
        }

        $hours = intdiv($secondsLeft, 3600);
        $minutes = intdiv($secondsLeft % 3600, 60);
        $midnightLocal = clone $midnightPacific;
        $midnightLocal->setTimezone(new DateTimeZone('Europe/Rome'));
        $countdown = $hours > 0
            ? sprintf('%dh %02dm', $hours, $minutes)
            : sprintf('%dm', $minutes);
        return sprintf(
            'I cap Backblaze si resettano a mezzanotte Pacific Time, tra circa %s (alle %s ora italiana).',
            $countdown,
            $midnightLocal->format('H:i')
        );
    }

    if (!defined('CAP_RESET_TIMEZONE')) {
        define('CAP_RESET_TIMEZONE', 'America/Los_Angeles');
    }

    function capResetInfo() {
        $nextReset = new DateTime('tomorrow midnight', new DateTimeZone(CAP_RESET_TIMEZONE));
        return [
            'cap_reset_at' => $nextReset->getTimestamp(),
            'cap_reset_tz' => CAP_RESET_TIMEZONE,
            'server_now' => time(),
        ];
    }

    function respondCapExceeded($detail = '') {
        if (!headers_sent()) {
            http_response_code(429);
        }

        echo json_encode(array_merge([
            'success' => false,
            'error_code' => 'cap_exceeded',
            'cap_exceeded' => true,
            'error' => 'Limite giornaliero di dati Backblaze raggiunto. ' . formatWaitUntilMidnightPacific(),
            'detail' => (string)$detail,
        ], capResetInfo()), JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    function resolveReaderWithCapFallback(&$provider, &$storageAccountId, &$storagePath, $targetDir, $chatId, $ownerId, StorageManager $storageManager, $logPrefix) {
        $zipUrl = $provider->getDirectReadUrl($storagePath);
        $authHeadersProvider = $provider->getReadAuthHeaderForDirectRead($storagePath);
        $reader = new RemoteZipReader($zipUrl, $authHeadersProvider);

        try {
            $reader->primeFileSize();
            return $reader;
        } catch (Exception $sizeEx) {
            if (!isCapExceededError($sizeEx)) {
                throw $sizeEx;
            }

            error_log("$logPrefix\[$chatId]: cap esaurito su account $storageAccountId, cerco account alternativo");
            $fileSizeEstimate = 0;

            try {
                $dbTmp = Database::getInstance()->getPDO();
                $sizeStmt = $dbTmp->prepare("SELECT size FROM uploaded_files WHERE chat_id = ? AND storage_path = ? ORDER BY id DESC LIMIT 1");
                $sizeStmt->execute([$chatId, $storagePath]);
                $fileSizeEstimate = (int)($sizeStmt->fetchColumn() ?: 0);
            } catch (Exception $ignore) {}

            $altProvider = $storageManager->getAlternativeRemoteReadProvider($storageAccountId, $fileSizeEstimate);

            if (!$altProvider) {
                throw new Exception(
                    'Il cap Backblaze dell\'account corrente e\' esaurito e non e\' disponibile nessun account alternativo con quota sufficiente. ' .
                    'Alza il cap su Backblaze oppure attendi il reset. ' . formatWaitUntilMidnightPacific() .
                    ' Dettaglio originale: ' . $sizeEx->getMessage()
                );
            }

            $newDestPath = 'users/' . $ownerId . '/chats/' . $chatId . '/original.zip';
            $copyResult = advanceCrossAccountCopy($targetDir, $provider, $altProvider, $storagePath, $newDestPath);

            if (!$copyResult['done']) {
                echo json_encode([
                    'success' => true,
                    'chat_id' => $chatId,
                    'needsMoreSteps' => true,
                    'phase' => 'copying_zip',
                    'copied_bytes' => $copyResult['processed_bytes'],
                    'copy_total_bytes' => $copyResult['total_bytes'],
                ]);
                exit;
            }

            $storageAccountId = $altProvider->getAccountId();
            $storagePath = $newDestPath;
            $provider = $altProvider;
            $zipUrl = $provider->getDirectReadUrl($storagePath);
            $authHeadersProvider = $provider->getReadAuthHeaderForDirectRead($storagePath);
            $reader = new RemoteZipReader($zipUrl, $authHeadersProvider);
            $reader->primeFileSize();
            error_log("$logPrefix\[$chatId]: passato ad account alternativo $storageAccountId dopo cap-exceeded");
            return $reader;
        }
    }

    $action = $_GET['action'] ?? '';

    if ($action === 'register') {
        $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
        $result = Auth::register($input['username'] ?? '', $input['email'] ?? '', $input['password'] ?? '');

        if (!$result['success']) {
            http_response_code(400);
            echo json_encode($result);
            exit;
        }

        Auth::setSessionCookie($result['token']);

        if (isset($result['user']['profile_photo'])) {
            $result['user']['profile_photo'] = normalizeMediaUrl($result['user']['profile_photo']);
        }

        echo json_encode(['success' => true, 'user' => $result['user'], 'token' => $result['token']]);
        exit;
    }

    if ($action === 'login') {
        $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
        $result = Auth::login($input['username'] ?? '', $input['password'] ?? '');

        if (!$result['success']) {
            http_response_code(401);
            echo json_encode($result);
            exit;
        }

        Auth::setSessionCookie($result['token']);

        if (isset($result['user']['profile_photo'])) {
            $result['user']['profile_photo'] = normalizeMediaUrl($result['user']['profile_photo']);
        }

        echo json_encode(['success' => true, 'user' => $result['user'], 'token' => $result['token']]);
        exit;
    }

    if ($action === 'logout') {
        Auth::logout();
        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'me') {
        $user = Auth::currentUser();

        if (!$user) {
            http_response_code(401);
            echo json_encode(['success' => false, 'error' => 'Non autenticato']);
            exit;
        }

        if (isset($user['profile_photo'])) {
            $user['profile_photo'] = normalizeMediaUrl($user['profile_photo']);
        }

        echo json_encode(['success' => true, 'user' => $user]);
        exit;
    }

    if ($action === 'rena_id_poll') {
        header_remove('Access-Control-Allow-Origin');
        require_once __DIR__ . '/RenaID.php';
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(RenaID::pollFlow($_GET['flow'] ?? ''));
        exit;
    }

    if ($action === 'rena_id_start' || $action === 'rena_id_callback') {
        header_remove('Access-Control-Allow-Origin');
        require_once __DIR__ . '/RenaID.php';

        if ($action === 'rena_id_start') {
            RenaID::start();
        }

        $renaCfg = require __DIR__ . '/rena_config.php';
        $embed = RenaID::isEmbedFlow();
        $flow = RenaID::flowId();
        $res = RenaID::handleCallback($_GET);
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: no-store');

        if ($flow) {
            try {
                RenaID::storeFlow($flow, $res['success'] ? $res['token'] : null, $res['success'] ? null : $res['code']);
                $ok = $res['success'];
            } catch (Throwable $ex) { error_log('RenaID flow: ' . $ex->getMessage()); $ok = false; }

            header('Content-Type: text/html; charset=utf-8');
            echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Rena ID</title>'
                . '<style>body{font-family:-apple-system,sans-serif;text-align:center;padding:64px 24px;background:#fff;color:#111}@media(prefers-color-scheme:dark){body{background:#000;color:#fff}}</style></head><body>'
                . '<h2>' . ($ok ? 'Accesso completato' : 'Accesso non riuscito') . '</h2>'
                . '<p>' . ($ok ? 'Ti riporto su Revivo...' : 'Chiudi questa schermata e riprova.') . '</p>'
                . ($ok ? '<p><a href="' . htmlspecialchars($renaCfg['app_url'] . '#rena_login=' . $res['token'], ENT_QUOTES) . '">Torna a Revivo</a></p>'
                    . '<script>var u=' . json_encode($renaCfg['app_url'] . '#rena_login=' . $res['token'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';'
                    . 'try{window.close();}catch(e){}'
                    . 'setTimeout(function(){location.replace(u);},250);</script>' : '')
                . '</body></html>';
            exit;
        }

        if ($embed) {
            if ($res['success']) Auth::setSessionCookie($res['token']);
            $payload = $res['success'] ? ['type' => 'rena_login', 'token' => $res['token']]
                : ['type' => 'rena_login', 'error' => $res['code']];
            $o = parse_url($renaCfg['app_url']);
            $origin = $o['scheme'] . '://' . $o['host'] . (isset($o['port']) ? ':' . $o['port'] : '');
            $fallback = $renaCfg['app_url'] . ($res['success'] ? '#rena_login=' . $res['token'] : '#rena_error=' . rawurlencode($res['code']));
            $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
            header('Content-Type: text/html; charset=utf-8');
            header("Content-Security-Policy: frame-ancestors 'self'");
            echo '<!doctype html><meta charset="utf-8"><title>Rena ID</title><script>'
                . 'var d=' . json_encode($payload, $flags) . ';'
                . 'if(window.parent&&window.parent!==window){window.parent.postMessage(d,' . json_encode($origin, $flags) . ');}'
                . 'else{location.replace(' . json_encode($fallback, $flags) . ');}'
                . '</script>';
            exit;
        }

        if ($res['success']) {
            Auth::setSessionCookie($res['token']);
            header('Location: ' . $renaCfg['app_url'] . '#rena_login=' . $res['token']);
        } else {
            header('Location: ' . $renaCfg['app_url'] . '#rena_error=' . rawurlencode($res['code']));
        }

        exit;
    }

    $currentUser = Auth::requireAuth(in_array($action, ['get_media', 'get_media_url'], true));

    if ($action === 'admin_storage_stats') {
        if ((int)($currentUser['id'] ?? 0) !== 1) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Accesso riservato agli amministratori']);
            exit;
        }

        $db = Database::getInstance()->getPDO();
        $db->exec("CREATE TABLE IF NOT EXISTS storage_usage_daily (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            storage_account_id INT NOT NULL,
            snapshot_date DATE NOT NULL,
            provider VARCHAR(50) NOT NULL,
            account_name VARCHAR(100) NOT NULL,
            total_storage BIGINT DEFAULT NULL,
            used_storage BIGINT DEFAULT NULL,
            available_storage BIGINT DEFAULT NULL,
            captured_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_storage_account_day (storage_account_id, snapshot_date),
            KEY idx_snapshot_date (snapshot_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        try {
            if (isset($storageManager) && method_exists($storageManager, 'getAllProvidersStatus')) {
                $storageManager->getAllProvidersStatus();
            }
        } catch (Throwable $quotaError) {
            error_log('admin_storage_stats: aggiornamento quote non riuscito: ' . $quotaError->getMessage());
        }

        $accountsStmt = $db->query("SELECT id, provider, name, enabled, priority, total_storage, used_storage, available_storage, status, last_quota_check
            FROM storage_accounts ORDER BY provider ASC, priority ASC, id ASC");
        $accounts = $accountsStmt->fetchAll(PDO::FETCH_ASSOC);
        $snapshotStmt = $db->prepare("INSERT INTO storage_usage_daily
            (storage_account_id, snapshot_date, provider, account_name, total_storage, used_storage, available_storage)
            VALUES (?, CURDATE(), ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE provider = VALUES(provider), account_name = VALUES(account_name),
            total_storage = VALUES(total_storage), used_storage = VALUES(used_storage),
            available_storage = VALUES(available_storage), captured_at = CURRENT_TIMESTAMP");

        foreach ($accounts as $account) {
            $snapshotStmt->execute([
                (int)$account['id'],
                (string)$account['provider'],
                (string)$account['name'],
                $account['total_storage'] !== null ? (int)$account['total_storage'] : null,
                $account['used_storage'] !== null ? (int)$account['used_storage'] : null,
                $account['available_storage'] !== null ? (int)$account['available_storage'] : null,
            ]);
        }

        $historyStmt = $db->query("SELECT storage_account_id, snapshot_date, provider, account_name,
                total_storage, used_storage, available_storage, captured_at
            FROM storage_usage_daily
            WHERE snapshot_date >= DATE_SUB(CURDATE(), INTERVAL 29 DAY)
            ORDER BY snapshot_date ASC, provider ASC, storage_account_id ASC");
        $history = $historyStmt->fetchAll(PDO::FETCH_ASSOC);
        $uploadsStmt = $db->query("SELECT DATE(created_at) AS day, storage_account_id, provider,
                COUNT(*) AS files_count, COALESCE(SUM(size), 0) AS uploaded_bytes
            FROM uploaded_files
            WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 29 DAY)
              AND upload_status = 'uploaded'
            GROUP BY DATE(created_at), storage_account_id, provider
            ORDER BY day ASC, provider ASC, storage_account_id ASC");
        $dailyUploads = $uploadsStmt->fetchAll(PDO::FETCH_ASSOC);
        $filesStmt = $db->query("SELECT storage_account_id, COUNT(*) AS files_count,
                COALESCE(SUM(size), 0) AS recorded_bytes
            FROM uploaded_files WHERE upload_status = 'uploaded'
            GROUP BY storage_account_id");
        $fileStats = [];

        foreach ($filesStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $fileStats[(int)$row['storage_account_id']] = [
                'files_count' => (int)$row['files_count'],
                'recorded_bytes' => (int)$row['recorded_bytes'],
            ];
        }

        foreach ($accounts as &$account) {
            $accountId = (int)$account['id'];
            $account['id'] = $accountId;
            $account['enabled'] = (bool)$account['enabled'];
            $account['total_storage'] = $account['total_storage'] !== null ? (int)$account['total_storage'] : null;
            $account['used_storage'] = $account['used_storage'] !== null ? (int)$account['used_storage'] : null;
            $account['available_storage'] = $account['available_storage'] !== null ? (int)$account['available_storage'] : null;
            $account['files_count'] = $fileStats[$accountId]['files_count'] ?? 0;
            $account['recorded_bytes'] = $fileStats[$accountId]['recorded_bytes'] ?? 0;
        }

        unset($account);
        echo json_encode([
            'success' => true,
            'generated_at' => date('c'),
            'accounts' => $accounts,
            'history' => $history,
            'daily_uploads' => $dailyUploads,
        ], JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    if ($action === 'update_profile') {
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $db = Database::getInstance()->getPDO();
        $updates = [];
        $params = [];

        if (isset($input['profile_photo'])) {
            $updates[] = 'profile_photo = ?';
            $params[] = $input['profile_photo'];
        }

        if (isset($input['display_name'])) {
            $dn = trim((string)preg_replace('/[\x00-\x1F\x7F]/u', '', (string)$input['display_name']));

            if ($dn === '' || mb_strlen($dn) > 100) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Nome non valido (da 1 a 100 caratteri)']);
                exit;
            }

            $updates[] = 'display_name = ?';
            $params[] = $dn;
        }

        if (!empty($updates)) {
            $params[] = $currentUser['id'];
            $stmt = $db->prepare("UPDATE users SET " . implode(', ', $updates) . " WHERE id = ?");
            $stmt->execute($params);
        }

        $stmt = $db->prepare("SELECT id, username, display_name, email, profile_photo FROM users WHERE id = ?");
        $stmt->execute([$currentUser['id']]);
        $updatedUser = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($updatedUser && isset($updatedUser['profile_photo'])) {
            $updatedUser['profile_photo'] = normalizeMediaUrl($updatedUser['profile_photo']);
        }

        echo json_encode(['success' => true, 'user' => $updatedUser]);
        exit;
    }

    function atomicWriteJson($path, $data) {
        $dir = dirname($path);
        $tmpPath = $dir . '/.' . basename($path) . '.tmp' . uniqid();
        $json = json_encode($data, JSON_PRETTY_PRINT);
        $written = file_put_contents($tmpPath, $json, LOCK_EX);

        if ($written === false) {
            @unlink($tmpPath);
            return false;
        }

        if (!rename($tmpPath, $path)) {
            @unlink($tmpPath);
            return false;
        }

        return true;
    }

    function chatTranscriptsPath($chatDir) {
        return $chatDir . '/transcripts.json';
    }

    function loadChatTranscripts($chatDir) {
        $path = chatTranscriptsPath($chatDir);

        if (!is_file($path)) {
            return [];
        }

        $data = json_decode((string)@file_get_contents($path), true);

        if (!is_array($data) || !isset($data['items']) || !is_array($data['items'])) {
            return [];
        }

        return $data['items'];
    }

    function loadChatTranscriptTexts($chatDir) {
        $out = [];

        foreach (loadChatTranscripts($chatDir) as $id => $item) {
            $text = is_array($item) ? (string)($item['text'] ?? '') : '';

            if ($text !== '') {
                $out[(string)$id] = $text;
            }
        }

        return $out;
    }

    function saveChatTranscript($chatDir, $messageId, $text, $lang) {
        $lock = @fopen($chatDir . '/.transcripts.lock', 'c');

        if (!$lock) {
            return false;
        }

        if (!flock($lock, LOCK_EX)) {
            fclose($lock);
            return false;
        }

        $items = loadChatTranscripts($chatDir);
        $items[$messageId] = ['text' => $text, 'lang' => $lang, 'at' => gmdate('c')];
        $ok = atomicWriteJson(chatTranscriptsPath($chatDir), ['version' => 1, 'items' => (object)$items]);
        flock($lock, LOCK_UN);
        fclose($lock);
        return $ok;
    }

    function chunkedFormatExists($chatDir) {
        return file_exists($chatDir . '/chat_meta.json')
            && file_exists($chatDir . '/messages.ndjson')
            && file_exists($chatDir . '/messages.idx');
    }

    function migrateToChunkedFormat($chatDir) {
        if (chunkedFormatExists($chatDir)) {
            return;
        }

        $legacyFile = $chatDir . '/messages.json';

        if (!file_exists($legacyFile)) {
            throw new Exception('Nessun dato chat da migrare in ' . $chatDir);
        }

        $data = json_decode(file_get_contents($legacyFile), true);

        if (!$data) {
            throw new Exception('messages.json corrotto o illeggibile in ' . $chatDir);
        }

        $messages = $data['messages'] ?? [];
        $ndjsonPath = $chatDir . '/.messages.ndjson.building';
        $idxPath = $chatDir . '/.messages.idx.building';
        $fh = fopen($ndjsonPath, 'wb');
        $idxFh = fopen($idxPath, 'wb');

        if (!$fh || !$idxFh) {
            throw new Exception('Impossibile creare i file per la migrazione in ' . $chatDir);
        }

        $offset = 0;

        foreach ($messages as $msg) {
            fwrite($idxFh, pack('J', $offset));
            $line = json_encode($msg) . "\n";
            fwrite($fh, $line);
            $offset += strlen($line);
        }

        fclose($fh);
        fclose($idxFh);
        $meta = $data;
        unset($meta['messages']);
        $meta['messageCount'] = count($messages);
        atomicWriteJson($chatDir . '/.chat_meta.json.building', $meta);
        rename($chatDir . '/.chat_meta.json.building', $chatDir . '/chat_meta.json');
        rename($ndjsonPath, $chatDir . '/messages.ndjson');
        rename($idxPath, $chatDir . '/messages.idx');
    }

    function getChatMeta($chatDir) {
        if (!chunkedFormatExists($chatDir)) {
            migrateToChunkedFormat($chatDir);
        }

        $meta = json_decode(file_get_contents($chatDir . '/chat_meta.json'), true);

        if (!$meta) {
            throw new Exception('chat_meta.json corrotto o illeggibile in ' . $chatDir);
        }

        return $meta;
    }

    function getMessageCount($chatDir) {
        $idxPath = $chatDir . '/messages.idx';

        if (!file_exists($idxPath)) {
            return 0;
        }

        return (int)(filesize($idxPath) / 8);
    }

    function readMessagesRange($chatDir, $startIndex, $count) {
        $total = getMessageCount($chatDir);
        $startIndex = max(0, min($startIndex, $total));
        $endIndex = max(0, min($startIndex + $count, $total));

        if ($endIndex <= $startIndex) {
            return [];
        }

        $idxFh = fopen($chatDir . '/messages.idx', 'rb');
        fseek($idxFh, $startIndex * 8);
        $rawOffsetsLength = ($endIndex - $startIndex) * 8;
        $rawOffsets = ($rawOffsetsLength > 0) ? fread($idxFh, $rawOffsetsLength) : '';
        $startByteOffset = null;
        $offsets = [];

        for ($i = 0; $i < strlen($rawOffsets); $i += 8) {
            $unpacked = unpack('J', substr($rawOffsets, $i, 8));
            $offsets[] = $unpacked[1];
        }

        if ($endIndex < $total) {
            $nextOffsetRaw = fread($idxFh, 8);
            $nextOffset = unpack('J', $nextOffsetRaw)[1];
        } else {
            $nextOffset = filesize($chatDir . '/messages.ndjson');
        }

        fclose($idxFh);
        $ndjsonFh = fopen($chatDir . '/messages.ndjson', 'rb');
        fseek($ndjsonFh, $offsets[0]);
        $blockLength = $nextOffset - $offsets[0];
        $rawLines = ($blockLength > 0) ? fread($ndjsonFh, $blockLength) : '';
        fclose($ndjsonFh);
        $lines = explode("\n", rtrim($rawLines, "\n"));
        $messages = [];

        foreach ($lines as $line) {
            if ($line === '') continue;
            $decoded = json_decode($line, true);

            if ($decoded !== null) {
                $messages[] = $decoded;
            }
        }

        return $messages;
    }

    function updateMessageAtIndex($chatDir, $targetIndex, $updaterCallback) {
        $total = getMessageCount($chatDir);

        if ($targetIndex < 0 || $targetIndex >= $total) {
            throw new Exception('Indice messaggio fuori range.');
        }

        $ndjsonPath = $chatDir . '/messages.ndjson';
        $tmpNdjsonPath = $chatDir . '/.messages.ndjson.update';
        $tmpIdxPath = $chatDir . '/.messages.idx.update';
        $inFh = fopen($ndjsonPath, 'rb');
        $outFh = fopen($tmpNdjsonPath, 'wb');
        $idxFh = fopen($tmpIdxPath, 'wb');
        $offset = 0;
        $index = 0;
        $updatedMessage = null;

        while (($line = fgets($inFh)) !== false) {
            $trimmed = rtrim($line, "\n");

            if ($index === $targetIndex && $trimmed !== '') {
                $msg = json_decode($trimmed, true);

                if ($msg === null) {
                    throw new Exception('Messaggio corrotto a indice ' . $targetIndex);
                }

                $msg = $updaterCallback($msg);
                $updatedMessage = $msg;
                $trimmed = json_encode($msg);
            }

            fwrite($idxFh, pack('J', $offset));
            $outLine = $trimmed . "\n";
            fwrite($outFh, $outLine);
            $offset += strlen($outLine);
            $index++;
        }

        fclose($inFh);
        fclose($outFh);
        fclose($idxFh);

        if ($updatedMessage === null) {
            @unlink($tmpNdjsonPath);
            @unlink($tmpIdxPath);
            throw new Exception('Messaggio a indice ' . $targetIndex . ' non trovato durante l\'aggiornamento.');
        }

        rename($tmpNdjsonPath, $ndjsonPath);
        rename($tmpIdxPath, $chatDir . '/messages.idx');
        return $updatedMessage;
    }

    function updateStarredForMessage($chatDir, $message) {
        $starredPath = $chatDir . '/starred.json';
        $starred = [];

        if (file_exists($starredPath)) {
            $decoded = json_decode(file_get_contents($starredPath), true);

            if (is_array($decoded)) $starred = $decoded;
        }

        $starred = array_values(array_filter($starred, function ($m) use ($message) {
            return ($m['id'] ?? null) !== ($message['id'] ?? null);
        }));

        if (!empty($message['isFavorite'])) {
            $starred[] = $message;
        }

        if (empty($starred)) {
            @unlink($starredPath);
        } else {
            atomicWriteJson($starredPath, $starred);
        }
    }

    function safeLowercase($str) {
        return function_exists('mb_strtolower') ? mb_strtolower($str) : strtolower($str);
    }

    function safeStripos($haystack, $needle) {
        return function_exists('mb_stripos') ? mb_stripos($haystack, $needle) : stripos($haystack, $needle);
    }

    function searchMessagesInChat($chatDir, $query, $maxResults = 200) {
        if (!chunkedFormatExists($chatDir)) {
            migrateToChunkedFormat($chatDir);
        }

        $ndjsonPath = $chatDir . '/messages.ndjson';

        if (!file_exists($ndjsonPath)) {
            return [];
        }

        $results = [];
        $index = 0;
        $needle = safeLowercase($query);
        $trTexts = loadChatTranscriptTexts($chatDir);
        $fh = fopen($ndjsonPath, 'rb');

        while (($line = fgets($fh)) !== false) {
            $line = rtrim($line, "\n");

            if ($line !== '') {
                $decoded = json_decode($line, true);

                if ($decoded && ((isset($decoded['text']) && safeStripos($decoded['text'], $needle) !== false) || (($decoded['mediaType'] ?? '') === 'audio' && isset($decoded['id']) && isset($trTexts[$decoded['id']]) && safeStripos($trTexts[$decoded['id']], $needle) !== false))) {
                    $decoded['_index'] = $index;
                    $results[] = $decoded;

                    if (count($results) >= $maxResults) {
                        break;
                    }
                }
            }

            $index++;
        }

        fclose($fh);
        return $results;
    }

    function findChatMediaMessages($chatDir, $offset = null, $limit = null) {
        if (!chunkedFormatExists($chatDir)) {
            migrateToChunkedFormat($chatDir);
        }

        $ndjsonPath = $chatDir . '/messages.ndjson';

        if (!file_exists($ndjsonPath)) {
            return ['items' => [], 'total' => 0, 'hasMore' => false];
        }

        $mediaTypes = ['image', 'gif', 'video'];
        $all = [];
        $index = 0;
        $fh = fopen($ndjsonPath, 'rb');

        while (($line = fgets($fh)) !== false) {
            $line = rtrim($line, "\n");

            if ($line !== '') {
                $decoded = json_decode($line, true);

                if ($decoded
                    && !empty($decoded['mediaUrl'])
                    && in_array(($decoded['mediaType'] ?? ''), $mediaTypes, true)
                    && empty($decoded['isDeleted'])
                ) {
                    $decoded['_index'] = $index;
                    $all[] = $decoded;
                }
            }

            $index++;
        }

        fclose($fh);
        $all = array_reverse($all);
        $total = count($all);

        if ($limit === null) {
            return ['items' => $all, 'total' => $total, 'hasMore' => false];
        }

        $offset = max(0, (int)$offset);
        $limit = max(1, (int)$limit);
        $slice = array_slice($all, $offset, $limit);
        $hasMore = ($offset + $limit) < $total;
        return ['items' => $slice, 'total' => $total, 'hasMore' => $hasMore];
    }

    function appendMessagesToChunkedChat($chatDir, $newMessages) {
        if (!chunkedFormatExists($chatDir)) {
            migrateToChunkedFormat($chatDir);
        }

        $ndjsonPath = $chatDir . '/messages.ndjson';
        $idxPath = $chatDir . '/messages.idx';
        $offset = filesize($ndjsonPath);
        $fh = fopen($ndjsonPath, 'ab');
        $idxFh = fopen($idxPath, 'ab');

        foreach ($newMessages as $msg) {
            fwrite($idxFh, pack('J', $offset));
            $line = json_encode($msg) . "\n";
            fwrite($fh, $line);
            $offset += strlen($line);
        }

        fclose($fh);
        fclose($idxFh);
    }

    function replaceMessagesInChunkedChat($chatDir, $allMessages) {
        $ndjsonPath = $chatDir . '/.messages.ndjson.building';
        $idxPath = $chatDir . '/.messages.idx.building';
        $fh = fopen($ndjsonPath, 'wb');
        $idxFh = fopen($idxPath, 'wb');
        $offset = 0;

        foreach ($allMessages as $msg) {
            fwrite($idxFh, pack('J', $offset));
            $line = json_encode($msg) . "\n";
            fwrite($fh, $line);
            $offset += strlen($line);
        }

        fclose($fh);
        fclose($idxFh);
        rename($ndjsonPath, $chatDir . '/messages.ndjson');
        rename($idxPath, $chatDir . '/messages.idx');
    }

    function advanceCrossAccountCopy($targetDir, $sourceProvider, $destProvider, $sourcePath, $destPath) {
        $statePath = $targetDir . '/cross_account_copy.json';
        $CHUNK_SIZE = 50 * 1024 * 1024;

        if (!file_exists($statePath)) {
            $sourceUrl = $sourceProvider->getDirectReadUrl($sourcePath);
            $authHeadersProvider = $sourceProvider->getReadAuthHeaderForDirectRead($sourcePath);
            $reader = new RemoteZipReader($sourceUrl, $authHeadersProvider);
            $fileSize = $reader->primeFileSize();
            $uploadId = $destProvider->initiateMultipartUpload($destPath);
            $state = [
                'source_account_id' => $sourceProvider->getAccountId(),
                'dest_account_id' => $destProvider->getAccountId(),
                'source_path' => $sourcePath,
                'dest_path' => $destPath,
                'upload_id' => $uploadId,
                'file_size' => $fileSize,
                'chunk_size' => $CHUNK_SIZE,
                'next_offset' => 0,
                'part_number' => 1,
                'parts' => [],
            ];
            atomicWriteJson($statePath, $state);
        } else {
            $state = json_decode(file_get_contents($statePath), true);

            if (!$state) {
                throw new Exception('Stato della copia cross-account corrotto o illeggibile.');
            }
        }

        if ($state['next_offset'] >= $state['file_size']) {
            $result = $destProvider->completeMultipartUpload($state['dest_path'], $state['upload_id'], $state['parts']);
            @unlink($statePath);
            return ['done' => true, 'file_id' => $result['file_id'] ?? $state['dest_path']];
        }

        $sourceUrl = $sourceProvider->getDirectReadUrl($state['source_path']);
        $authHeadersProvider = $sourceProvider->getReadAuthHeaderForDirectRead($state['source_path']);
        $reader = new RemoteZipReader($sourceUrl, $authHeadersProvider);
        $offset = $state['next_offset'];
        $length = min($state['chunk_size'], $state['file_size'] - $offset);

        try {
            $data = $reader->readRangePublic($offset, $length);
        } catch (Exception $e) {
            throw $e;
        }

        $etag = $destProvider->uploadPartWithRetryPublic($state['dest_path'], $state['upload_id'], $state['part_number'], $data);
        $state['parts'][] = ['PartNumber' => $state['part_number'], 'ETag' => $etag];
        $state['part_number']++;
        $state['next_offset'] = $offset + $length;
        atomicWriteJson($statePath, $state);
        return [
            'done' => false,
            'processed_bytes' => $state['next_offset'],
            'total_bytes' => $state['file_size'],
        ];
    }

    function mimeTypeForExtension($ext) {
        $map = [
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'heic' => 'image/heic',
            'heif' => 'image/heif',
            'mp4' => 'video/mp4',
            'mov' => 'video/quicktime',
            '3gp' => 'video/3gpp',
            'mp3' => 'audio/mpeg',
            'ogg' => 'audio/ogg',
            'opus' => 'audio/ogg',
            'aac' => 'audio/aac',
            'wav' => 'audio/wav',
            'm4a' => 'audio/mp4',
            'pdf' => 'application/pdf',
            'doc' => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xls' => 'application/vnd.ms-excel',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'ppt' => 'application/vnd.ms-powerpoint',
            'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'zip' => 'application/zip',
            'apk' => 'application/vnd.android.package-archive',
            'txt' => 'text/plain',
        ];
        return $map[strtolower($ext)] ?? null;
    }

    function serveFileWithRangeSupport($filePath, $extraHeaders = [], $fileNameHint = null) {
        $fileSize = filesize($filePath);
        $mimeType = null;

        if ($fileNameHint) {
            $mimeType = mimeTypeForExtension(pathinfo($fileNameHint, PATHINFO_EXTENSION));
        }

        if (!$mimeType) {
            $mimeType = mime_content_type($filePath) ?: 'application/octet-stream';
        }

        header('Accept-Ranges: bytes');
        header('Content-Type: ' . $mimeType);

        foreach ($extraHeaders as $h) {
            header($h);
        }

        $start = 0;
        $end = $fileSize - 1;
        $isPartial = false;

        if (!empty($_SERVER['HTTP_RANGE'])) {
            if (preg_match('/^bytes=(\d*)-(\d*)$/', trim($_SERVER['HTTP_RANGE']), $m)) {
                $reqStart = $m[1];
                $reqEnd = $m[2];

                if ($reqStart === '' && $reqEnd !== '') {
                    $suffixLength = (int)$reqEnd;
                    $start = max(0, $fileSize - $suffixLength);
                    $end = $fileSize - 1;
                } else {
                    $start = (int)$reqStart;
                    $end = ($reqEnd !== '') ? (int)$reqEnd : ($fileSize - 1);
                }

                if ($start > $end || $start >= $fileSize) {
                    http_response_code(416);
                    header('Content-Range: bytes */' . $fileSize);
                    exit;
                }

                $end = min($end, $fileSize - 1);
                $isPartial = true;
            }
        }

        $length = $end - $start + 1;

        if ($isPartial) {
            http_response_code(206);
            header("Content-Range: bytes $start-$end/$fileSize");
        } else {
            http_response_code(200);
        }

        header('Content-Length: ' . $length);
        $fp = fopen($filePath, 'rb');

        if (!$fp) {
            http_response_code(500);
            exit;
        }

        if ($start > 0) {
            fseek($fp, $start);
        }

        $bufferSize = 1024 * 1024;
        $remaining = $length;

        while ($remaining > 0 && !feof($fp)) {
            $readSize = min($bufferSize, $remaining);
            $chunk = fread($fp, $readSize);

            if ($chunk === false || $chunk === '') {
                break;
            }

            echo $chunk;
            flush();
            $remaining -= strlen($chunk);
        }

        fclose($fp);
    }

    function getChatDir($baseDir, $userId, $chatId, $createIfMissing = false) {
        $newDir = $baseDir . '/' . $userId . '/' . $chatId;

        if (is_dir($newDir)) {
            return $newDir;
        }

        $legacyDir = $baseDir . '/' . $chatId;

        if (is_dir($legacyDir)) {
            return $legacyDir;
        }

        if ($createIfMissing) {
            $userDir = $baseDir . '/' . $userId;

            if (!is_dir($userDir)) {
                mkdir($userDir, 0777, true);
            }

            mkdir($newDir, 0777, true);
            return $newDir;
        }

        return $newDir;
    }

    function findAllChatDirs($baseDir) {
        $result = [];
        $topLevel = glob($baseDir . '/*', GLOB_ONLYDIR);

        foreach ($topLevel as $entry) {
            $entryName = basename($entry);

            if (is_dir($entry . '') && file_exists($entry . '/messages.json')) {
                $result[] = $entry;
                continue;
            }

            $isUserDir = preg_match('/^\d+$/', $entryName) || !file_exists($entry . '/media_job.json');
            $subDirs = glob($entry . '/*', GLOB_ONLYDIR);

            foreach ($subDirs as $subDir) {
                $result[] = $subDir;
            }

            if (empty($subDirs) && (file_exists($entry . '/messages.json') || file_exists($entry . '/media_job.json') || file_exists($entry . '/extraction_prep.json'))) {
                if (!in_array($entry, $result, true)) {
                    $result[] = $entry;
                }
            }
        }

        return $result;
    }

    function sanitizeId($id) {
        $id = basename((string)$id);
        return $id;
    }

    function persistParticipantPhotos($fpDir, $photos) {
        $out = [];

        if (!is_array($photos)) return $out;

        foreach (array_slice($photos, 0, 300, true) as $name => $val) {
            $name = trim((string)$name);

            if ($name === '' || !is_string($val) || $val === '') continue;

            if (strpos($val, 'data:image/') === 0) {
                if (!preg_match('#^data:image/(jpeg|png|webp);base64,(.+)$#s', $val, $m)) continue;
                $bin = base64_decode($m[2], true);

                if ($bin === false || strlen($bin) > 400 * 1024) continue;
                $file = 'participant_' . md5($bin) . '.' . ($m[1] === 'jpeg' ? 'jpg' : $m[1]);

                if (!file_exists($fpDir . '/' . $file)) file_put_contents($fpDir . '/' . $file, $bin);
                $out[$name] = 'fp/' . $file;
            } elseif (preg_match('#^(fp/|https?://)#', $val)) {
                $out[$name] = $val;
            }
        }

        return $out;
    }

    function applyGroupFields(&$target, $input, $fpDir) {
        if (array_key_exists('isGroup', $input) && $input['isGroup'] === false) $target['isGroup'] = false;
        elseif (!empty($input['isGroup'])) $target['isGroup'] = true;

        if (isset($input['senders']) && is_array($input['senders'])) {
            $clean = [];

            foreach ($input['senders'] as $s) {
                $s = trim((string)$s);

                if ($s !== '' && strlen($s) <= 80 && !isNonMemberSenderName($s) && !in_array($s, $clean, true)) $clean[] = $s;
            }

            $target['senders'] = array_slice($clean, 0, 300);
        }

        if (isset($input['participantPhotos']) && is_array($input['participantPhotos'])) {
            $target['participantPhotos'] = array_merge(
                $target['participantPhotos'] ?? [],
                persistParticipantPhotos($fpDir, $input['participantPhotos'])
            );
        }
    }

    function senderStatsFromCounts($counts) {
        $msgs = [];

        foreach (array_keys($counts) as $s) $msgs[] = ['sender' => (string)$s];
        $senders = extractSenders($msgs);
        $active = 0;

        foreach ($senders as $s) {
            if (($counts[$s] ?? 0) >= 2) $active++;
        }

        return ['senders' => $senders, 'active' => $active];
    }

    function mergeLeftManual($meta) {
        $base = array_values((array)($meta['leftMembers'] ?? []));
        $manual = array_values(array_filter((array)($meta['leftManual'] ?? []), 'is_string'));

        if (!$manual) return $base;
        $seen = [];
        $out = [];

        foreach (array_merge($base, $manual) as $n) {
            $k = waNormName($n);

            if ($k === '' || isset($seen[$k])) continue;
            $seen[$k] = true;
            $out[] = $n;
        }

        return $out;
    }

    function ensureChatSenderStats($chatDir, &$meta) {
        if (isset($meta['senders']) && isset($meta['activeSenders'])) {
            if (!isset($meta['leftMembers']) || (int)($meta['leftScan'] ?? 0) < 4) {
                $meta['leftMembers'] = computeLeftMembers($chatDir);
                $meta['leftScan'] = 4;
                atomicWriteJson($chatDir . '/chat_meta.json', $meta);
            }

            return ['senders' => filterMemberSenders($meta['senders']), 'active' => (int)$meta['activeSenders'], 'left' => mergeLeftManual($meta)];
        }

        $counts = [];
        $fh = @fopen($chatDir . '/messages.ndjson', 'rb');

        if (!$fh) return ['senders' => filterMemberSenders($meta['senders'] ?? []), 'active' => null];

        while (($line = fgets($fh)) !== false) {
            $d = json_decode(rtrim($line, "\n"), true);

            if ($d && !empty($d['sender'])) {
                $k = trim((string)$d['sender']);
                $counts[$k] = ($counts[$k] ?? 0) + 1;
            }
        }

        fclose($fh);
        $st = senderStatsFromCounts($counts);

        if (!isset($meta['senders'])) $meta['senders'] = $st['senders'];
        $meta['activeSenders'] = $st['active'];
        $meta['leftMembers'] = computeLeftMembers($chatDir);
        $meta['leftScan'] = 4;
        atomicWriteJson($chatDir . '/chat_meta.json', $meta);
        return ['senders' => filterMemberSenders($meta['senders']), 'active' => $st['active'], 'left' => mergeLeftManual($meta)];
    }

    function normalizePhotoMap($map) {
        if (!is_array($map) || !$map) return (object)[];

        foreach ($map as $k => $v) $map[$k] = normalizeMediaUrl($v);
        return $map;
    }

    function generateUniqueChatId($userDir, $safeName) {
        do {
            $rand = random_int(100000, 999999);
            $id = $safeName . '_' . $rand;
        } while (file_exists($userDir . '/' . $id));

        return $id;
    }

    function generateUniqueFpName($fpDir, $safeName, $ext) {
        do {
            $rand = random_int(100000, 999999);
            $name = $safeName . '_' . $rand . '.' . $ext;
        } while (file_exists($fpDir . '/' . $name));

        return $name;
    }

    function safeBaseName($originalName) {
        $safe = preg_replace('/[^a-zA-Z0-9\-_]/', '_', $originalName);
        $safe = trim($safe, '_');

        if ($safe === '') $safe = 'file';
        return $safe;
    }

    function deleteDirRecursive($dir) {
        if (!file_exists($dir)) return;
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($files as $file) {
            if ($file->isDir()) {
                rmdir($file->getRealPath());
            } else {
                unlink($file->getRealPath());
            }
        }

        rmdir($dir);
    }

    function findTxtFile($dir) {
        $iter = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($iter as $file) {
            if ($file->isFile() && strtolower($file->getExtension()) === 'txt') {
                return $file->getPathname();
            }
        }

        return null;
    }

    function isEncryptionNoticeLine($text) {
        static $pattern = null;

        if ($pattern === null) {
            $needles = [
                'Messages and calls are end-to-end encrypted',
                'Messages you send to this chat and calls are now secured with end-to-end encryption',
                'I messaggi e le chiamate sono crittografati end-to-end',
                'I messaggi che invii in questa chat e le chiamate sono ora protetti',
                'Los mensajes y las llamadas están cifrados de extremo a extremo',
                'Los mensajes que envíes a este chat ahora están protegidos con cifrado de extremo a extremo',
                'As mensagens e as chamadas são protegidas com a criptografia de ponta a ponta',
                'As mensagens que você enviar para esta conversa e as chamadas agora estão protegidas com a criptografia de ponta a ponta',
                'Les messages et les appels sont chiffrés de bout en bout',
                'Les messages que vous envoyez dans cette discussion et les appels sont désormais protégés par le chiffrement de bout en bout',
                'Nachrichten und Anrufe sind Ende-zu-Ende-verschlüsselt',
                'Mesajlar ve aramalar uçtan uca şifrelidir',
                'Berichten en gesprekken zijn end-to-end versleuteld',
                'Meta può leggere solo i messaggi condivisi',
                'Meta can only read messages shared with',
            ];
            $escaped = array_map(function ($n) {
                return preg_quote($n, '/');
            }, $needles);

            $pattern = '/' . implode('|', $escaped) . '/iu';
        }

        return preg_match($pattern, $text) === 1;
    }

    function waStripInvisible($s) {
        $r = preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}]/u', '', (string)$s);
        return trim($r === null ? (string)$s : $r);
    }

    function isSystemEventText($text) {
        static $pattern = null;

        if ($pattern === null) {
            $parts = [
                '\b(?:ha|hai|ti ha|ci ha|vi ha|l.ha) (?:aggiunto|aggiunta|rimosso|rimossa)(?!\pL)',
                '(?:📅|🗓)',
                '\b(?:ha|hai) fissato(?!\pL)',
                '\b(?:ha|hai) (?:cambiato|modificato|eliminato|aggiornato) (?:la descrizione|l.oggetto|l.immagine|l.icona|le impostazioni|il nome|il numero|il codice|le informazioni)',
                '\b(?:ha|hai) cambiato (?:il suo |il )?numero(?!\pL)',
                '\bmessaggi (?:effimeri|temporanei)(?!\pL)',
                '\b(?:ha|hai) usato il link(?!\pL)',
                '\bsi è unit[oa](?!\pL)',
                '\bora fa parte(?!\pL)',
                '\bora sei (?:un |una )?amministrator[ei](?!\pL)',
                '\bti ha reso (?:un |una )?amministrator[ei](?!\pL)',
                '\bnon (?:è|sei) più (?:un |una )?amministrator[ei](?!\pL)',
                '\b(?:ha|hai) (?:abbandonato|lasciato)(?!\pL)',
                '\bè uscit[oa](?: dal gruppo)?$',
                '\b(?:you.re|you are|is) no longer an admin(?!\pL)',
                '\b(?:left the group|was removed|has left)$',
                '\bno longer an admin(?!\pL)',
                '\b(?:abandonó|ya no eres|ya no es) (?:el grupo|admin)',
                '\bfue eliminad[oa](?!\pL)',
                '\b(?:deixou o grupo|não é mais admin|você não é mais)',
                '\ba quitté le groupe(?!\pL)',
                '\b(?:a retiré|a été retiré|n.êtes plus administrateur|n.est plus administrateur)',
                '\b(?:hat die Gruppe verlassen|wurde entfernt|hat .+ entfernt|ist kein Admin mehr|bist kein Admin mehr)',
                '\b(?:gruptan ayrıldı|gruptan çıkarıldı|artık yönetici değil)',
                '\b(?:heeft de groep verlaten|is verwijderd|is geen beheerder meer)',
                '(?:^|\s)è ora (?:un |una )?amministrator[ei](?!\pL)',
                '\b(?:ha|hai) lasciato il gruppo(?!\pL)',
                '\b(?:ha|hai) creato (?:il gruppo|la community|questo gruppo)(?!\pL)',
                '(?:^|\s)è stat[oa] (?:rimoss[oa]|aggiunt[oa])(?!\pL)',
                '\bevento\b.*\baggiornato(?!\pL)',
                '\b(?:ha|hai) (?:creato|annullato|aggiornato) l.evento(?!\pL)',
                '\bil codice di sicurezza(?!\pL)',
                '\bha richiesto di unirsi(?!\pL)',
                '^(?:you|.+?) (?:added|removed) \S',
                '\bpinned a message(?!\pL)',
                '\b(?:you.re|you are|is) now an admin',
                '\bjoined using(?!\pL)',
                '\b(?:changed|deleted) (?:the|this) group.?s? (?:description|subject|icon|settings|name)(?!\pL)',
                '\bchanged (?:their|the) (?:phone )?number(?!\pL)',
                '\bturned (?:on|off) disappearing messages(?!\pL)',
                '\bdisappearing messages(?!\pL)',
                '^.+ left$',
                '\bis now part of(?!\pL)',
                '\bevent\b.*\bupdated(?!\pL)',
                '\bupdated the event(?!\pL)',
                '\bcreated (?:group|this group)(?!\pL)',
                '\bsecurity code(?!\pL)',
                '\b(?:añadió|se unió|salió)(?!\pL)',
                '\beliminó a \S',
                '\b(?:adicionou|removeu|saiu)(?!\pL)',
                '\bfijó un mensaje(?!\pL)',
                '\bfixou uma mensagem(?!\pL)',
                '\bahora eres admin',
                '\bagora você é admin',
                '\b(?:cambió|alterou) (?:la descripción|el asunto|el ícono|a descrição|o assunto|o ícone)',
                '\bmensajes temporales(?!\pL)',
                '\bmensagens temporárias(?!\pL)',
            ];
            $pattern = '~(?:' . implode('|', $parts) . ')~iu';
        }

        $t = trim(str_replace('*', '', waStripInvisible($text)));

        if ($t === '' || mb_strlen($t) > 300) return false;
        return preg_match($pattern, $t) === 1;
    }

    function waNormName($n) {
        $n = waStripInvisible($n);
        $n = preg_replace('/[\p{Z}\s]+/u', ' ', $n);
        $n = preg_replace('/^[~\s]+/u', '', (string)$n);
        $n = rtrim((string)$n, " .,:;");
        return mb_strtolower(trim((string)$n));
    }

    function waLeaveActions($text) {
        static $leave = null, $remove = null, $add = null;

        if ($leave === null) {
            $tail = '(?:\s+(?:dal|del|dalla|il|la|from|the|de|do|da|du|der|aus|in)\b.*)?';
            $leave = [
                '~^(.+?) (?:ha (?:abbandonato|lasciato)|è uscit[oa])' . $tail . '$~iu',
                '~^(.+?) (?:left|has left)' . $tail . '$~iu',
                '~^(.+?) (?:salió|abandonó)' . $tail . '$~iu',
                '~^(.+?) (?:saiu|deixou)' . $tail . '$~iu',
                '~^(.+?) a quitté' . $tail . '$~iu',
                '~^(.+?) hat die Gruppe verlassen$~iu',
                '~^(.+?) (?:gruptan ayrıldı|ayrıldı)$~iu',
                '~^(.+?) heeft de groep verlaten$~iu',
                '~^(.+?) (?:è stat[oa] rimoss[oa]|was removed|fue eliminad[oa]|foi removid[oa]|a été retiré(?:e)?|wurde entfernt|gruptan çıkarıldı|is verwijderd)' . $tail . '$~iu',
            ];
            $remove = [
                '~^.+? (?:ha rimosso|removed|eliminó a|removeu|a retiré) (.+?)(?:\s+(?:dal gruppo|from the group|del grupo|do grupo|du groupe))?$~iu',
                '~^(?:Hai rimosso|You removed|Eliminaste a|Você removeu|Vous avez retiré) (.+?)(?:\s+(?:dal gruppo|from the group|del grupo|do grupo|du groupe))?$~iu',
                '~^.+? hat (.+?) entfernt$~iu',
                '~^Du hast (.+?) entfernt$~iu',
            ];
            $add = [
                '~^.+? (?:ha aggiunto|hai aggiunto|added|añadió a|adicionou|a ajouté) (.+?)$~iu',
                '~^.+? hat (.+?) hinzugefügt$~iu',
                '~^(.+?) (?:ha usato il link.*|si è unit[oa].*|joined.*|se unió.*|entrou.*|a rejoint.*|ist beigetreten.*|ora fa parte.*|is now part of.*)$~iu',
            ];
        }

        $t = trim(str_replace('*', '', waStripInvisible($text)));
        $t = trim((string)preg_replace('/[\p{Z}\s]+/u', ' ', $t));
        $t = rtrim($t, ' .!');
        $res = ['left' => [], 'back' => []];

        if ($t === '' || mb_strlen($t) > 300) return $res;
        $isMe = '~^(?:tu|you|te|vous|du|sen|jij)$~iu';

        foreach ($leave as $re) {
            if (preg_match($re, $t, $m)) { $res['left'][] = trim($m[1]); return $res; }
        }

        foreach ($remove as $re) {
            if (preg_match($re, $t, $m)) {
                foreach (preg_split('~\s*(?:,| e | and | y | et | und |, e )\s*~iu', trim($m[1])) as $n) {
                    $n = trim($n); if ($n !== '' && !preg_match($isMe, $n)) $res['left'][] = $n;
                }

                return $res;
            }
        }

        foreach ($add as $re) {
            if (preg_match($re, $t, $m)) {
                foreach (preg_split('~\s*(?:,| e | and | y | et | und |, e )\s*~iu', trim($m[1])) as $n) {
                    $n = trim($n); if ($n !== '') $res['back'][] = $n;
                }

                return $res;
            }
        }

        return $res;
    }

    function waApplyLeftScan(&$left, $msg) {
        static $sysSender = [];
        $sender = trim((string)($msg['sender'] ?? ''));
        $text = (string)($msg['text'] ?? '');
        $isSys = !empty($msg['isSystem']);
        $senderIsEvent = false;

        if ($sender !== '') {
            if (!isset($sysSender[$sender])) {
                if (count($sysSender) > 5000) $sysSender = [];
                $sysSender[$sender] = isSystemEventText($sender);
            }

            $senderIsEvent = $sysSender[$sender];
        }

        $apply = function ($c) use (&$left) {
            $r = waLeaveActions($c);

            foreach ($r['left'] as $n) { $k = waNormName($n); if ($k !== '') $left[$k] = trim($n); }
            foreach ($r['back'] as $n) unset($left[waNormName($n)]);
        };

        if ($senderIsEvent) $apply($sender);

        if ($isSys || $sender === '') {
            if ($text !== '' && strlen($text) <= 600 && ($isSys || isSystemEventText($text))) $apply($text);
        } elseif (!$senderIsEvent) {
            unset($left[waNormName($sender)]);
        }

        if ($text !== '' && strpos($text, "\n") !== false && preg_match('~\d{1,2}[/.\-]\d{1,2}[/.\-]\d{2,4},?\s+\d{1,2}[:.]\d{2}~', $text)) {
            $tsRe = waEventTsRegex();

            foreach (explode("\n", $text) as $ln) {
                $ln = trim($ln);

                if ($ln === '' || strlen($ln) > 600 || !preg_match($tsRe, $ln)) continue;
                $ev = preg_replace($tsRe, '', $ln, 1);

                if ($ev !== null && $ev !== '' && isSystemEventText($ev)) $apply($ev);
            }
        }
    }

    function computeLeftMembers($chatDir, $messages = null) {
        $left = [];
        @set_time_limit(120);

        if ($messages !== null) {
            foreach ($messages as $m) waApplyLeftScan($left, $m);
        } else {
            $fh = @fopen($chatDir . '/messages.ndjson', 'rb');

            if (!$fh) return [];

            while (($line = fgets($fh)) !== false) {
                $d = json_decode(rtrim($line, "\n"), true);

                if (is_array($d)) waApplyLeftScan($left, $d);
            }

            fclose($fh);
        }

        return array_values(array_slice($left, 0, 500));
    }

    function filterLeftFromSenders($senders, $left) {
        $senders = array_values((array)$senders);

        if (!$left) return $senders;
        $norm = [];

        foreach ((array)$left as $n) $norm[waNormName($n)] = true;
        $out = [];

        foreach ($senders as $n) { if (!isset($norm[waNormName($n)])) $out[] = $n; }
        return (count($out) >= 2 || count($senders) < 2) ? $out : $senders;
    }

    function isNonMemberSenderName($name) {
        $t = waStripInvisible($name);

        if ($t === '') return true;

        if (mb_strtolower($t) === 'meta ai') return true;

        if (preg_match('/^\d{1,4}$/', $t)) return true;
        return isSystemEventText($t);
    }

    function filterMemberSenders($list) {
        $out = [];

        foreach ((array)$list as $s) {
            $s = trim((string)$s);

            if ($s === '' || isNonMemberSenderName($s)) continue;

            if (!in_array($s, $out, true)) $out[] = $s;
        }

        return $out;
    }

    function detectSystemEventParts($sender, $textOriginal) {
        $s = waStripInvisible($sender);
        $txt = (string)$textOriginal;

        if ($s !== '' && isSystemEventText($s)) {
            $t = waStripInvisible($txt);
            return $t !== '' ? ($s . ': ' . $t) : $s;
        }

        if (preg_match('/^\s*[\x{200E}\x{200F}]/u', $txt) && isSystemEventText($txt)) {
            return waStripInvisible($txt);
        }

        return null;
    }

    function makeSystemEventMessage($timestamp, $text) {
        return [
            'id' => uniqid(),
            'sender' => '',
            'text' => $text,
            'timestamp' => $timestamp,
            'isMine' => false,
            'isFavorite' => false,
            'isEdited' => false,
            'mediaUrl' => null,
            'mediaType' => null,
            'isSystem' => true,
        ];
    }

    function isSystemNoticeLine($text) {
        if (isEncryptionNoticeLine($text)) return true;
        $needles = [
            'created this group', 'changed the subject', 'changed the group',
            'You were added', 'security code changed', 'missed a call',
            'voice call', 'video call',
            'ha creato il gruppo', 'ha cambiato l\'oggetto', 'ha cambiato l\'immagine',
            'Hai perso una chiamata', 'chiamata vocale', 'videochiamata',
        ];
        $escaped = array_map(function ($n) {
            return preg_quote($n, '/');
        }, $needles);

        $pattern = '/' . implode('|', $escaped) . '/iu';
        return preg_match($pattern, $text) === 1;
    }

    function stripEditedMarker($text, &$wasEdited) {
        static $pattern = null;

        if ($pattern === null) {
            $needles = [
                'This message was edited',
                'Questo messaggio è stato modificato',
                'Este mensaje fue editado',
                'Esta mensagem foi editada',
                'Ce message a été modifié',
                'Diese Nachricht wurde bearbeitet',
                'Bu mesaj düzenlendi',
                'Dit bericht is bewerkt',
            ];
            $escaped = array_map(function ($n) {
                return preg_quote($n, '/');
            }, $needles);

            $pattern = '/[\x{200E}\x{200F}\x{FEFF}\x{200B}\s]*[<\[]?\s*(?:' . implode('|', $escaped) . ')\s*[>\]]?\s*$/iu';
        }

        $wasEdited = false;
        $stripped = preg_replace($pattern, '', $text, 1, $count);

        if ($count > 0) {
            $wasEdited = true;
            return rtrim($stripped);
        }

        return $text;
    }

    function parseWhatsAppChat($content) {
        $lines = explode("\n", $content);
        $messages = [];
        $current = null;
        $mainPattern = '/^(\d{1,2}\/\d{1,2}\/\d{2,4}),\s*(\d{1,2}:\d{2})\s+(in the morning|in the afternoon|in the evening|at night)\s*-\s*([^:]+):\s*(.*)$/';
        $iosPattern = '/^\[(\d{1,2}\/\d{1,2}\/\d{2,4}),\s*(\d{1,2}:\d{2}(?::\d{2})?)\]\s*([^:]+):\s*(.*)$/';
        $android24hPattern = '/^(\d{1,2}\/\d{1,2}\/\d{2,4}),\s*(\d{1,2}:\d{2})\s*-\s*([^:]+):\s*(.*)$/';
        $genericPattern = '/^(.+?)\s*-\s*([^:]+):\s*(.*)$/';
        $android24hHeaderOnlyPattern = '/^(\d{1,2}\/\d{1,2}\/\d{2,4}),\s*(\d{1,2}:\d{2})\s*-\s*([^:]+)$/';
        $iosHeaderOnlyPattern = '/^\[(\d{1,2}\/\d{1,2}\/\d{2,4}),\s*(\d{1,2}:\d{2}(?::\d{2})?)\]\s*([^:]+)$/';

        foreach ($lines as $line) {
            $line = preg_replace('/^[\x{200E}\x{200F}\x{FEFF}]+/u', '', $line);
            $line = trim($line);

            if ($line === '') {
                if ($current) { $messages[] = $current;
                    $current = null; }
                continue;
            }

            $match = [];

            if (preg_match($iosPattern, $line, $match)) {
                $rawText = trim(preg_replace('/^[\x{200E}\x{200F}\x{FEFF}]+/u', '', $match[4]));

                if (isSystemNoticeLine($rawText) || isSystemNoticeLine(trim($match[3]))) {
                    if ($current) { $messages[] = $current; $current = null; }
                    continue;
                }

                $sysEvt = detectSystemEventParts($match[3], $match[4]);

                if ($sysEvt !== null) {
                    if ($current) $messages[] = $current;
                    $current = makeSystemEventMessage(parseIosTimestamp($match[1], $match[2]), $sysEvt);
                    continue;
                }

                if ($current) $messages[] = $current;
                $timestamp = parseIosTimestamp($match[1], $match[2]);
                $wasEdited = false;
                $cleanText = stripEditedMarker($rawText, $wasEdited);
                $current = [
                    'id' => uniqid(),
                    'sender' => trim($match[3]),
                    'text' => $cleanText,
                    'timestamp' => $timestamp,
                    'isMine' => false,
                    'isFavorite' => false,
                    'isEdited' => $wasEdited,
                    'mediaUrl' => null,
                    'mediaType' => null
                ];
            } elseif (preg_match($mainPattern, $line, $match)) {
                $rawText = trim($match[5]);

                if (isSystemNoticeLine($rawText) || isSystemNoticeLine(trim($match[4]))) {
                    if ($current) { $messages[] = $current; $current = null; }
                    continue;
                }

                $sysEvt = detectSystemEventParts($match[4], $match[5]);

                if ($sysEvt !== null) {
                    if ($current) $messages[] = $current;
                    $current = makeSystemEventMessage(convertToTimestamp($match[1], $match[2], $match[3]), $sysEvt);
                    continue;
                }

                if ($current) $messages[] = $current;
                $timestamp = convertToTimestamp($match[1], $match[2], $match[3]);
                $wasEdited = false;
                $cleanText = stripEditedMarker($rawText, $wasEdited);
                $current = [
                    'id' => uniqid(),
                    'sender' => trim($match[4]),
                    'text' => $cleanText,
                    'timestamp' => $timestamp,
                    'isMine' => false,
                    'isFavorite' => false,
                    'isEdited' => $wasEdited,
                    'mediaUrl' => null,
                    'mediaType' => null
                ];
            } elseif (preg_match($android24hPattern, $line, $match)) {
                $rawText = trim($match[4]);

                if (isSystemNoticeLine($rawText) || isSystemNoticeLine(trim($match[3]))) {
                    if ($current) { $messages[] = $current; $current = null; }
                    continue;
                }

                $sysEvt = detectSystemEventParts($match[3], $match[4]);

                if ($sysEvt !== null) {
                    if ($current) $messages[] = $current;
                    $current = makeSystemEventMessage(parseAndroid24hTimestamp($match[1], $match[2]), $sysEvt);
                    continue;
                }

                if ($current) $messages[] = $current;
                $timestamp = parseAndroid24hTimestamp($match[1], $match[2]);
                $wasEdited = false;
                $cleanText = stripEditedMarker($rawText, $wasEdited);
                $current = [
                    'id' => uniqid(),
                    'sender' => trim($match[3]),
                    'text' => $cleanText,
                    'timestamp' => $timestamp,
                    'isMine' => false,
                    'isFavorite' => false,
                    'isEdited' => $wasEdited,
                    'mediaUrl' => null,
                    'mediaType' => null
                ];
            } elseif (preg_match($genericPattern, $line, $match) && preg_match('/\d{1,4}[\/.\-]\d{1,2}[\/.\-]\d{1,4}/', $match[1])) {
                $rawText = trim($match[3]);

                if (isSystemNoticeLine($rawText) || isSystemNoticeLine(trim($match[2]))) {
                    if ($current) { $messages[] = $current; $current = null; }
                    continue;
                }

                $sysEvt = detectSystemEventParts($match[2], $match[3]);

                if ($sysEvt !== null) {
                    if ($current) $messages[] = $current;
                    $current = makeSystemEventMessage(parseGenericTimestamp($match[1]), $sysEvt);
                    continue;
                }

                if ($current) $messages[] = $current;
                $timestamp = parseGenericTimestamp($match[1]);
                $wasEdited = false;
                $cleanText = stripEditedMarker($rawText, $wasEdited);
                $current = [
                    'id' => uniqid(),
                    'sender' => trim($match[2]),
                    'text' => $cleanText,
                    'timestamp' => $timestamp,
                    'isMine' => false,
                    'isFavorite' => false,
                    'isEdited' => $wasEdited,
                    'mediaUrl' => null,
                    'mediaType' => null
                ];
            } elseif (preg_match($android24hHeaderOnlyPattern, $line, $match) && !isSystemNoticeLine(trim($match[3]))) {
                $sysEvt = detectSystemEventParts($match[3], '');

                if ($sysEvt !== null) {
                    if ($current) $messages[] = $current;
                    $current = makeSystemEventMessage(parseAndroid24hTimestamp($match[1], $match[2]), $sysEvt);
                    continue;
                }

                if ($current) $messages[] = $current;
                $timestamp = parseAndroid24hTimestamp($match[1], $match[2]);
                $current = [
                    'id' => uniqid(),
                    'sender' => trim($match[3]),
                    'text' => '',
                    'timestamp' => $timestamp,
                    'isMine' => false,
                    'isFavorite' => false,
                    'isEdited' => false,
                    'mediaUrl' => null,
                    'mediaType' => null
                ];
            } elseif (preg_match($iosHeaderOnlyPattern, $line, $match) && !isSystemNoticeLine(trim($match[3]))) {
                $sysEvt = detectSystemEventParts($match[3], '');

                if ($sysEvt !== null) {
                    if ($current) $messages[] = $current;
                    $current = makeSystemEventMessage(parseIosTimestamp($match[1], $match[2]), $sysEvt);
                    continue;
                }

                if ($current) $messages[] = $current;
                $timestamp = parseIosTimestamp($match[1], $match[2]);
                $current = [
                    'id' => uniqid(),
                    'sender' => trim($match[3]),
                    'text' => '',
                    'timestamp' => $timestamp,
                    'isMine' => false,
                    'isFavorite' => false,
                    'isEdited' => false,
                    'mediaUrl' => null,
                    'mediaType' => null
                ];
            } else {
                if ($current) {
                    if (isSystemNoticeLine($line)) {
                        continue;
                    }

                    $current['text'] .= "\n" . $line;
                    $wasEdited = false;
                    $current['text'] = stripEditedMarker($current['text'], $wasEdited);

                    if ($wasEdited) $current['isEdited'] = true;
                }
            }
        }

        if ($current) $messages[] = $current;
        return $messages;
    }

    function applyOwnerIdentityToMessages(&$messages, $ownerUsername) {
        if (empty($messages)) return;
        $senderCounts = [];

        foreach ($messages as $msg) {
            $s = trim($msg['sender'] ?? '');

            if ($s === '') continue;
            $senderCounts[$s] = ($senderCounts[$s] ?? 0) + 1;
        }

        if (empty($senderCounts)) return;
        $identity = null;
        $ownerUsername = trim((string)$ownerUsername);

        if ($ownerUsername !== '') {
            foreach ($senderCounts as $s => $c) {
                if (strcasecmp($s, $ownerUsername) === 0) {
                    $identity = $s;
                    break;
                }
            }
        }

        if ($identity === null) {
            $max = 0;

            foreach ($senderCounts as $s => $c) {
                if ($c > $max) { $max = $c; $identity = $s; }
            }
        }

        if ($identity === null) return;

        foreach ($messages as &$msg) {
            $msg['isMine'] = (trim($msg['sender'] ?? '') === $identity);
        }

        unset($msg);
    }

    function parseIosTimestamp($dateStr, $timeStr) {
        $dp = explode('/', $dateStr);
        $day = intval($dp[0]);
        $month = intval($dp[1]);
        $year = intval($dp[2]);

        if ($year < 100) $year += 2000;
        $tp = explode(':', $timeStr);
        $hours = intval($tp[0]);
        $minutes = intval($tp[1]);
        $seconds = isset($tp[2]) ? intval($tp[2]) : 0;

        try {
            $date = new DateTime(sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hours, $minutes, $seconds), new DateTimeZone('UTC'));
            return $date->format('c');
        } catch (Exception $e) {
            return (new DateTime())->format('c');
        }
    }

    function dropPhantomEmptyMessages($messages) {
        $result = [];
        $count = count($messages);

        for ($i = 0; $i < $count; $i++) {
            $msg = $messages[$i];
            $hasNoMedia = empty($msg['mediaUrl']) && empty($msg['mediaType']);

            if ($msg['text'] === '' && $hasNoMedia && isset($messages[$i + 1])) {
                $next = $messages[$i + 1];

                if ($next['sender'] === $msg['sender']) {
                    $t1 = strtotime($msg['timestamp']);
                    $t2 = strtotime($next['timestamp']);

                    if ($t1 !== false && $t2 !== false && abs($t2 - $t1) <= 2) {
                        continue;
                    }
                }
            }

            $result[] = $msg;
        }

        return $result;
    }

    function parseAndroid24hTimestamp($dateStr, $timeStr) {
        $dp = explode('/', $dateStr);
        $day = intval($dp[0]);
        $month = intval($dp[1]);
        $year = intval($dp[2]);

        if ($year < 100) $year += 2000;
        $tp = explode(':', $timeStr);
        $hours = intval($tp[0]);
        $minutes = intval($tp[1]);

        try {
            $date = new DateTime(sprintf('%04d-%02d-%02d %02d:%02d:00', $year, $month, $day, $hours, $minutes), new DateTimeZone('UTC'));
            return $date->format('c');
        } catch (Exception $e) {
            return (new DateTime())->format('c');
        }
    }

    function convertToTimestamp($dateStr, $timeStr, $period) {
        $dp = explode('/', $dateStr);
        $month = intval($dp[0]);
        $day = intval($dp[1]);
        $year = intval($dp[2]);

        if ($year < 100) $year += 2000;
        $tp = explode(':', $timeStr);
        $hours = intval($tp[0]);
        $minutes = intval($tp[1]);

        if (strpos($period, 'afternoon') !== false || strpos($period, 'evening') !== false || strpos($period, 'night') !== false) {
            if ($hours < 12) $hours += 12;
        } else {
            if ($hours === 12) $hours = 0;
        }

        $date = new DateTime("$year-$month-$day $hours:$minutes:00", new DateTimeZone('UTC'));
        return $date->format('c');
    }

    function parseGenericTimestamp($str) {
        $clean = preg_replace('/[\[\]]/', '', trim($str));

        try {
            $d = DateTime::createFromFormat('c', $clean);

            if ($d) return $d->format('c');
            $d = new DateTime($clean);

            if ($d) return $d->format('c');
        } catch (Exception $e) {
        }

        $match = [];

        if (preg_match('/(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{2,4})[,\s]+(\d{1,2}):(\d{2})(?::(\d{2}))?\s*(AM|PM)?/i', $clean, $match)) {
            $day = intval($match[1]);
            $month = intval($match[2]);
            $year = intval($match[3]);

            if ($year < 100) $year += 2000;
            $hours = intval($match[4]);
            $mins = intval($match[5]);
            $secs = isset($match[6]) ? intval($match[6]) : 0;
            $ampm = isset($match[7]) ? strtoupper($match[7]) : null;

            if ($ampm === 'PM' && $hours < 12) $hours += 12;

            if ($ampm === 'AM' && $hours === 12) $hours = 0;
            $d = new DateTime("$year-$month-$day $hours:$mins:$secs", new DateTimeZone('UTC'));
            return $d->format('c');
        }

        return (new DateTime())->format('c');
    }

    function findMediaFiles($dir) {
        $media = [];
        $allowed = ['jpg', 'jpeg', 'png', 'gif', 'mp4', 'mov', 'webp', 'ogg', 'mp3', 'opus', 'aac', 'wav', 'm4a', 'pdf', 'docx', 'doc', 'xlsx', 'xls', 'pptx', 'ppt', 'txt', 'zip', 'apk'];

        if (!is_dir($dir)) return $media;
        $iter = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($iter as $file) {
            if ($file->isFile()) {
                $ext = strtolower(pathinfo($file->getFilename(), PATHINFO_EXTENSION));

                if (in_array($ext, $allowed)) {
                    $contentHash = ($ext === 'webp') ? @md5_file($file->getPathname()) : null;
                    $media[] = [
                        'name' => $file->getFilename(),
                        'path' => $file->getPathname(),
                        'type' => $ext,
                        'url' => null,
                        'contentHash' => $contentHash ?: null,
                    ];
                }
            }
        }

        return $media;
    }

    function extractAttachedFileName($text, $allowedExtensions) {
        $extPattern = implode('|', array_map('preg_quote', $allowedExtensions));
        $patterns = [
            '/\(?[\[<]?\s*(?:file\s+)?([a-zA-Z0-9À-ÿ\-_. ]+\.(' . $extPattern . '))\s*[\]>]?\s*[\)\]>]?\s*(?:allegato|attached|attach(?:ed|ment)?|eklendi|adjuntad[oa]|joint[e]?|angehängt|beigefügt|joined|attaché[e]?|adjunto|anexado|anexo)\b/iu',
            '/(?:allegato|attached|eklendi|adjuntad[oa]|joint[e]?|angehängt|beigefügt|attaché[e]?|adjunto|anexado|anexo)\s*:?\s*[\[<(]?\s*([a-zA-Z0-9À-ÿ\-_. ]+\.(' . $extPattern . '))\s*[\]>)]?/iu',
            '/([a-zA-Z0-9\-_.]+\.(' . $extPattern . '))/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $m)) {
                foreach ($m as $group) {
                    if (is_string($group) && preg_match('/\.(' . $extPattern . ')$/i', trim($group))) {
                        return trim($group, " \t\n\r\0\x0B[](){}<>");
                    }
                }
            }
        }

        return null;
    }

    function stripAttachmentWrapperText($text, $fileName) {
        $residual = str_replace($fileName, '', $text);
        $wrapperPattern = '/[\(\[<]?\s*(?:file\s+)?(?:attached|attachment|allegato|eklendi|adjuntad[oa]|joint[e]?|angehängt|beigefügt|joined|attaché[e]?|adjunto|anexado|anexo|allegat[oa]?)\s*:?\s*[\)\]>]?/iu';
        $residual = preg_replace($wrapperPattern, '', $residual);
        $residual = preg_replace('/^[\s:\-\[\]\(\)<>]+|[\s:\-\[\]\(\)<>]+$/u', '', $residual);
        return waStripInvisible($residual);
    }

    function attachMediaToMessagesReal(&$messages, $mediaFiles) {
        $imageExt = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
        $videoExt = ['mp4', 'mov'];
        $audioExt = ['ogg', 'mp3', 'opus', 'aac', 'm4a', 'wav'];
        $docExt = ['pdf', 'docx', 'doc', 'xlsx', 'xls', 'pptx', 'ppt', 'txt', 'zip', 'apk'];
        $allExt = array_merge($imageExt, $videoExt, $audioExt, $docExt);
        $imageOmittedPattern = '/\b(image|photo|immagine|foto|resim|imagen|bild|afbeelding|foto|imagem)\s+omitt?ed\b|\bimmagine\s+omessa\b|\bfoto\s+omessa\b|\bimagen\s+omitida\b|\bfoto\s+omitida\b|\bimagem\s+omitida\b|\bbild\s+ausgelassen\b|\bimage\s+omise\b|\bphoto\s+omise\b|\bresim\s+atlandı\b|\bafbeelding\s+weggelaten\b/iu';
        $videoOmittedPattern = '/\bvideo\s+omitt?ed\b|\bvideo\s+omesso\b|\bvideo\s+atlandı\b|\bvideo\s+omitido\b|\bvideo\s+weggelassen\b|\bvidéo\s+omise\b|\bvideo\s+weggelaten\b/iu';
        $audioOmittedPattern = '/\baudio\s+omitt?ed\b|\baudio\s+omesso\b|\bses\s+atlandı\b|\baudio\s+omitido\b|\baudio\s+weggelassen\b|\baudio\s+omis(?:e)?\b|\baudio\s+weggelaten\b|\bvocale\s+omesso\b|\bvoice\s+message\s+omitt?ed\b|\bvoice\s+note\s+omitt?ed\b/iu';
        $stickerOmittedPattern = '/\bsticker\s+omitt?ed\b|\bsticker\s+omesso\b|\bfigurina\s+omessa\b|\bsticker\s+atlandı\b|\bsticker\s+omitido\b|\bsticker\s+weggelassen\b|\bsticker\s+omis\b|\bsticker\s+weggelaten\b/iu';
        $genericOmittedPattern = '/\bmedia\s+omitt?ed\b|\ballegato\s+omesso\b|\bmedya\s+atlandı\b|\bmultimedia\s+omitido\b|\bmedien\s+weggelassen\b|\bmédia\s+omis\b|\bmedia\s+weggelaten\b|\bdocumento\s+omesso\b|\bdocument\s+omitt?ed\b|^\s*<?\s*media\s+omessi\s*>?\s*/iu';
        $mediaOmessiWithTextPattern = '/^\s*<?\s*media\s+omessi\s*>?\s*\r?\n(.*)$/isu';
        $viewOnceVoicePattern = '/\bil\s+messaggio\s+vocale\s+visualizzabile\s+una\s+volta\s+è\s+stato\s+omesso\b|\bvoice\s+message\s+that\s+can\s+only\s+be\s+viewed\s+once\s+was\s+omitted\b/iu';
        $viewOncePhotoPattern = '/\b(?:la\s+)?foto\s+visualizzabile\s+una\s+volta\s+è\s+stata\s+omessa\b|\bphoto\s+that\s+can\s+only\s+be\s+viewed\s+once\s+was\s+omitted\b/iu';
        $viewOnceVideoPattern = '/\bil\s+video\s+visualizzabile\s+una\s+volta\s+è\s+stato\s+omesso\b|\bvideo\s+that\s+can\s+only\s+be\s+viewed\s+once\s+was\s+omitted\b/iu';
        $unrecoverablePattern = '/^\s*\[?\s*messaggio\s+vuoto\s+o\s+non\s+recuperabile\s*\]?\s*$/iu';
        $imageFiles = array_values(array_filter($mediaFiles, function ($f) use ($imageExt) { return in_array($f['type'], $imageExt); }));
        $videoFiles = array_values(array_filter($mediaFiles, function ($f) use ($videoExt) { return in_array($f['type'], $videoExt); }));
        $audioFiles = array_values(array_filter($mediaFiles, function ($f) use ($audioExt) { return in_array($f['type'], $audioExt); }));

        foreach ($messages as &$msg) {
            $lowerText = strtolower($msg['text']);
            $mediaAssigned = false;

            if (!empty($mediaFiles)) {
                $fileName = extractAttachedFileName($msg['text'], $allExt);

                if ($fileName !== null) {
                    foreach ($mediaFiles as $f) {
                        $storedNameNoPrefix = preg_replace('/^\d+-/', '', $f['name']);
                        $wantedNameNoPrefix = preg_replace('/^\d+-/', '', $fileName);
                        $isMatch = (strcasecmp($f['name'], $fileName) === 0)
                            || (strcasecmp($storedNameNoPrefix, $wantedNameNoPrefix) === 0);

                        if ($isMatch) {
                            $msg['mediaUrl'] = $f['url'];

                            if (in_array($f['type'], $imageExt)) {
                                $msg['mediaType'] = ($f['type'] === 'webp') ? 'sticker' : 'image';

                                if ($msg['mediaType'] === 'sticker' && !empty($f['contentHash'])) {
                                    $msg['stickerHash'] = $f['contentHash'];
                                }
                            } elseif (in_array($f['type'], $videoExt)) {
                                $msg['mediaType'] = 'video';
                            } elseif (in_array($f['type'], $audioExt)) {
                                $msg['mediaType'] = 'audio';
                            } else {
                                $msg['mediaType'] = $f['type'];
                            }

                            $humanName = stripAttachmentWrapperText($msg['text'], $f['name']);

                            if ($humanName === '' || strlen($humanName) > 100) {
                                $humanName = preg_replace('/^\d{5,}-/', '', basename($f['name']));
                            }

                            $msg['mediaFileName'] = $humanName;
                            $msg['text'] = stripAttachmentWrapperText($msg['text'], $f['name']);
                            $mediaAssigned = true;
                            break;
                        }
                    }
                }
            }

            if (!$mediaAssigned) {
                if (preg_match($stickerOmittedPattern, $lowerText)) {
                    $msg['mediaType'] = 'unavailable_sticker';
                    $msg['text'] = '';
                    $mediaAssigned = true;
                } elseif (preg_match($imageOmittedPattern, $lowerText) || preg_match($viewOncePhotoPattern, $lowerText)) {
                    $msg['mediaType'] = 'unavailable_image';
                    $msg['text'] = '';
                    $mediaAssigned = true;
                } elseif (preg_match($videoOmittedPattern, $lowerText) || preg_match($viewOnceVideoPattern, $lowerText)) {
                    $msg['mediaType'] = 'unavailable_video';
                    $msg['text'] = '';
                    $mediaAssigned = true;
                } elseif (preg_match($audioOmittedPattern, $lowerText) || preg_match($viewOnceVoicePattern, $lowerText)) {
                    $msg['mediaType'] = 'unavailable_audio';
                    $msg['text'] = '';
                    $mediaAssigned = true;
                } elseif (preg_match($genericOmittedPattern, $lowerText) || preg_match($unrecoverablePattern, $lowerText)) {
                    $msg['mediaType'] = 'unavailable_media';

                    if (preg_match($mediaOmessiWithTextPattern, $msg['text'], $mOmessiMatch)) {
                        $msg['text'] = trim($mOmessiMatch[1]);
                    } else {
                        $msg['text'] = '';
                    }

                    $mediaAssigned = true;
                }
            }
        }

        unset($msg);
    }

    function repairImportedMessages($messages) {
        if (!is_array($messages)) {
            return $messages;
        }

        $lrm = "\xE2\x80\x8E";
        $mediaOmessiPattern = '/^\s*<?\s*media\s+omessi\s*>?\s*\r?\n(.*)$/isu';
        $inv = '[\s\x{200e}\x{200f}\x{feff}]*';
        $lostAttachmentPattern = '/^' . $inv . '\*?' . $inv
            . '([a-zA-Z0-9À-ÿ\-_. ]+\.(?:txt))' . $inv . '\*?' . $inv
            . '[\(\[<]?' . $inv . '(?:file\s+)?(?:attached|attachment|allegato|eklendi|adjuntad[oa]|joint[e]?|'
            . 'angehängt|beigefügt|joined|attaché[e]?|adjunto|anexado|anexo)' . $inv
            . '[\)\]>]?' . $inv . '$/iu';

        foreach ($messages as $i => $msg) {
            if (!is_array($msg)) {
                continue;
            }

            $hasMedia = isset($msg['mediaType']) && $msg['mediaType'] !== null && $msg['mediaType'] !== '';
            $text = (isset($msg['text']) && is_string($msg['text'])) ? $msg['text'] : null;

            if ($text === null) {
                continue;
            }

            if (!$hasMedia && preg_match($mediaOmessiPattern, $text, $m)) {
                $msg['mediaType'] = 'unavailable_media';
                $msg['text'] = trim($m[1]);
                $messages[$i] = $msg;
                continue;
            }

            if (!$hasMedia && preg_match($lostAttachmentPattern, trim($text), $m)) {
                $msg['mediaType'] = 'upload_failed';
                $msg['mediaFileName'] = trim($m[1]);
                $msg['text'] = '';
                $messages[$i] = $msg;
                continue;
            }

            if ($hasMedia && strpos($text, $lrm) !== false) {
                $stripped = str_replace($lrm, '', $text);
                $newText = trim($stripped);

                if ($newText !== $text) {
                    $msg['text'] = $newText;
                    $messages[$i] = $msg;
                }
            }
        }

        return $messages;
    }

    function waEventTsRegex() {
        return '~^\x{200E}?(\d{1,2})[/.\-](\d{1,2})[/.\-](\d{2,4}),?\s+(\d{1,2})[:.](\d{2})(?::\d{2})?[^\-\x{2013}\x{2014}\n]{0,40}?\s[-\x{2013}\x{2014}]\s~u';
    }

    function repairMessageExpand($msg) {
        $fixed = repairImportedMessages([$msg])[0];

        if (!is_array($fixed)) return [$fixed];
        $sender = trim((string)($fixed['sender'] ?? ''));
        $text = (string)($fixed['text'] ?? '');
        $hasMedia = !empty($fixed['mediaUrl']) || !empty($fixed['mediaType']);

        if (!empty($fixed['isSystem']) || !empty($fixed['isMine'])) return [$fixed];

        if ($sender !== '' && !$hasMedia && trim($text) === '' && isSystemEventText($sender)) {
            $ev = makeSystemEventMessage($fixed['timestamp'] ?? date('c'), waStripInvisible($sender));

            if (isset($fixed['id'])) $ev['id'] = $fixed['id'];

            if (!empty($fixed['isFavorite'])) $ev['isFavorite'] = true;
            return [$ev];
        }

        if ($text === '' || strpos($text, "\n") === false) return [$fixed];
        $tsRe = waEventTsRegex();
        $lines = explode("\n", $text);
        $first = -1;

        foreach ($lines as $i => $ln) {
            $l = trim($ln);

            if ($l !== '' && preg_match($tsRe, $l)) {
                $rest = preg_replace($tsRe, '', $l, 1);

                if ($rest !== null && $rest !== '' && isSystemEventText($rest)) { $first = $i; break; }
            }
        }

        if ($first < 0) return [$fixed];
        $events = [];

        for ($i = $first; $i < count($lines); $i++) {
            $l = trim($lines[$i]);

            if ($l === '') continue;

            if (preg_match($tsRe, $l, $m)) {
                $rest = trim((string)preg_replace($tsRe, '', $l, 1));
                $y = (int)$m[3];
                $ts = parseIosTimestamp($m[1] . '/' . $m[2] . '/' . $y, $m[4] . ':' . $m[5]);
                $events[] = ['ts' => $ts, 'text' => $rest];
            } elseif ($events) {
                $events[count($events) - 1]['text'] .= ' ' . $l;
            }
        }

        if (!$events) return [$fixed];
        $keep = rtrim(implode("\n", array_slice($lines, 0, $first)));
        $out = [];

        if ($keep !== '' || $hasMedia) {
            $fixed['text'] = $keep;
            $out[] = $fixed;
        }

        foreach ($events as $e) {
            $t = waStripInvisible($e['text']);

            if ($t === '') continue;
            $out[] = makeSystemEventMessage($e['ts'], $t);
        }

        return $out ?: [$fixed];
    }

    function scanChatForRepair($chatDir, $apply) {
        $ndjsonPath = $chatDir . '/messages.ndjson';
        $in = fopen($ndjsonPath, 'rb');

        if (!$in) {
            throw new Exception('Impossibile aprire messages.ndjson.');
        }

        $tmpNdjson = $chatDir . '/.messages.ndjson.repair_tmp';
        $tmpIdx = $chatDir . '/.messages.idx.repair_tmp';
        $out = null;
        $idx = null;

        if ($apply) {
            $out = fopen($tmpNdjson, 'wb');
            $idx = fopen($tmpIdx, 'wb');

            if (!$out || !$idx) {
                fclose($in);
                throw new Exception('Impossibile creare i file temporanei di riparazione.');
            }
        }

        $changed = 0;
        $offset = 0;

        while (($line = fgets($in)) !== false) {
            $trimmed = rtrim($line, "\r\n");

            if ($trimmed === '') {
                continue;
            }

            $msg = json_decode($trimmed, true);
            $outLines = [$trimmed];

            if (is_array($msg)) {
                $list = repairMessageExpand($msg);

                if (!(count($list) === 1 && $list[0] === $msg)) {
                    $changed++;
                }

                $outLines = [];

                foreach ($list as $fm) {
                    $outLines[] = json_encode($fm, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
            }

            if ($apply) {
                foreach ($outLines as $ol) {
                    fwrite($idx, pack('J', $offset));
                    $outLine = $ol . "\n";
                    fwrite($out, $outLine);
                    $offset += strlen($outLine);
                }
            }
        }

        fclose($in);

        if ($apply) {
            fclose($out);
            fclose($idx);
        }

        return $changed;
    }

    function chatRepairMarkerPath($chatDir) {
        return $chatDir . '/repair_checked.json';
    }

    function chatRepairCheckedClean($chatDir) {
        $marker = chatRepairMarkerPath($chatDir);
        $ndjsonPath = $chatDir . '/messages.ndjson';

        if (!file_exists($marker) || !file_exists($ndjsonPath)) {
            return false;
        }

        $mk = json_decode((string)@file_get_contents($marker), true);

        if (!is_array($mk) || (int)($mk['v'] ?? 1) < 3) return false;
        return (int)@filemtime($marker) >= (int)@filemtime($ndjsonPath);
    }

    function cleanFilenameChatName($stem) {
        $stem = trim((string)$stem);
        $re = '/^(?:chat\s+whatsapp\s+(?:con|with)|chat\s+de\s+whatsapp\s+con|whatsapp\s+chat\s*(?:with|-)|whatsapp[\s-]+chat\s+mit|conversa(?:ci[oó]n|ç[aã]o)\s+de\s+whatsapp\s+con|conversation\s+whatsapp\s+avec|discussion\s+whatsapp\s+avec)\s*[-:]?\s*(.+)$/iu';

        if (preg_match($re, $stem, $m)) {
            $c = trim(preg_replace('/\s*\(\d+\)\s*$/u', '', $m[1]));

            if ($c !== '') return $c;
        }

        return $stem;
    }

    function defaultChatNameFromSenders($senders, $ownerUsername, $fallback) {
        $ownerUsername = trim((string)$ownerUsername);

        if ($ownerUsername === '' || count($senders) !== 2) return $fallback;
        $others = [];
        $ownerFound = false;

        foreach ($senders as $s) {
            if (strcasecmp(trim($s), $ownerUsername) === 0) { $ownerFound = true; continue; }
            $others[] = $s;
        }

        if ($ownerFound && count($others) === 1 && trim($others[0]) !== '') return $others[0];
        return $fallback;
    }

    function finalizeMediaJob($jobState, $targetDir, $jobPath, $provider) {
        $mediaFiles = [];

        foreach ($jobState['processed_media'] as $pm) {
            $mediaFiles[] = [
                'name' => $pm['name'],
                'type' => $pm['type'],
                'storage_account_id' => $pm['storage_account_id'],
                'storage_path' => $pm['storage_path'],
                'storage_file_id' => $pm['storage_file_id'],
                'url' => getScriptDir() . '/api.php?action=get_media&chat_id=' . urlencode($jobState['chat_id']) . '&file=' . rawurlencode($pm['name']),
                'contentHash' => $pm['contentHash'] ?? null,
            ];
        }

        $messagesFile = $targetDir . '/messages.json';

        if (!file_exists($messagesFile)) {
            throw new Exception('messages.json mancante: impossibile completare la chat.');
        }

        $db = Database::getInstance()->getPDO();
        $existsMedia = $db->prepare("SELECT 1 FROM uploaded_files WHERE chat_id = ? AND user_id = ? AND storage_path = ? AND upload_status = 'uploaded' LIMIT 1");
        $insertMedia = $db->prepare("



            INSERT INTO uploaded_files



            (chat_id, user_id, original_filename, size, provider, storage_account_id, storage_path, storage_file_id, upload_status)



            VALUES (?, ?, ?, 0, ?, ?, ?, ?, 'uploaded')



        ");

        foreach ($jobState['processed_media'] as $pm) {
            $existsMedia->execute([$jobState['chat_id'], $jobState['owner_id'], $pm['storage_path']]);

            if ($existsMedia->fetchColumn()) {
                continue;
            }

            $insertMedia->execute([
                $jobState['chat_id'],
                $jobState['owner_id'],
                $pm['name'],
                $pm['provider'] ?? ($provider ? $provider->getProviderName() : ''),
                $pm['storage_account_id'],
                $pm['storage_path'],
                $pm['storage_file_id'],
            ]);
        }

        $existing = json_decode(file_get_contents($messagesFile), true);
        $messages = $existing['messages'] ?? [];
        attachMediaToMessagesReal($messages, $mediaFiles);
        $messages = dropPhantomEmptyMessages($messages);
        $messages = repairImportedMessages($messages);
        $senders = extractSenders($messages);
        $placeholderName = pathinfo($jobState['filename'], PATHINFO_FILENAME);
        $base = [];
        $oldMetaPath = $targetDir . '/chat_meta.json';

        if (file_exists($oldMetaPath)) {
            $oldMeta = json_decode((string)@file_get_contents($oldMetaPath), true);

            if (is_array($oldMeta)) $base = $oldMeta;
        }

        $savedMeta = is_array($existing) ? $existing : [];
        unset($savedMeta['messages'], $savedMeta['mediaFiles']);
        $base = array_merge($base, $savedMeta);
        unset($base['messages'], $base['activeSenders'], $base['leftMembers'], $base['leftScan']);
        $ownerUsername = '';

        try {
            $uq = $db->prepare("SELECT username FROM users WHERE id = ?");
            $uq->execute([$jobState['owner_id']]);
            $ownerUsername = (string)$uq->fetchColumn();
        } catch (Throwable $e) {}

        $keptName = trim((string)($base['name'] ?? ''));

        if ($keptName === '' || $keptName === $placeholderName) {
            $keptName = defaultChatNameFromSenders($senders, $ownerUsername, cleanFilenameChatName($placeholderName));
        }

        $keptSenders = $senders;

        if (!empty($base['isGroup']) && !empty($base['senders']) && is_array($base['senders'])) {
            $keptSenders = $base['senders'];
        }

        $chatMeta = array_merge($base, [
            'id' => $jobState['chat_id'],
            'owner_id' => $jobState['owner_id'],
            'name' => $keptName,
            'photo' => $base['photo'] ?? null,
            'pinned' => $base['pinned'] ?? false,
            'theme' => $base['theme'] ?? null,
            'createdAt' => $base['createdAt'] ?? date('c'),
            'senders' => $keptSenders,
            'mediaFiles' => $mediaFiles,
            'mediaProcessingComplete' => true,
            'failedMedia' => $jobState['failed_media'] ?? [],
            'messageCount' => count($messages),
        ]);
        atomicWriteJson($targetDir . '/chat_meta.json', $chatMeta);
        replaceMessagesInChunkedChat($targetDir, $messages);
        @unlink($targetDir . '/messages.json');
        unlink($jobPath);

        if ($provider) {
            try {
                $provider->delete($jobState['storage_path']);
                error_log("process_media_batch[{$jobState['chat_id']}]: original.zip eliminato da storage dopo completamento");
            } catch (Exception $cleanupEx) {
                error_log("process_media_batch[{$jobState['chat_id']}]: impossibile eliminare original.zip: " . $cleanupEx->getMessage());
            }
        }
    }

    function extractSenders($messages) {
        $senders = [];
        $systemPatterns = [
            '/Messages and calls are end-to-end encrypted/i',
            '/created this group/i',
            '/changed the subject/i',
            '/changed the group/i',
            '/You were added/i',
            '/security code changed/i',
            '/missed a call/i',
            '/voice call/i',
            '/video call/i',
        ];

        foreach ($messages as $m) {
            $s = trim($m['sender'] ?? '');

            if ($s === '') continue;

            if (isNonMemberSenderName($s)) continue;
            $isSystem = false;

            foreach ($systemPatterns as $p) {
                if (preg_match($p, $s)) { $isSystem = true; break; }
            }

            if ($isSystem) continue;

            if (!in_array($s, $senders, true)) $senders[] = $s;
        }

        return $senders;
    }

    function normalizeChatMediaUrls($data) {
        if (!is_array($data)) return $data;

        if (isset($data['photo'])) {
            $data['photo'] = normalizeMediaUrl($data['photo']);
        }

        if (isset($data['messages']) && is_array($data['messages'])) {
            foreach ($data['messages'] as &$msg) {
                if (isset($msg['mediaUrl'])) {
                    $msg['mediaUrl'] = normalizeMediaUrl($msg['mediaUrl']);
                }
            }

            unset($msg);
        }

        return $data;
    }

    if (strpos((string)$action, 'recall_') === 0) {
        require_once __DIR__ . '/includes/RecallIndex.php';
        require_once __DIR__ . '/includes/RecallLLM.php';
        require_once __DIR__ . '/includes/RecallEngine.php';
        recallHandleRequest($action, $currentUser, $baseDir);
        exit;
    }

    if ($action === 'get_chat_media') {
        $chatId = sanitizeId($_GET['id'] ?? '');

        if (!$chatId) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Missing chat ID']);
            exit;
        }

        $chatDirPath = getChatDir($baseDir, $currentUser['id'], $chatId);

        if (!is_dir($chatDirPath) || (!file_exists($chatDirPath . '/messages.json') && !chunkedFormatExists($chatDirPath))) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Chat not found']);
            exit;
        }

        try {
            $meta = getChatMeta($chatDirPath);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Errore nel leggere i metadati della chat: ' . $e->getMessage()]);
            exit;
        }

        if ((int)($meta['owner_id'] ?? 0) !== $currentUser['id']) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Non hai accesso a questa chat']);
            exit;
        }

        $hasPagination = isset($_GET['offset']) || isset($_GET['limit']);
        $offset = isset($_GET['offset']) ? max(0, (int)$_GET['offset']) : 0;
        $limit = isset($_GET['limit']) ? max(1, min(100, (int)$_GET['limit'])) : null;
        $result = findChatMediaMessages($chatDirPath, $offset, $hasPagination ? ($limit ?? 30) : null);
        $media = $result['items'];

        foreach ($media as &$m) {
            if (!empty($m['mediaUrl'])) {
                $m['mediaUrl'] = normalizeMediaUrl($m['mediaUrl']);
            }
        }

        unset($m);
        echo json_encode([
            'success' => true,
            'media' => $media,
            'total' => $result['total'],
            'hasMore' => $result['hasMore'],
            'offset' => $offset,
        ]);
        exit;
    }

    if ($action === 'get_favorites') {
        $favorites = [];
        $dirs = findAllChatDirs($baseDir);

        foreach ($dirs as $dir) {
            $chatId = basename($dir);
            $starredFile = $dir . '/starred.json';

            if (!file_exists($starredFile)) continue;
            $isChunked = chunkedFormatExists($dir);
            $jsonFile = $dir . '/messages.json';

            if (!$isChunked && !file_exists($jsonFile)) continue;

            try {
                $data = $isChunked ? getChatMeta($dir) : json_decode(file_get_contents($jsonFile), true);
            } catch (Exception $e) {
                error_log("get_favorites: impossibile leggere i metadati per '$dir': " . $e->getMessage());
                continue;
            }

            if (!$data || (int)($data['owner_id'] ?? 0) !== $currentUser['id']) continue;
            $starred = json_decode(file_get_contents($starredFile), true);

            if (!is_array($starred)) continue;

            foreach ($starred as $msg) {
                if (!empty($msg['mediaUrl'])) {
                    $msg['mediaUrl'] = normalizeMediaUrl($msg['mediaUrl']);
                }

                $msg['chatId'] = $chatId;
                $msg['chatName'] = $data['name'] ?? 'Chat senza nome';
                $msg['chatPhoto'] = !empty($data['photo']) ? normalizeMediaUrl($data['photo']) : null;
                $favorites[] = $msg;
            }
        }

        echo json_encode(['success' => true, 'favorites' => $favorites]);
        exit;
    }

    if ($action === 'list') {
        $chats = [];
        $dirs = findAllChatDirs($baseDir);

        foreach ($dirs as $dir) {
            $chatId = basename($dir);
            $jsonFile = $dir . '/messages.json';
            $isChunked = chunkedFormatExists($dir);

            if (!file_exists($jsonFile) && !$isChunked) {
                continue;
            }

            try {
                $data = $isChunked ? getChatMeta($dir) : json_decode(file_get_contents($jsonFile), true);
            } catch (Exception $e) {
                error_log("list: impossibile leggere i metadati per '$dir': " . $e->getMessage());
                continue;
            }

            if ($data && (int)($data['owner_id'] ?? 0) === $currentUser['id']) {
                if (array_key_exists('mediaProcessingComplete', $data) && $data['mediaProcessingComplete'] === false) {
                    continue;
                }

                if ($isChunked) {
                    $totalMessages = getMessageCount($dir);

                    try {
                        $lastMessage = $totalMessages > 0 ? (readMessagesRange($dir, $totalMessages - 1, 1)[0] ?? null) : null;
                    } catch (Throwable $e) {
                        error_log("list: impossibile leggere l'ultimo messaggio per '$dir': " . $e->getMessage());
                        $lastMessage = null;
                    }

                    $favCount = 0;
                } else {
                    $messages = $data['messages'] ?? [];
                    $lastMessage = !empty($messages) ? end($messages) : null;
                    $favCount = 0;

                    foreach ($messages as $m) {
                        if (!empty($m['isFavorite'])) $favCount++;
                    }
                }

                $chatSummary = [
                    'id' => $chatId,
                    'name' => $data['name'] ?? 'Chat senza nome',
                    'photo' => $data['photo'] ?? null,
                    'pinned' => $data['pinned'] ?? false,
                    'theme' => $data['theme'] ?? null,
                    'createdAt' => $data['createdAt'] ?? null,
                    'lastMessage' => $lastMessage,
                    'favCount' => $favCount,
                    'mediaProcessingComplete' => $data['mediaProcessingComplete'] ?? true,
                ];

                if ($lastMessage && !empty($lastMessage['mediaUrl'])) {
                    $chatSummary['lastMessage']['mediaUrl'] = normalizeMediaUrl($lastMessage['mediaUrl']);
                }

                if (!empty($chatSummary['photo'])) {
                    $chatSummary['photo'] = normalizeMediaUrl($chatSummary['photo']);
                }

                if ($isChunked) {
                    $st = ensureChatSenderStats($dir, $data);
                } else {
                    $counts = [];

                    foreach ($messages as $m) {
                        $k = trim((string)($m['sender'] ?? ''));

                        if ($k !== '') $counts[$k] = ($counts[$k] ?? 0) + 1;
                    }

                    $st = senderStatsFromCounts($counts);
                    $st['left'] = computeLeftMembers($dir, $messages);
                }

                $senders = $st['senders'];
                $photosMap = $data['participantPhotos'] ?? [];
                $isGroupFlag = array_key_exists('isGroup', $data) ? !empty($data['isGroup']) : null;

                if ($isGroupFlag === null && (count($senders) <= 2 || ($st['active'] !== null && $st['active'] <= 2))) {
                    $isGroupFlag = false;
                }

                if ($isGroupFlag === true && (count($senders) <= 1 || ($st['active'] !== null && $st['active'] <= 2 && empty($photosMap)))) {
                    $isGroupFlag = false;

                    if ($isChunked) {
                        $data['isGroup'] = false;
                        atomicWriteJson($dir . '/chat_meta.json', $data);
                    }
                }

                $chatSummary['senders'] = filterLeftFromSenders($senders, $st['left'] ?? []);
                $chatSummary['leftMembers'] = $st['left'] ?? [];

                if ($isGroupFlag !== null) $chatSummary['isGroup'] = $isGroupFlag;
                $chatSummary['participantPhotos'] = normalizePhotoMap($photosMap);
                $chats[] = $chatSummary;
            }
        }

        echo json_encode(['success' => true, 'chats' => $chats]);
        exit;
    }

    if ($action === 'finalize_media_job') {
        $jsonBody = json_decode((string)file_get_contents('php://input'), true);
        $chatId = sanitizeId($_GET['id'] ?? ($_POST['id'] ?? (is_array($jsonBody) ? ($jsonBody['id'] ?? '') : '')));

        if (!$chatId) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Missing chat ID']);
            exit;
        }

        $chatDirPath = getChatDir($baseDir, $currentUser['id'], $chatId);
        $jobPath = $chatDirPath . '/media_job.json';

        if (!file_exists($jobPath)) {
            echo json_encode(['success' => false, 'error' => 'Nessuna elaborazione pendente per questa chat.']);
            exit;
        }

        try {
            @set_time_limit(300);
            $jobState = json_decode(file_get_contents($jobPath), true);

            if (!is_array($jobState) || (int)($jobState['owner_id'] ?? 0) !== (int)$currentUser['id']) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Non hai accesso a questa elaborazione.']);
                exit;
            }

            $processedNames = [];

            foreach ($jobState['processed_media'] ?? [] as $pm) {
                $processedNames[$pm['name']] = true;
            }

            $jobState['failed_media'] = $jobState['failed_media'] ?? [];

            foreach ($jobState['media_entries'] ?? [] as $entry) {
                $n = basename($entry['name']);

                if (!isset($processedNames[$n])) {
                    $jobState['failed_media'][] = ['name' => $n, 'error' => 'File originale non piu\' disponibile.'];
                }
            }

            $jobState['processed_media'] = $jobState['processed_media'] ?? [];
            finalizeMediaJob($jobState, $chatDirPath, $jobPath, null);
            echo json_encode([
                'success' => true,
                'recovered' => count($jobState['processed_media']),
                'missing' => count($jobState['media_entries'] ?? []) - count($jobState['processed_media']),
            ]);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }

        exit;
    }

    if ($action === 'check_chat_repair' || $action === 'repair_chat') {
        $jsonBody = json_decode((string)file_get_contents('php://input'), true);
        $chatId = sanitizeId($_GET['id'] ?? ($_POST['id'] ?? (is_array($jsonBody) ? ($jsonBody['id'] ?? '') : '')));

        if (!$chatId) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Missing chat ID']);
            exit;
        }

        $chatDirPath = getChatDir($baseDir, $currentUser['id'], $chatId);

        if (!is_dir($chatDirPath)) {
            echo json_encode(['success' => true, 'needsRepair' => 0, 'skipped' => true, 'reason' => 'no_dir']);
            exit;
        }

        if (file_exists($chatDirPath . '/media_job.json') && chunkedFormatExists($chatDirPath)) {
            $doneMeta = json_decode((string)@file_get_contents($chatDirPath . '/chat_meta.json'), true);

            if (is_array($doneMeta) && !empty($doneMeta['mediaProcessingComplete']) && (int)($doneMeta['owner_id'] ?? 0) === (int)$currentUser['id']) {
                @rename($chatDirPath . '/media_job.json', $chatDirPath . '/media_job.json.stale');
            }
        }

        if (file_exists($chatDirPath . '/media_job.json')) {
            $pendingJob = json_decode((string)@file_get_contents($chatDirPath . '/media_job.json'), true);

            if (is_array($pendingJob) && (int)($pendingJob['owner_id'] ?? 0) !== (int)$currentUser['id']) {
                echo json_encode(['success' => true, 'needsRepair' => 0, 'skipped' => true, 'reason' => 'no_dir']);
                exit;
            }

            $jobTotal = is_array($pendingJob) ? count($pendingJob['media_entries'] ?? []) : 0;
            $jobProcessed = is_array($pendingJob) ? min((int)($pendingJob['next_index'] ?? 0), $jobTotal) : 0;
            echo json_encode([
                'success' => true,
                'needsRepair' => 0,
                'skipped' => true,
                'reason' => 'media_job',
                'needsMedia' => true,
                'chat_id' => $chatId,
                'filename' => is_array($pendingJob) ? ($pendingJob['filename'] ?? 'chat') : 'chat',
                'processed' => $jobProcessed,
                'total' => $jobTotal,
            ]);
            exit;
        }

        try {
            if (!chunkedFormatExists($chatDirPath)) {
                if (!file_exists($chatDirPath . '/messages.json')) {
                    echo json_encode(['success' => true, 'needsRepair' => 0, 'skipped' => true, 'reason' => 'no_data']);
                    exit;
                }

                migrateToChunkedFormat($chatDirPath);
            }

            $meta = getChatMeta($chatDirPath);

            if ((int)($meta['owner_id'] ?? 0) !== (int)$currentUser['id']) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Non hai accesso a questa chat']);
                exit;
            }

            @set_time_limit(300);
            $marker = chatRepairMarkerPath($chatDirPath);

            if ($action === 'check_chat_repair') {
                if (chatRepairCheckedClean($chatDirPath)) {
                    echo json_encode(['success' => true, 'needsRepair' => 0]);
                    exit;
                }

                $count = scanChatForRepair($chatDirPath, false);

                if ($count === 0) {
                    @file_put_contents($marker, json_encode(['checked_at' => date('c'), 'v' => 3]));
                }

                echo json_encode(['success' => true, 'needsRepair' => $count]);
                exit;
            }

            $ndjsonPath = $chatDirPath . '/messages.ndjson';
            $idxPath = $chatDirPath . '/messages.idx';
            $stamp = date('Ymd_His');

            if (!copy($ndjsonPath, $chatDirPath . '/messages.ndjson.bak.' . $stamp)) {
                throw new Exception('Backup di messages.ndjson fallito, riparazione interrotta.');
            }

            if (file_exists($idxPath) && !copy($idxPath, $chatDirPath . '/messages.idx.bak.' . $stamp)) {
                throw new Exception('Backup di messages.idx fallito, riparazione interrotta.');
            }

            $count = scanChatForRepair($chatDirPath, true);

            if (!rename($chatDirPath . '/.messages.ndjson.repair_tmp', $ndjsonPath)) {
                throw new Exception('Impossibile sostituire messages.ndjson.');
            }

            if (!rename($chatDirPath . '/.messages.idx.repair_tmp', $idxPath)) {
                throw new Exception('Impossibile sostituire messages.idx.');
            }

            @file_put_contents($marker, json_encode(['checked_at' => date('c'), 'v' => 3]));
            unset($meta['leftMembers'], $meta['leftScan'], $meta['activeSenders']);
            $meta['messageCount'] = getMessageCount($chatDirPath);
            atomicWriteJson($chatDirPath . '/chat_meta.json', $meta);
            echo json_encode(['success' => true, 'repaired' => $count]);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }

        exit;
    }

    if ($action === 'debug_members') {
        $chatId = sanitizeId($_GET['id'] ?? '');
        $chatDirPath = $chatId ? getChatDir($baseDir, $currentUser['id'], $chatId) : '';
        header('Content-Type: application/json; charset=utf-8');

        if (!$chatId || !is_dir($chatDirPath)) { echo json_encode(['success' => false, 'error' => 'chat non trovata']); exit; }
        try {
            $meta = getChatMeta($chatDirPath);

            if ((int)($meta['owner_id'] ?? 0) !== (int)$currentUser['id']) { echo json_encode(['success' => false, 'error' => 'accesso negato']); exit; }
            if (!empty($_GET['timeline'])) {
                $tl = []; $lastMsg = []; $cnt = []; $idx = 0; $tsRe2 = waEventTsRegex();
                $fh2 = @fopen($chatDirPath . '/messages.ndjson', 'rb');
                $note = function ($c, $i) use (&$tl) {
                    $r = waLeaveActions($c);

                    foreach ($r['left'] as $n) $tl[waNormName($n)][] = [$i, 'LEFT', mb_substr($c, 0, 90)];

                    foreach ($r['back'] as $n) $tl[waNormName($n)][] = [$i, 'back', mb_substr($c, 0, 90)];
                };

                while ($fh2 && ($line = fgets($fh2)) !== false) {
                    $d = json_decode(rtrim($line, "\n"), true);

                    if (!is_array($d)) continue;
                    $idx++;
                    $snd = trim((string)($d['sender'] ?? '')); $txt = (string)($d['text'] ?? '');

                    if ($snd !== '' && isSystemEventText($snd)) $note($snd, $idx);
                    elseif ($snd !== '' && empty($d['isSystem'])) { $k = waNormName($snd); $lastMsg[$k] = $idx; $cnt[$k] = ($cnt[$k] ?? 0) + 1; }
                    if ((!empty($d['isSystem']) || $snd === '') && $txt !== '' && strlen($txt) <= 600 && (!empty($d['isSystem']) || isSystemEventText($txt))) $note($txt, $idx);

                    if (strpos($txt, "\n") !== false) foreach (explode("\n", $txt) as $ln) {
                        $ln = trim($ln);

                        if ($ln !== '' && strlen($ln) <= 600 && preg_match($tsRe2, $ln)) { $ev = preg_replace($tsRe2, '', $ln, 1); if ($ev && isSystemEventText($ev)) $note($ev, $idx); }
                    }
                }

                if ($fh2) fclose($fh2);
                $out = [];

                foreach ($tl as $k => $evs) {
                    $hasLeft = false; foreach ($evs as $e) if ($e[1] === 'LEFT') $hasLeft = true;

                    if (!$hasLeft) continue;
                    $out[$k] = ['totalMessages' => $idx, 'lastOwnMessageAt' => $lastMsg[$k] ?? null, 'ownMessages' => $cnt[$k] ?? 0, 'events(index,kind,text)' => array_slice($evs, -8)];
                }

                echo json_encode(['success' => true, 'timeline' => $out], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
                exit;
            }

            $kw = '~abbandon|lascia|rimoss|uscit|\bleft\b|remov|salió|saiu|quitt|verlassen|entfernt|eliminad~iu';
            $events = []; $senderCounts = []; $total = 0; $sysCount = 0;
            $fh = @fopen($chatDirPath . '/messages.ndjson', 'rb');
            $tsRe = waEventTsRegex();

            while ($fh && ($line = fgets($fh)) !== false) {
                $d = json_decode(rtrim($line, "\n"), true);

                if (!is_array($d)) continue;
                $total++;
                $snd = trim((string)($d['sender'] ?? ''));
                $txt = (string)($d['text'] ?? '');

                if ($snd !== '') $senderCounts[$snd] = ($senderCounts[$snd] ?? 0) + 1;

                if (!empty($d['isSystem'])) $sysCount++;
                $cands = [];

                if ($snd !== '' && preg_match($kw, $snd)) $cands[] = ['where' => 'sender', 'v' => $snd];

                if ((!empty($d['isSystem']) || $snd === '') && preg_match($kw, $txt)) $cands[] = ['where' => 'system_text', 'v' => $txt];

                if (strpos($txt, "\n") !== false) {
                    foreach (explode("\n", $txt) as $ln) {
                        $ln = trim($ln);

                        if ($ln !== '' && preg_match($tsRe, $ln) && preg_match($kw, $ln)) $cands[] = ['where' => 'embedded', 'v' => $ln];
                    }
                }

                foreach ($cands as $c) {
                    if (count($events) >= 80) break;
                    $ev = $c['where'] === 'embedded' ? preg_replace($tsRe, '', $c['v'], 1) : $c['v'];
                    $events[] = ['where' => $c['where'], 'raw' => mb_substr($c['v'], 0, 160), 'codepoints_nonascii' => preg_match_all('/[^\x20-\x7E]/u', $c['v']), 'parsed' => waLeaveActions((string)$ev)];
                }
            }

            if ($fh) fclose($fh);
            arsort($senderCounts);
            $left = computeLeftMembers($chatDirPath);
            $sendersFiltered = filterMemberSenders(array_keys($senderCounts));
            $leftNorm = array_map('waNormName', $left);
            $stillShown = [];

            foreach ($sendersFiltered as $sn) { if (in_array(waNormName($sn), $leftNorm, true)) $stillShown[] = $sn; }
            echo json_encode([
                'success' => true,
                'messages' => $total, 'systemMessages' => $sysCount,
                'leftMembersComputed' => $left,
                'leftMembersCachedInMeta' => $meta['leftMembers'] ?? null,
                'leftScanVersion' => $meta['leftScan'] ?? null,
                'sendersInMeta' => $meta['senders'] ?? null,
                'sendersFromMessages' => array_slice($sendersFiltered, 0, 100),
                'leftAndInSenders(should be hidden)' => $stillShown,
                'eventsFound' => $events,
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        } catch (Throwable $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }

        exit;
    }

    if ($action === 'get_chat_meta') {
        $chatId = sanitizeId($_GET['id'] ?? '');

        if (!$chatId) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Missing chat ID']);
            exit;
        }

        $chatDirPath = getChatDir($baseDir, $currentUser['id'], $chatId);

        if (!is_dir($chatDirPath) || (!file_exists($chatDirPath . '/messages.json') && !chunkedFormatExists($chatDirPath))) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Chat not found']);
            exit;
        }

        try {
            $meta = getChatMeta($chatDirPath);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Errore nel leggere i metadati della chat: ' . $e->getMessage()]);
            exit;
        }

        if ((int)($meta['owner_id'] ?? 0) !== $currentUser['id']) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Non hai accesso a questa chat']);
            exit;
        }

        $meta['messageCount'] = getMessageCount($chatDirPath);

        if (!isset($meta['messages']) && (!isset($meta['leftMembers']) || (int)($meta['leftScan'] ?? 0) < 4 || !isset($meta['activeSenders']))) {
            try { ensureChatSenderStats($chatDirPath, $meta); } catch (Throwable $e) {}
        }

        $meta['leftMembers'] = mergeLeftManual($meta);

        if (!isset($meta['messages']) && isset($meta['senders']) && is_array($meta['senders'])) {
            $meta['senders'] = filterLeftFromSenders(filterMemberSenders($meta['senders']), $meta['leftMembers'] ?? []);
        }

        if (!empty($meta['photo'])) {
            $meta['photo'] = normalizeMediaUrl($meta['photo']);
        }

        if (isset($meta['participantPhotos'])) {
            $meta['participantPhotos'] = normalizePhotoMap($meta['participantPhotos']);
        }

        unset($meta['mediaFiles']);
        echo json_encode(['success' => true, 'chat' => $meta]);
        exit;
    }

    if ($action === 'get_messages_chunk') {
        $chatId = sanitizeId($_GET['id'] ?? '');

        if (!$chatId) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Missing chat ID']);
            exit;
        }

        $chatDirPath = getChatDir($baseDir, $currentUser['id'], $chatId);

        if (!is_dir($chatDirPath)) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Chat not found']);
            exit;
        }

        try {
            $meta = getChatMeta($chatDirPath);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Errore: ' . $e->getMessage()]);
            exit;
        }

        if ((int)($meta['owner_id'] ?? 0) !== $currentUser['id']) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Non hai accesso a questa chat']);
            exit;
        }

        $total = getMessageCount($chatDirPath);
        $limit = max(1, min((int)($_GET['limit'] ?? 50), 200));

        if (isset($_GET['before_index'])) {
            $beforeIndex = (int)$_GET['before_index'];
            $startIndex = max(0, $beforeIndex - $limit);
            $count = $beforeIndex - $startIndex;
        } elseif (isset($_GET['after_index'])) {
            $afterIndex = (int)$_GET['after_index'];
            $startIndex = $afterIndex + 1;
            $count = $limit;
        } else {
            $startIndex = max(0, $total - $limit);
            $count = $total - $startIndex;
        }

        $messages = readMessagesRange($chatDirPath, $startIndex, $count);

        foreach ($messages as &$m) {
            if (!empty($m['mediaUrl'])) {
                $m['mediaUrl'] = normalizeMediaUrl($m['mediaUrl']);
            }
        }

        unset($m);
        echo json_encode([
            'success' => true,
            'messages' => $messages,
            'startIndex' => $startIndex,
            'endIndex' => $startIndex + count($messages),
            'total' => $total,
            'hasMoreBefore' => $startIndex > 0,
            'hasMoreAfter' => ($startIndex + count($messages)) < $total,
        ]);
        exit;
    }

    if ($action === 'get_active_days_in_month') {
        $chatId = sanitizeId($_GET['id'] ?? '');
        $year = (int)($_GET['year'] ?? 0);
        $month = (int)($_GET['month'] ?? 0);

        if (!$chatId || !$year || !$month) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Parametri mancanti']);
            exit;
        }

        $chatDirPath = getChatDir($baseDir, $currentUser['id'], $chatId);

        if (!is_dir($chatDirPath)) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Chat not found']);
            exit;
        }

        try {
            $meta = getChatMeta($chatDirPath);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Errore: ' . $e->getMessage()]);
            exit;
        }

        if ((int)($meta['owner_id'] ?? 0) !== $currentUser['id']) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Non hai accesso a questa chat']);
            exit;
        }

        $monthStart = mktime(0, 0, 0, $month, 1, $year);
        $monthEnd = mktime(0, 0, 0, $month + 1, 1, $year);
        $days = [];
        $ndjsonPath = $chatDirPath . '/messages.ndjson';
        $fh = fopen($ndjsonPath, 'rb');

        while (($line = fgets($fh)) !== false) {
            $line = rtrim($line, "\n");

            if ($line === '') continue;
            $decoded = json_decode($line, true);

            if ($decoded && isset($decoded['timestamp'])) {
                $ts = strtotime($decoded['timestamp']);

                if ($ts !== false && $ts >= $monthStart && $ts < $monthEnd) {
                    $day = (int)date('j', $ts);

                    if (!in_array($day, $days, true)) {
                        $days[] = $day;
                    }
                }
            }
        }

        fclose($fh);
        echo json_encode(['success' => true, 'days' => $days]);
        exit;
    }

    if ($action === 'find_message_by_date') {
        $chatId = sanitizeId($_GET['id'] ?? '');
        $dateStr = $_GET['date'] ?? '';

        if (!$chatId || $dateStr === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Parametri mancanti']);
            exit;
        }

        $chatDirPath = getChatDir($baseDir, $currentUser['id'], $chatId);

        if (!is_dir($chatDirPath)) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Chat not found']);
            exit;
        }

        try {
            $meta = getChatMeta($chatDirPath);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Errore: ' . $e->getMessage()]);
            exit;
        }

        if ((int)($meta['owner_id'] ?? 0) !== $currentUser['id']) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Non hai accesso a questa chat']);
            exit;
        }

        $targetTs = strtotime($dateStr . ' 00:00:00');
        $nextDayTs = $targetTs + 86400;
        $ndjsonPath = $chatDirPath . '/messages.ndjson';
        $found = null;
        $foundIndex = null;
        $fh = fopen($ndjsonPath, 'rb');
        $i = 0;

        while (($line = fgets($fh)) !== false) {
            $line = rtrim($line, "\n");

            if ($line !== '') {
                $decoded = json_decode($line, true);

                if ($decoded && isset($decoded['timestamp'])) {
                    $msgTs = strtotime($decoded['timestamp']);

                    if ($msgTs !== false && $msgTs >= $targetTs && $msgTs < $nextDayTs) {
                        $found = $decoded;
                        $foundIndex = $i;
                        break;
                    }
                }
            }

            $i++;
        }

        fclose($fh);
        echo json_encode(['success' => true, 'messageId' => $found ? $found['id'] : null, 'index' => $foundIndex]);
        exit;
    }

    if ($action === 'find_message_index') {
        $chatId = sanitizeId($_GET['id'] ?? '');
        $messageId = $_GET['message_id'] ?? '';

        if (!$chatId || $messageId === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Parametri mancanti']);
            exit;
        }

        $chatDirPath = getChatDir($baseDir, $currentUser['id'], $chatId);

        if (!is_dir($chatDirPath)) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Chat not found']);
            exit;
        }

        try {
            $meta = getChatMeta($chatDirPath);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Errore: ' . $e->getMessage()]);
            exit;
        }

        if ((int)($meta['owner_id'] ?? 0) !== $currentUser['id']) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Non hai accesso a questa chat']);
            exit;
        }

        $ndjsonPath = $chatDirPath . '/messages.ndjson';
        $index = null;
        $fh = fopen($ndjsonPath, 'rb');
        $i = 0;

        while (($line = fgets($fh)) !== false) {
            $line = rtrim($line, "\n");

            if ($line !== '') {
                $decoded = json_decode($line, true);

                if ($decoded && ($decoded['id'] ?? null) === $messageId) {
                    $index = $i;
                    break;
                }
            }

            $i++;
        }

        fclose($fh);
        echo json_encode(['success' => true, 'index' => $index]);
        exit;
    }

    if ($action === 'update_message') {
        $input = json_decode(file_get_contents('php://input'), true);
        $chatId = sanitizeId($input['id'] ?? '');
        $messageIndex = isset($input['index']) ? (int)$input['index'] : null;
        $updates = $input['updates'] ?? null;

        if (!$chatId || $messageIndex === null || !is_array($updates)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Parametri mancanti']);
            exit;
        }

        $chatDirPath = getChatDir($baseDir, $currentUser['id'], $chatId);

        if (!chunkedFormatExists($chatDirPath)) {
            migrateToChunkedFormat($chatDirPath);
        }

        try {
            $meta = getChatMeta($chatDirPath);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Errore: ' . $e->getMessage()]);
            exit;
        }

        if ((int)($meta['owner_id'] ?? 0) !== $currentUser['id']) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Non hai accesso a questa chat']);
            exit;
        }

        $allowedFields = ['isFavorite'];
        $sanitizedUpdates = array_intersect_key($updates, array_flip($allowedFields));

        try {
            $updatedMessage = updateMessageAtIndex($chatDirPath, $messageIndex, function ($msg) use ($sanitizedUpdates) {
                foreach ($sanitizedUpdates as $k => $v) {
                    $msg[$k] = $v;
                }

                return $msg;
            });
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Errore aggiornamento messaggio: ' . $e->getMessage()]);
            exit;
        }

        if (array_key_exists('isFavorite', $sanitizedUpdates)) {
            updateStarredForMessage($chatDirPath, $updatedMessage);
        }

        echo json_encode(['success' => true, 'message' => $updatedMessage]);
        exit;
    }

    if ($action === 'get_transcripts' || $action === 'save_transcript') {
        $isSave = ($action === 'save_transcript');
        $input = [];

        if ($isSave) {
            $input = json_decode(file_get_contents('php://input'), true);

            if (!is_array($input)) {
                $input = [];
            }
        }

        $chatId = sanitizeId($isSave ? ($input['id'] ?? '') : ($_GET['id'] ?? ''));

        if (!$chatId) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Parametri mancanti']);
            exit;
        }

        $chatDirPath = getChatDir($baseDir, $currentUser['id'], $chatId);

        if (!is_dir($chatDirPath)) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Chat not found']);
            exit;
        }

        try {
            $meta = getChatMeta($chatDirPath);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Errore: ' . $e->getMessage()]);
            exit;
        }

        if ((int)($meta['owner_id'] ?? 0) !== $currentUser['id']) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Non hai accesso a questa chat']);
            exit;
        }

        if (!$isSave) {
            $map = [];
            $empty = [];

            foreach (loadChatTranscripts($chatDirPath) as $id => $item) {
                $text = is_array($item) ? (string)($item['text'] ?? '') : '';

                if ($text === '') {
                    $empty[] = (string)$id;
                } else {
                    $map[(string)$id] = $text;
                }
            }

            echo json_encode(['success' => true, 'transcripts' => (object)$map, 'empty' => $empty]);
            exit;
        }

        $messageId = trim((string)($input['message_id'] ?? ''));

        if ($messageId === '' || strlen($messageId) > 200) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'message_id non valido']);
            exit;
        }

        $text = trim((string)($input['text'] ?? ''));

        if (function_exists('mb_substr')) {
            $text = mb_substr($text, 0, 20000, 'UTF-8');
        } else {
            $text = substr($text, 0, 20000);
        }

        $lang = strtolower((string)($input['lang'] ?? ''));

        if (!preg_match('/^[a-z]{2}$/', $lang)) {
            $lang = '';
        }

        if (!saveChatTranscript($chatDirPath, $messageId, $text, $lang)) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Impossibile salvare la trascrizione']);
            exit;
        }

        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'search_messages') {
        $chatId = sanitizeId($_GET['id'] ?? '');
        $query = trim($_GET['q'] ?? '');

        if (!$chatId || $query === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Parametri mancanti']);
            exit;
        }

        $chatDirPath = getChatDir($baseDir, $currentUser['id'], $chatId);

        if (!is_dir($chatDirPath)) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Chat not found']);
            exit;
        }

        try {
            $meta = getChatMeta($chatDirPath);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Errore: ' . $e->getMessage()]);
            exit;
        }

        if ((int)($meta['owner_id'] ?? 0) !== $currentUser['id']) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Non hai accesso a questa chat']);
            exit;
        }

        $results = searchMessagesInChat($chatDirPath, $query);

        foreach ($results as &$r) {
            if (!empty($r['mediaUrl'])) {
                $r['mediaUrl'] = normalizeMediaUrl($r['mediaUrl']);
            }
        }

        unset($r);
        echo json_encode(['success' => true, 'results' => $results]);
        exit;
    }

    if ($action === 'get') {
        $chatId = sanitizeId($_GET['id'] ?? '');

        if (!$chatId) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Missing chat ID']);
            exit;
        }

        $chatDirPath = getChatDir($baseDir, $currentUser['id'], $chatId);
        $jsonFile = $chatDirPath . '/messages.json';

        if (!file_exists($jsonFile)) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Chat not found']);
            exit;
        }

        $data = json_decode(file_get_contents($jsonFile), true);

        if ((int)($data['owner_id'] ?? 0) !== $currentUser['id']) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Non hai accesso a questa chat']);
            exit;
        }

        echo json_encode(['success' => true, 'chat' => normalizeChatMediaUrls($data)]);
        exit;
    }

    if ($action === 'save') {
        $input = json_decode(file_get_contents('php://input'), true);

        if (!$input || !isset($input['id'])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Invalid data']);
            exit;
        }

        $chatId = sanitizeId($input['id']);
        $chatDirPath = getChatDir($baseDir, $currentUser['id'], $chatId);

        if (chunkedFormatExists($chatDirPath)) {
            try {
                $meta = getChatMeta($chatDirPath);
            } catch (Exception $e) {
                http_response_code(500);
                echo json_encode(['success' => false, 'error' => 'Errore: ' . $e->getMessage()]);
                exit;
            }

            if ((int)($meta['owner_id'] ?? 0) !== $currentUser['id']) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Non hai accesso a questa chat']);
                exit;
            }

            if (isset($input['name'])) $meta['name'] = $input['name'];

            if (array_key_exists('photo', $input)) $meta['photo'] = $input['photo'];

            if (isset($input['pinned'])) $meta['pinned'] = $input['pinned'];

            if (array_key_exists('theme', $input)) $meta['theme'] = $input['theme'];
            applyGroupFields($meta, $input, $fpDir);
            atomicWriteJson($chatDirPath . '/chat_meta.json', $meta);
            $meta['messageCount'] = getMessageCount($chatDirPath);
            unset($meta['mediaFiles']);
            echo json_encode(['success' => true, 'chat' => $meta]);
            exit;
        }

        $jsonFile = $chatDirPath . '/messages.json';

        if (!file_exists($jsonFile)) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Chat not found']);
            exit;
        }

        $current = json_decode(file_get_contents($jsonFile), true);

        if (!$current) $current = [];

        if ((int)($current['owner_id'] ?? 0) !== $currentUser['id']) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Non hai accesso a questa chat']);
            exit;
        }

        if (isset($input['name'])) $current['name'] = $input['name'];

        if (array_key_exists('photo', $input)) $current['photo'] = $input['photo'];

        if (isset($input['pinned'])) $current['pinned'] = $input['pinned'];

        if (array_key_exists('theme', $input)) $current['theme'] = $input['theme'];
        applyGroupFields($current, $input, $fpDir);

        if (isset($input['messages'])) {
            $current['messages'] = $input['messages'];
            $starred = array_values(array_filter($input['messages'], function ($m) {
                return !empty($m['isFavorite']);
            }));

            $starredPath = dirname($jsonFile) . '/starred.json';

            if (empty($starred)) {
                @unlink($starredPath);
            } else {
                atomicWriteJson($starredPath, $starred);
            }
        }

        file_put_contents($jsonFile, json_encode($current, JSON_PRETTY_PRINT));
        echo json_encode(['success' => true, 'chat' => $current]);
        exit;
    }

    if ($action === 'set_left_manual') {
        $input = json_decode(file_get_contents('php://input'), true);

        if (!$input || !isset($input['id']) || !isset($input['name'])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Invalid data']);
            exit;
        }

        $chatId = sanitizeId($input['id']);
        $name = trim((string)$input['name']);
        $markLeft = !array_key_exists('left', $input) || !empty($input['left']);
        $chatDirPath = getChatDir($baseDir, $currentUser['id'], $chatId);

        if ($name === '' || !chunkedFormatExists($chatDirPath)) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Chat not found']);
            exit;
        }

        try {
            $meta = getChatMeta($chatDirPath);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Errore: ' . $e->getMessage()]);
            exit;
        }

        if ((int)($meta['owner_id'] ?? 0) !== $currentUser['id']) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Non hai accesso a questa chat']);
            exit;
        }

        $key = waNormName($name);
        $list = [];

        foreach ((array)($meta['leftManual'] ?? []) as $n) {
            if (is_string($n) && waNormName($n) !== $key) $list[] = $n;
        }

        if ($markLeft && $key !== '') $list[] = $name;
        $meta['leftManual'] = array_values($list);
        atomicWriteJson($chatDirPath . '/chat_meta.json', $meta);
        echo json_encode(['success' => true, 'leftManual' => $meta['leftManual'], 'leftMembers' => mergeLeftManual($meta)]);
        exit;
    }

    if ($action === 'set_identity') {
        $input = json_decode(file_get_contents('php://input'), true);

        if (!$input || !isset($input['id']) || !isset($input['name'])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Invalid data']);
            exit;
        }

        $chatId = sanitizeId($input['id']);
        $name = trim($input['name']);
        $chatDirPath = getChatDir($baseDir, $currentUser['id'], $chatId);

        if (chunkedFormatExists($chatDirPath)) {
            try {
                $meta = getChatMeta($chatDirPath);
            } catch (Exception $e) {
                http_response_code(500);
                echo json_encode(['success' => false, 'error' => 'Errore: ' . $e->getMessage()]);
                exit;
            }

            if ((int)($meta['owner_id'] ?? 0) !== $currentUser['id']) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Non hai accesso a questa chat']);
                exit;
            }

            $ndjsonPath = $chatDirPath . '/messages.ndjson';
            $tmpPath = $chatDirPath . '/.messages.ndjson.identityupdate';
            $inFh = fopen($ndjsonPath, 'rb');
            $outFh = fopen($tmpPath, 'wb');
            $newIdxPath = $chatDirPath . '/.messages.idx.identityupdate';
            $idxFh = fopen($newIdxPath, 'wb');
            $offset = 0;

            while (($line = fgets($inFh)) !== false) {
                $trimmed = rtrim($line, "\n");

                if ($trimmed !== '') {
                    $msg = json_decode($trimmed, true);

                    if ($msg !== null) {
                        $msg['isMine'] = (trim($msg['sender'] ?? '') === $name);
                        $trimmed = json_encode($msg);
                    }
                }

                fwrite($idxFh, pack('J', $offset));
                $outLine = $trimmed . "\n";
                fwrite($outFh, $outLine);
                $offset += strlen($outLine);
            }

            fclose($inFh);
            fclose($outFh);
            fclose($idxFh);
            rename($tmpPath, $ndjsonPath);
            rename($newIdxPath, $chatDirPath . '/messages.idx');
            $meta['messageCount'] = getMessageCount($chatDirPath);
            unset($meta['mediaFiles']);
            echo json_encode(['success' => true, 'chat' => $meta]);
            exit;
        }

        $jsonFile = $chatDirPath . '/messages.json';

        if (!file_exists($jsonFile)) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Chat not found']);
            exit;
        }

        $current = json_decode(file_get_contents($jsonFile), true);

        if (!$current) $current = [];

        if ((int)($current['owner_id'] ?? 0) !== $currentUser['id']) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Non hai accesso a questa chat']);
            exit;
        }

        if (isset($current['messages']) && is_array($current['messages'])) {
            foreach ($current['messages'] as &$msg) {
                $msg['isMine'] = (trim($msg['sender'] ?? '') === $name);
            }

            unset($msg);
        }

        file_put_contents($jsonFile, json_encode($current, JSON_PRETTY_PRINT));
        echo json_encode(['success' => true, 'chat' => $current]);
        exit;
    }

    if ($action === 'delete') {
        $chatId = sanitizeId($_GET['id'] ?? '');

        if (!$chatId) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Missing chat ID']);
            exit;
        }

        $dir = getChatDir($baseDir, $currentUser['id'], $chatId);

        if (!file_exists($dir)) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Chat not found']);
            exit;
        }

        $jsonFile = $dir . '/messages.json';
        $chatData = null;

        if (file_exists($jsonFile)) {
            $chatData = json_decode(file_get_contents($jsonFile), true);

            if ((int)($chatData['owner_id'] ?? 0) !== $currentUser['id']) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Non hai accesso a questa chat']);
                exit;
            }
        }

        $deletionErrors = [];

        if ($chatData && !empty($chatData['mediaFiles']) && is_array($chatData['mediaFiles'])) {
            foreach ($chatData['mediaFiles'] as $mf) {
                if (empty($mf['storage_account_id'])) {
                    continue;
                }

                $deleteKey = !empty($mf['storage_file_id']) ? $mf['storage_file_id'] : ($mf['storage_path'] ?? null);

                if (!$deleteKey) {
                    continue;
                }

                try {
                    $mediaProvider = $storageManager->getProviderById($mf['storage_account_id']);

                    if ($mediaProvider) {
                        $mediaProvider->delete($deleteKey);
                    }
                } catch (Exception $e) {
                    $deletionErrors[] = $mf['name'] . ': ' . $e->getMessage();
                }
            }
        }

        try {
            $db = Database::getInstance()->getPDO();
            $stmt = $db->prepare("SELECT DISTINCT storage_account_id, storage_path, storage_file_id FROM uploaded_files WHERE chat_id = ?");
            $stmt->execute([$chatId]);

            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                try {
                    $originalProvider = $storageManager->getProviderById($row['storage_account_id']);

                    if ($originalProvider) {
                        $deleteKey = !empty($row['storage_file_id']) ? $row['storage_file_id'] : $row['storage_path'];
                        $originalProvider->delete($deleteKey);
                    }
                } catch (Exception $e) {
                    $deletionErrors[] = 'file originale: ' . $e->getMessage();
                }
            }

            $del = $db->prepare("DELETE FROM uploaded_files WHERE chat_id = ?");
            $del->execute([$chatId]);
        } catch (Exception $e) {
            $deletionErrors[] = 'pulizia database: ' . $e->getMessage();
        }

        foreach ($storageManager->deleteChatStorage($currentUser['id'], $chatId) as $storageErr) {
            $deletionErrors[] = $storageErr;
        }

        $fsErrors = [];
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($files as $file) {
            $realPath = $file->getRealPath();

            if ($file->isDir()) {
                if (!@rmdir($realPath)) { $fsErrors[] = $realPath; }
            } else {
                if (!@unlink($realPath)) { $fsErrors[] = $realPath; }
            }
        }

        if (!@rmdir($dir)) { $fsErrors[] = $dir; }
        if (!empty($fsErrors)) {
            error_log('delete chat ' . $chatId . ': impossibile rimuovere completamente ' . $dir . ' - elementi rimasti: ' . implode(', ', $fsErrors));
            http_response_code(500);
            echo json_encode([
                'success' => false,
                'error' => 'Impossibile eliminare completamente la chat dal server (alcuni file non sono stati rimossi). Riprova.',
                'deletion_warnings' => $deletionErrors ?: null,
            ]);
            exit;
        }

        echo json_encode(['success' => true, 'deletion_warnings' => $deletionErrors ?: null]);
        exit;
    }

    if ($action === 'upload') {
        if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Nessun file ricevuto o errore upload (codice ' . ($_FILES['file']['error'] ?? 'n/a') . ')']);
            exit;
        }

        $file = $_FILES['file'];
        $originalName = pathinfo($file['name'], PATHINFO_FILENAME);
        $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $safeName = safeBaseName($originalName);
        $userDir = $baseDir . '/' . $currentUser['id'];

        if (!is_dir($userDir)) {
            mkdir($userDir, 0777, true);
        }

        $chatId = generateUniqueChatId($userDir, $safeName);
        $chatDir = $userDir . '/' . $chatId;
        mkdir($chatDir, 0777, true);

        try {
            if ($extension === 'zip') {
                if (!class_exists('ZipArchive')) {
                    throw new Exception('Estensione PHP "zip" non disponibile su questo hosting. Contatta il supporto Altervista per abilitarla, oppure carica direttamente il file .txt della chat esportata.');
                }

                $zipPath = $chatDir . '/original.zip';

                if (!move_uploaded_file($file['tmp_name'], $zipPath)) {
                    throw new Exception('Impossibile salvare il file zip');
                }

                $zip = new ZipArchive();

                if ($zip->open($zipPath) !== true) {
                    throw new Exception('Impossibile aprire il file zip (file corrotto o non valido)');
                }

                $zip->extractTo($chatDir);
                $zip->close();
                unlink($zipPath);
            } elseif ($extension === 'txt') {
                if (!move_uploaded_file($file['tmp_name'], $chatDir . '/' . basename($file['name']))) {
                    throw new Exception('Impossibile salvare il file di testo');
                }
            } else {
                throw new Exception('Formato file non supportato: usa un .zip esportato o un file .txt');
            }

            $txtPath = findTxtFile($chatDir);

            if (!$txtPath) {
                throw new Exception('Nessun file di testo trovato nella chat esportata');
            }

            $content = file_get_contents($txtPath);
            $messages = parseWhatsAppChat($content);

            if (empty($messages)) {
                throw new Exception('Nessun messaggio riconosciuto nel file. Formato non supportato.');
            }

            applyOwnerIdentityToMessages($messages, $currentUser['username'] ?? '');
            $mediaFiles = findMediaFiles($chatDir);

            if (!empty($mediaFiles)) {
                foreach ($mediaFiles as &$mf) {
                    $destinationPath = 'users/' . $currentUser['id'] . '/chats/' . $chatId . '/media/' . basename($mf['path']);

                    try {
                        $uploadResult = $storageManager->uploadWithFallback(
                            $mf['path'],
                            $destinationPath,
                            $chatId,
                            null
                        );
                        $mf['storage_provider'] = $uploadResult['provider'];
                        $mf['storage_account_id'] = $uploadResult['storage_account_id'];
                        $mf['storage_path'] = $uploadResult['storage_path'];
                        $mf['storage_file_id'] = $uploadResult['storage_file_id'];
                        $mf['url'] = getScriptDir() . '/api.php?action=get_media&chat_id=' . urlencode($chatId)
                            . '&file=' . urlencode(basename($mf['path']));
                        unlink($mf['path']);
                    } catch (Exception $e) {
                        error_log("upload: impossibile caricare media '{$mf['name']}' su storage esterno, tenuto in locale: " . $e->getMessage());
                        $mf['url'] = toPublicUrl($mf['path']);
                    }
                }

                unset($mf);
            }

            foreach ($mediaFiles as &$mf) {
                if (!isset($mf['url'])) {
                    $mf['url'] = toPublicUrl($mf['path']);
                }
            }

            unset($mf);
            attachMediaToMessagesReal($messages, $mediaFiles);
            $messages = dropPhantomEmptyMessages($messages);
            $messages = repairImportedMessages($messages);
            $senders = extractSenders($messages);

            if (count($senders) >= 2) {
                $defaultName = implode(', ', $senders);
            } elseif (count($senders) === 1) {
                $defaultName = $senders[0];
            } else {
                $defaultName = $originalName ?: 'Chat importata';
            }

            $chatData = [
                'owner_id' => $currentUser['id'],
                'name' => $defaultName,
                'photo' => null,
                'pinned' => false,
                'theme' => null,
                'messages' => $messages,
                'mediaFiles' => $mediaFiles,
                'createdAt' => (new DateTime())->format('c'),
            ];
            atomicWriteJson($chatDir . '/messages.json', $chatData);
            echo json_encode([
                'success' => true,
                'chatId' => $chatId,
                'chat' => $chatData,
                'senders' => $senders,
            ]);
        } catch (Exception $e) {
            deleteDirRecursive($chatDir);
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }

        exit;
    }

    if ($action === 'get_media_url') {



        header('Cache-Control: no-store');
        $chatId = sanitizeId($_GET['chat_id'] ?? '');
        $fileName = basename($_GET['file'] ?? '');

        if (!$chatId || !$fileName) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Parametri mancanti: chat_id, file']);
            exit;
        }

        $chatDirPath = getChatDir($baseDir, $currentUser['id'], $chatId);

        if (!is_dir($chatDirPath) || (!file_exists($chatDirPath . '/messages.json') && !chunkedFormatExists($chatDirPath))) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Chat non trovata']);
            exit;
        }

        try {
            $chatData = getChatMeta($chatDirPath);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Errore nel leggere i metadati della chat']);
            exit;
        }

        if ((int)($chatData['owner_id'] ?? 0) !== $currentUser['id']) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Non hai accesso a questa chat']);
            exit;
        }

        $mediaEntry = null;

        foreach (($chatData['mediaFiles'] ?? []) as $mf) {
            if (basename($mf['path'] ?? '') === $fileName || ($mf['name'] ?? '') === $fileName) {
                $mediaEntry = $mf;
                break;
            }
        }

        if (!$mediaEntry || empty($mediaEntry['storage_account_id'])) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Media non trovato o non su storage esterno']);
            exit;
        }

        $provider = $storageManager->getProviderById($mediaEntry['storage_account_id']);

        if (!$provider) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Provider di storage non disponibile']);
            exit;
        }

        $objectKey = !empty($mediaEntry['storage_file_id'])
            ? $mediaEntry['storage_file_id']
            : $mediaEntry['storage_path'];


        $mediaSize = null;
        try {
            $dbSz = Database::getInstance()->getPDO();
            $szStmt = $dbSz->prepare("SELECT size FROM uploaded_files WHERE chat_id = ? AND storage_path = ? ORDER BY id DESC LIMIT 1");
            $szStmt->execute([$chatId, $mediaEntry['storage_path']]);
            $szVal = $szStmt->fetchColumn();
            if ($szVal !== false && (int)$szVal > 0) {
                $mediaSize = (int)$szVal;
            }
        } catch (Throwable $ignore) {}

        $contentType = mimeTypeForExtension(pathinfo($fileName, PATHINFO_EXTENSION));

        $canSign = method_exists($provider, 'generatePresignedGetUrl')
            && $provider->getProviderName() === 'backblaze'
            && !$storageManager->isAccountCapped($provider->getAccountId());

        if (!$canSign) {
            echo json_encode(['success' => true, 'direct' => false, 'size' => $mediaSize, 'content_type' => $contentType]);
            exit;
        }

        $expiresIn = 3600;

        try {
            $signedUrl = $provider->generatePresignedGetUrl($objectKey, $expiresIn);
        } catch (Throwable $e) {
            error_log("get_media_url[$chatId]: firma fallita per '$fileName': " . $e->getMessage());
            echo json_encode(['success' => true, 'direct' => false, 'size' => $mediaSize, 'content_type' => $contentType]);
            exit;
        }

        echo json_encode([
            'success' => true,
            'direct' => true,
            'url' => $signedUrl,
            'expires_in' => $expiresIn,
            'size' => $mediaSize,
            'content_type' => $contentType,
        ]);
        exit;
    }

    if ($action === 'get_media') {
        $chatId = sanitizeId($_GET['chat_id'] ?? '');
        $fileName = basename($_GET['file'] ?? '');

        if (!$chatId || !$fileName) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Parametri mancanti: chat_id, file']);
            exit;
        }

        $chatDirPath = getChatDir($baseDir, $currentUser['id'], $chatId);

        if (!is_dir($chatDirPath) || (!file_exists($chatDirPath . '/messages.json') && !chunkedFormatExists($chatDirPath))) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Chat non trovata']);
            exit;
        }

        try {
            $chatData = getChatMeta($chatDirPath);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Errore nel leggere i metadati della chat: ' . $e->getMessage()]);
            exit;
        }

        if ((int)($chatData['owner_id'] ?? 0) !== $currentUser['id']) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Non hai accesso a questa chat']);
            exit;
        }

        $mediaEntry = null;

        foreach (($chatData['mediaFiles'] ?? []) as $mf) {
            if (basename($mf['path'] ?? '') === $fileName || ($mf['name'] ?? '') === $fileName) {
                $mediaEntry = $mf;
                break;
            }
        }

        if (!$mediaEntry || empty($mediaEntry['storage_account_id'])) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Media non trovato o non su storage esterno']);
            exit;
        }

        $provider = $storageManager->getProviderById($mediaEntry['storage_account_id']);

        if (!$provider) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Provider di storage non disponibile']);
            exit;
        }

        $downloadKey = !empty($mediaEntry['storage_file_id'])
            ? $mediaEntry['storage_file_id']
            : $mediaEntry['storage_path'];
        $mediaEtag = '"' . md5($chatId . '|' . $downloadKey) . '"';

        if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim($_SERVER['HTTP_IF_NONE_MATCH']) === $mediaEtag) {
            http_response_code(304);
            header('ETag: ' . $mediaEtag);
            header('Cache-Control: private, max-age=31536000, immutable');
            exit;
        }

        $isPatrins = $provider->getProviderName() === 'patrins';
        $mediaSlotHandle = null;
        $mediaMaxConcurrent = 3;
        $mediaSlotDeadline = microtime(true) + 6;
        $slotLockUsable = true;
        $mediaT0 = microtime(true);
        $mediaTraceFile = revivoTempDir() . '/media_trace.log';
        $mediaTrace = function ($message) use ($mediaTraceFile, $chatId, $fileName) {
            if (is_file($mediaTraceFile) && @filesize($mediaTraceFile) > 262144) {
                @file_put_contents($mediaTraceFile, '');
            }

            @file_put_contents(
                $mediaTraceFile,
                date('c') . ' pid=' . (function_exists('getmypid') ? getmypid() : 0) . ' ' . $chatId . '/' . $fileName . ' ' . $message . "\n",
                FILE_APPEND | LOCK_EX
            );
        };
        $mediaTrace('start');

        while ($mediaSlotHandle === null && microtime(true) < $mediaSlotDeadline) {
            $lockFilesOpened = 0;

            for ($slot = 0; $slot < $mediaMaxConcurrent; $slot++) {
                $fh = @fopen(revivoTempDir() . '/slot_media_' . $slot . '.lock', 'c');

                if ($fh) {
                    $lockFilesOpened++;

                    if (flock($fh, LOCK_EX | LOCK_NB)) {
                        $mediaSlotHandle = $fh;
                        break;
                    }

                    fclose($fh);
                }
            }

            if ($lockFilesOpened === 0) {
                $slotLockUsable = false;
                break;
            }

            if ($mediaSlotHandle === null) usleep(150000);
        }

        if ($mediaSlotHandle === null && $slotLockUsable) {
            $mediaTrace('busy: nessuno slot libero dopo ' . round(microtime(true) - $mediaT0, 1) . 's');
            http_response_code(503);
            header('Retry-After: 2');
            header('X-Media-Error: busy');
            header('Content-Type: ' . ($mediaEntry['mediaType'] === 'video' ? 'video/mp4' : 'image/png'));
            header('Content-Length: 0');
            exit;
        }

        $mediaTrace('slot ok dopo ' . round(microtime(true) - $mediaT0, 1) . 's' . ($slotLockUsable ? '' : ' (file di lock non utilizzabili, procedo senza limite)'));

        $tmpPath = revivoTempDir() . '/media_' . uniqid();
        register_shutdown_function(function() use ($tmpPath) {
            if (is_file($tmpPath)) {
                @unlink($tmpPath);
            }
        });

        foreach (glob(revivoTempDir() . '/media_*') as $orphan) {
            if (is_file($orphan) && (time() - filemtime($orphan)) > 600) {
                @unlink($orphan);
            }
        }

        $downloadError = null;
        $maxAttempts = 2;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $provider->download($downloadKey, $tmpPath, 45);
                $downloadError = null;
                $mediaTrace('download ok ' . (is_file($tmpPath) ? filesize($tmpPath) : 0) . ' byte, account ' . $mediaEntry['storage_account_id'] . ', totale ' . round(microtime(true) - $mediaT0, 1) . 's');
                break;
            } catch (Throwable $e) {
                $downloadError = $e;
                @unlink($tmpPath);
                error_log("get_media[$chatId]: tentativo $attempt/$maxAttempts fallito per '$fileName' (account {$mediaEntry['storage_account_id']}): " . $e->getMessage());
                $mediaTrace('download KO tentativo ' . $attempt . ', account ' . $mediaEntry['storage_account_id'] . ', dopo ' . round(microtime(true) - $mediaT0, 1) . 's: ' . $e->getMessage());

                if ($attempt < $maxAttempts && !isCapExceededError($e)) {
                    usleep(300000);
                    continue;
                }

                break;
            }
        }

        if ($mediaSlotHandle) {
            flock($mediaSlotHandle, LOCK_UN);
            fclose($mediaSlotHandle);
            $mediaSlotHandle = null;
        }

        if ($downloadError !== null) {
            http_response_code(502);
            header('X-Media-Detail: acc=' . $mediaEntry['storage_account_id'] . ' key=' . substr(preg_replace('/[^\x20-\x7E]/', '', (string)$downloadKey), 0, 120) . ' err=' . substr(preg_replace('/[^\x20-\x7E]/', '', $downloadError->getMessage()), 0, 160));
            header('X-Media-Error: ' . (isCapExceededError($downloadError) ? 'cap_exceeded' : 'download_failed'));
            header('Content-Type: ' . ($mediaEntry['mediaType'] === 'video' ? 'video/mp4' : 'image/png'));
            header('Content-Length: 0');
            exit;
        }

        $mediaTrace('invio al client');

        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        serveFileWithRangeSupport($tmpPath, [
            'Cache-Control: private, max-age=31536000, immutable',
            'ETag: ' . $mediaEtag,
        ], $fileName);
        unlink($tmpPath);
        exit;
    }

    if ($action === 'sticker_hashes') {
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $chatId = sanitizeId($input['chat_id'] ?? ($_GET['chat_id'] ?? ''));

        if (!$chatId) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Parametro mancante: chat_id']);
            exit;
        }

        $chatDirPath = getChatDir($baseDir, $currentUser['id'], $chatId);

        if (!is_dir($chatDirPath) || (!file_exists($chatDirPath . '/messages.json') && !chunkedFormatExists($chatDirPath))) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Chat non trovata']);
            exit;
        }

        try {
            $chatData = getChatMeta($chatDirPath);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Errore nel leggere i metadati della chat: ' . $e->getMessage()]);
            exit;
        }

        if ((int)($chatData['owner_id'] ?? 0) !== $currentUser['id']) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Non hai accesso a questa chat']);
            exit;
        }

        @set_time_limit(60);
        $wantAll = !empty($input['all']);
        $computeNames = (isset($input['compute']) && is_array($input['compute'])) ? array_slice($input['compute'], 0, 40) : [];
        $mediaList = (isset($chatData['mediaFiles']) && is_array($chatData['mediaFiles'])) ? $chatData['mediaFiles'] : [];
        $byName = [];

        foreach ($mediaList as $i => $mf) {
            if (strtolower($mf['type'] ?? '') !== 'webp') continue;
            $byName[$mf['name'] ?? ''] = $i;
            $bn = basename($mf['path'] ?? ($mf['storage_path'] ?? ''));

            if ($bn !== '') $byName[$bn] = $i;
        }

        $computed = [];
        $already = [];
        $failed = [];
        $capExceeded = false;
        $budgetEnd = microtime(true) + 22;
        $providers = [];

        foreach ($computeNames as $nm) {
            if ($capExceeded || microtime(true) > $budgetEnd) break;
            $nm = basename((string)$nm);

            if ($nm === '' || !isset($byName[$nm])) { $failed[] = $nm; continue; }
            $i = $byName[$nm];
            $mf = $mediaList[$i];

            if (!empty($mf['contentHash'])) { $already[$nm] = $mf['contentHash']; continue; }
            if (isset($computed[$i])) { $already[$nm] = $computed[$i]; continue; }
            if (empty($mf['storage_account_id'])) { $failed[] = $nm; continue; }
            $accId = $mf['storage_account_id'];

            if (!array_key_exists($accId, $providers)) {
                $providers[$accId] = $storageManager->getProviderById($accId);
            }

            $prov = $providers[$accId];
            $key = !empty($mf['storage_file_id']) ? $mf['storage_file_id'] : ($mf['storage_path'] ?? '');

            if (!$prov || $key === '') { $failed[] = $nm; continue; }
            $slotHandle = null;
            $slotDeadline = microtime(true) + 15;

            while ($slotHandle === null && microtime(true) < $slotDeadline) {
                for ($slotN = 0; $slotN < 3; $slotN++) {
                    $fh = @fopen(revivoTempDir() . '/slot_media_' . $slotN . '.lock', 'c');

                    if ($fh && flock($fh, LOCK_EX | LOCK_NB)) { $slotHandle = $fh; break; }
                    if ($fh) fclose($fh);
                }

                if ($slotHandle === null) usleep(150000);
            }

            $tmpHashPath = revivoTempDir() . '/media_hash_' . uniqid();

            try {
                $prov->download($key, $tmpHashPath, 30);
                $h = @md5_file($tmpHashPath);

                if ($h) { $computed[$i] = $h; } else { $failed[] = $nm; }
            } catch (Exception $e) {
                if (isCapExceededError($e)) {
                    $capExceeded = true;
                } else {
                    $failed[] = $nm;
                }

                error_log("sticker_hashes[$chatId]: '$nm' non hashabile: " . $e->getMessage());
            }

            @unlink($tmpHashPath);

            if ($slotHandle) { flock($slotHandle, LOCK_UN); fclose($slotHandle); }
        }

        if (!empty($computed)) {
            $lockFh = @fopen($chatDirPath . '/.sticker_hash.lock', 'c');

            if ($lockFh) flock($lockFh, LOCK_EX);

            try {
                $fresh = getChatMeta($chatDirPath);

                if (!empty($fresh['mediaFiles']) && is_array($fresh['mediaFiles'])) {
                    foreach ($computed as $i => $h) {
                        if (isset($fresh['mediaFiles'][$i])
                            && (($fresh['mediaFiles'][$i]['name'] ?? '') === ($mediaList[$i]['name'] ?? ''))
                            && empty($fresh['mediaFiles'][$i]['contentHash'])) {
                                $fresh['mediaFiles'][$i]['contentHash'] = $h;
                            }
                    }

                    atomicWriteJson($chatDirPath . '/chat_meta.json', $fresh);
                    $mediaList = $fresh['mediaFiles'];
                }
            } catch (Exception $e) {
                error_log("sticker_hashes[$chatId]: salvataggio hash fallito: " . $e->getMessage());
            }

            if ($lockFh) { flock($lockFh, LOCK_UN); fclose($lockFh); }
        }

        $out = [];
        $total = 0;
        $missing = 0;

        foreach ($mediaList as $i => $mf) {
            if (strtolower($mf['type'] ?? '') !== 'webp') continue;
            $total++;

            if (!empty($mf['contentHash'])) {
                if ($wantAll) $out[$mf['name']] = $mf['contentHash'];
            } else {
                $missing++;
            }
        }

        foreach ($already as $nm => $h) { $out[$nm] = $h; }
        foreach ($computed as $i => $h) { $out[$mediaList[$i]['name'] ?? ''] = $h; }
        echo json_encode([
            'success' => true,
            'hashes' => (object)$out,
            'failed' => array_values(array_unique($failed)),
            'missing' => $missing,
            'total' => $total,
            'capExceeded' => $capExceeded,
        ]);
        exit;
    }

    if ($action === 'upload_photo') {
        if (!isset($_FILES['photo']) || $_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Nessuna foto ricevuta']);
            exit;
        }

        $file = $_FILES['photo'];
        $allowedExt = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
        $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

        if (!in_array($extension, $allowedExt)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Formato immagine non supportato']);
            exit;
        }

        $originalName = pathinfo($file['name'], PATHINFO_FILENAME);
        $safeName = safeBaseName($originalName);
        $uniqueName = generateUniqueFpName($fpDir, $safeName, $extension);
        $targetPath = $fpDir . '/' . $uniqueName;

        if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Impossibile salvare la foto']);
            exit;
        }

        $url = toPublicUrl($targetPath);
        $chatId = sanitizeId($_POST['id'] ?? ($_GET['id'] ?? ''));

        if ($chatId) {
            $chatDirPath = getChatDir($baseDir, $currentUser['id'], $chatId);

            if (file_exists($chatDirPath . '/chat_meta.json')) {
                try {
                    $current = getChatMeta($chatDirPath);
                } catch (Exception $e) {
                    http_response_code(500);
                    echo json_encode(['success' => false, 'error' => 'Errore nel leggere i metadati della chat: ' . $e->getMessage()]);
                    exit;
                }

                if ((int)($current['owner_id'] ?? 0) !== $currentUser['id']) {
                    http_response_code(403);
                    echo json_encode(['success' => false, 'error' => 'Non hai accesso a questa chat']);
                    exit;
                }

                $current['photo'] = $url;
                atomicWriteJson($chatDirPath . '/chat_meta.json', $current);
            } elseif (file_exists($chatDirPath . '/messages.json')) {
                $pending = json_decode((string)@file_get_contents($chatDirPath . '/messages.json'), true);

                if (is_array($pending) && (int)($pending['owner_id'] ?? 0) === (int)$currentUser['id']) {
                    $pending['photo'] = $url;
                    atomicWriteJson($chatDirPath . '/messages.json', $pending);
                }
            }
        }

        echo json_encode(['success' => true, 'url' => $url]);
        exit;
    }

    if ($action === 'upload_multipart_reinit') {
        $input = json_decode(file_get_contents('php://input'), true);

        if (!$input || empty($input['chat_id']) || empty($input['size'])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Parametri mancanti: chat_id, size']);
            exit;
        }

        $chatId       = sanitizeId($input['chat_id']);
        $userId       = $currentUser['id'];
        $filename     = $input['filename'] ?? 'chat.zip';
        $fileSize     = intval($input['size']);
        $destinationPath = "users/{$userId}/chats/{$chatId}/original.zip";
        $db = Database::getInstance()->getPDO();
        $debugAttempts = [];
        $lastError = null;
        $LARGE_FILE_THRESHOLD = 1.5 * 1024 * 1024 * 1024;
        $directProviders = $fileSize >= $LARGE_FILE_THRESHOLD
            ? $storageManager->getDirectUploadProvidersForSize($fileSize, true)
            : [];

        foreach ($directProviders as $provider) {
            try {
                $uploadId = $provider->initiateMultipartUpload($destinationPath);

                if (!$uploadId) throw new Exception('Impossibile ottenere uploadId');
                $db->prepare("UPDATE uploaded_files SET upload_status = 'aborted' WHERE chat_id = ? AND upload_status = 'uploading'")->execute([$chatId]);
                $stmt = $db->prepare("INSERT INTO uploaded_files (chat_id, user_id, original_filename, size, provider, storage_account_id, storage_path, storage_file_id, upload_status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'uploading')");
                $stmt->execute([$chatId, $userId, $filename, $fileSize, $provider->getProviderName(), $provider->getAccountId(), $destinationPath, $uploadId]);
                $uploadFileId = $db->lastInsertId();
                echo json_encode(['success' => true, 'mode' => 'direct', 'direct_client_upload' => true, 'chat_id' => $chatId, 'upload_id' => $uploadId, 'storage_account_id' => $provider->getAccountId(), 'storage_path' => $destinationPath, 'upload_file_id' => $uploadFileId]);
                exit;
            } catch (Exception $e) {
                $lastError = $e->getMessage();
                $debugAttempts[] = ['provider' => $provider->getProviderName(), 'result' => 'errore diretto: ' . $lastError];
            }
        }

        $allProviders = $storageManager->getProvidersForSize($fileSize, true);

        if (empty($allProviders)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Nessuno storage con spazio sufficiente e supporto Range request disponibile', 'debug_attempts' => $debugAttempts]);
            exit;
        }

        foreach ($allProviders as $provider) {
            if ($provider->getProviderName() !== 'backblaze') {
                $db->prepare("UPDATE uploaded_files SET upload_status = 'aborted' WHERE chat_id = ? AND upload_status = 'uploading'")->execute([$chatId]);
                $stmt = $db->prepare("INSERT INTO uploaded_files (chat_id, user_id, original_filename, size, provider, storage_account_id, storage_path, storage_file_id, upload_status) VALUES (?, ?, ?, ?, ?, ?, ?, NULL, 'pending')");
                $stmt->execute([$chatId, $userId, $filename, $fileSize, $provider->getProviderName(), $provider->getAccountId(), $destinationPath]);
                $uploadFileId = $db->lastInsertId();
                echo json_encode(['success' => true, 'mode' => 'server', 'chat_id' => $chatId, 'storage_account_id' => $provider->getAccountId(), 'storage_path' => $destinationPath, 'upload_file_id' => $uploadFileId, 'debug_attempts' => $debugAttempts]);
                exit;
            }

            try {
                $uploadId = $provider->initiateMultipartUpload($destinationPath);

                if (!$uploadId) throw new Exception('Impossibile ottenere uploadId da Backblaze');
                $db->prepare("UPDATE uploaded_files SET upload_status = 'aborted' WHERE chat_id = ? AND upload_status = 'uploading'")->execute([$chatId]);
                $stmt = $db->prepare("INSERT INTO uploaded_files (chat_id, user_id, original_filename, size, provider, storage_account_id, storage_path, storage_file_id, upload_status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'uploading')");
                $stmt->execute([$chatId, $userId, $filename, $fileSize, $provider->getProviderName(), $provider->getAccountId(), $destinationPath, $uploadId]);
                $uploadFileId = $db->lastInsertId();
                $isDirectCapable = method_exists($provider, 'supportsDirectClientUpload') && $provider->supportsDirectClientUpload();
                echo json_encode(['success' => true, 'mode' => 'direct', 'direct_client_upload' => $isDirectCapable, 'chat_id' => $chatId, 'upload_id' => $uploadId, 'storage_account_id' => $provider->getAccountId(), 'storage_path' => $destinationPath, 'upload_file_id' => $uploadFileId]);
                exit;
            } catch (Exception $e) {
                $lastError = $e->getMessage();
                $debugAttempts[] = ['provider' => $provider->getProviderName(), 'result' => 'errore: ' . $lastError];
            }
        }

        if ($lastError !== null && isCapExceededError($lastError)) {
            respondCapExceeded($lastError);
        }

        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Reinit multipart fallito: ' . $lastError, 'debug_attempts' => $debugAttempts]);
        exit;
    }

    if ($action === 'upload_multipart_init') {
        if (!function_exists('revDbg')) {
            function revDbg($m) {
                if (!isset($GLOBALS['revDbgLines'])) {
                    $GLOBALS['revDbgLines'] = [];
                    $GLOBALS['revDbgT0'] = microtime(true);
                }

                $GLOBALS['revDbgLines'][] = sprintf('[+%.1fs] %s', microtime(true) - $GLOBALS['revDbgT0'], $m);
                error_log($m);
            }
        }

        ob_start(function($buf) {
            $j = json_decode($buf, true);

            if (is_array($j)) {
                $j['debug_log'] = $GLOBALS['revDbgLines'] ?? [];
                $out = json_encode($j);
                return $out === false ? $buf : $out;
            }

            return $buf;
        });

        revDbg("upload_multipart_init: inizio");
        $input = json_decode(file_get_contents('php://input'), true);
        revDbg("upload_multipart_init: input ricevuto: " . print_r($input, true));

        if (!$input) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Dati JSON non validi']);
            revDbg("upload_multipart_init: input non valido");
            exit;
        }

        $userId = $currentUser['id'];
        $filename = $input['filename'] ?? 'chat.zip';
        $fileSize = intval($input['size'] ?? 0);
        revDbg("upload_multipart_init: userId=$userId, filename=$filename, fileSize=$fileSize");

        if ($fileSize <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Dimensione file non valida']);
            revDbg("upload_multipart_init: fileSize <= 0");
            exit;
        }

        $userDirForChat = $baseDir . '/' . $currentUser['id'];

        if (!is_dir($userDirForChat)) {
            mkdir($userDirForChat, 0777, true);
        }

        $chatId = generateUniqueChatId($userDirForChat, safeBaseName(pathinfo($filename, PATHINFO_FILENAME)));
        $destinationPath = "users/{$userId}/chats/{$chatId}/original.zip";
        revDbg("upload_multipart_init: chatId=$chatId, destinationPath=$destinationPath");

        function respondServerMode($db, $chatId, $userId, $filename, $fileSize, $provider, $destinationPath, $debugAttempts = []) {
            $stmt = $db->prepare("



            INSERT INTO uploaded_files 



            (chat_id, user_id, original_filename, size, provider, storage_account_id, storage_path, storage_file_id, upload_status)



            VALUES (?, ?, ?, ?, ?, ?, ?, NULL, 'pending')



        ");
            $stmt->execute([
                $chatId, $userId, $filename, $fileSize,
                $provider->getProviderName(), $provider->getAccountId(), $destinationPath,
            ]);
            $uploadFileId = $db->lastInsertId();
            echo json_encode([
                'success' => true,
                'mode' => 'server',
                'chat_id' => $chatId,
                'storage_account_id' => $provider->getAccountId(),
                'storage_path' => $destinationPath,
                'upload_file_id' => $uploadFileId,
                'debug_attempts' => $debugAttempts,
            ]);
            revDbg("upload_multipart_init: provider {$provider->getProviderName()} -> modalita' server-side");
            exit;
        }

        $db = Database::getInstance()->getPDO();
        $lastError = null;
        $debugAttempts = [];
        $probeProviderOrThrow = function($provider, $destinationPath, $uploadId) use ($storageManager) {
            if (!method_exists($provider, 'uploadPart')) {
                return;
            }

            try {
                $provider->uploadPart($destinationPath, $uploadId, 10000, 'x');
                return;
            } catch (Exception $probeEx) {
                $probeMsg = $probeEx->getMessage();
            }

            try { $provider->abortMultipartUpload($destinationPath, $uploadId); } catch (Exception $ignore) {}
            if (isCapExceededError($probeMsg)) {
                $storageManager->markAccountCapped($provider->getAccountId());
            }

            throw new Exception('Verifica account fallita (' . $provider->getAccountName() . '): ' . $probeMsg);
        };

        $LARGE_FILE_THRESHOLD = 1.5 * 1024 * 1024 * 1024;
        $directProviders = $fileSize >= $LARGE_FILE_THRESHOLD
            ? $storageManager->getDirectUploadProvidersForSize($fileSize, true)
            : [];
        revDbg("upload_multipart_init: fileSize=$fileSize, soglia file grande=$LARGE_FILE_THRESHOLD, provider CORS diretti disponibili: " . count($directProviders));

        foreach ($directProviders as $provider) {
            revDbg("upload_multipart_init: provo provider diretto " . $provider->getProviderName() . " (" . $provider->getAccountName() . ")");

            try {
                $uploadId = $provider->initiateMultipartUpload($destinationPath);

                if (!$uploadId) {
                    throw new Exception('Impossibile ottenere uploadId da Backblaze');
                }

                $probeProviderOrThrow($provider, $destinationPath, $uploadId);
                $stmt = $db->prepare("



                INSERT INTO uploaded_files 



                (chat_id, user_id, original_filename, size, provider, storage_account_id, storage_path, storage_file_id, upload_status)



                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'uploading')



            ");
                $stmt->execute([
                    $chatId, $userId, $filename, $fileSize,
                    $provider->getProviderName(), $provider->getAccountId(),
                    $destinationPath, $uploadId
                ]);
                $uploadFileId = $db->lastInsertId();
                revDbg("upload_multipart_init: record inserito con ID $uploadFileId (diretto)");
                echo json_encode([
                    'success' => true,
                    'mode' => 'direct',
                    'direct_client_upload' => true,
                    'chat_id' => $chatId,
                    'upload_id' => $uploadId,
                    'storage_account_id' => $provider->getAccountId(),
                    'storage_path' => $destinationPath,
                    'upload_file_id' => $uploadFileId,
                ]);
                revDbg("upload_multipart_init: risposta inviata (provider diretto {$provider->getAccountName()})");
                exit;
            } catch (Exception $e) {
                $lastError = $e->getMessage();
                $debugAttempts[] = ['provider' => $provider->getProviderName(), 'account' => $provider->getAccountName(), 'priority' => $provider->getPriority(), 'result' => 'errore (diretto): ' . $lastError];
                revDbg("upload_multipart_init: provider diretto {$provider->getAccountName()} fallito: " . $lastError . " -> provo il prossimo");
                continue;
            }
        }

        $allProviders = $storageManager->getProvidersForSize($fileSize, true);
        revDbg("upload_multipart_init: provider candidati (fallback): " . count($allProviders));

        if (empty($allProviders)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Nessuno storage con spazio sufficiente e supporto Range request disponibile per l\'import di questa chat', 'debug_attempts' => $debugAttempts]);
            revDbg("upload_multipart_init: nessun provider Range-capable disponibile");
            exit;
        }

        foreach ($allProviders as $provider) {
            revDbg("upload_multipart_init: provo provider " . $provider->getProviderName() . " (" . $provider->getAccountName() . ")");

            if ($provider->getProviderName() !== 'backblaze') {
                $debugAttempts[] = ['provider' => $provider->getProviderName(), 'account' => $provider->getAccountName(), 'priority' => $provider->getPriority(), 'result' => 'non-backblaze -> modalita server'];
                respondServerMode($db, $chatId, $userId, $filename, $fileSize, $provider, $destinationPath, $debugAttempts);
            }

            try {
                $uploadId = $provider->initiateMultipartUpload($destinationPath);

                if (!$uploadId) {
                    throw new Exception('Impossibile ottenere uploadId da Backblaze');
                }

                $probeProviderOrThrow($provider, $destinationPath, $uploadId);
                $stmt = $db->prepare("



                INSERT INTO uploaded_files 



                (chat_id, user_id, original_filename, size, provider, storage_account_id, storage_path, storage_file_id, upload_status)



                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'uploading')



            ");
                $stmt->execute([
                    $chatId, $userId, $filename, $fileSize,
                    $provider->getProviderName(), $provider->getAccountId(),
                    $destinationPath, $uploadId
                ]);
                $uploadFileId = $db->lastInsertId();
                revDbg("upload_multipart_init: record inserito con ID $uploadFileId");
                $isDirectCapable = method_exists($provider, 'supportsDirectClientUpload') && $provider->supportsDirectClientUpload();
                echo json_encode([
                    'success' => true,
                    'mode' => 'direct',
                    'direct_client_upload' => $isDirectCapable,
                    'chat_id' => $chatId,
                    'upload_id' => $uploadId,
                    'storage_account_id' => $provider->getAccountId(),
                    'storage_path' => $destinationPath,
                    'upload_file_id' => $uploadFileId,
                ]);
                revDbg("upload_multipart_init: risposta inviata (provider {$provider->getAccountName()})");
                exit;
            } catch (Exception $e) {
                $lastError = $e->getMessage();
                $debugAttempts[] = ['provider' => $provider->getProviderName(), 'account' => $provider->getAccountName(), 'priority' => $provider->getPriority(), 'result' => 'errore: ' . $lastError];
                revDbg("upload_multipart_init: provider {$provider->getAccountName()} fallito: " . $lastError . " -> provo il prossimo");
                continue;
            }
        }

        if ($lastError !== null && isCapExceededError($lastError)) {
            respondCapExceeded($lastError);
        }

        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Init multipart fallito su tutti i provider. Ultimo errore: ' . $lastError, 'debug_attempts' => $debugAttempts]);
        exit;
    }

    if ($action === 'upload_server') {
        if (!isset($_FILES['file'])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Nessun file ricevuto']);
            exit;
        }

        $file = $_FILES['file'];

        if ($file['error'] !== UPLOAD_ERR_OK) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Errore upload PHP: codice ' . $file['error']]);
            exit;
        }

        $chatId = $_POST['chat_id'] ?? '';
        $uploadFileId = intval($_POST['upload_file_id'] ?? 0);

        if (!$chatId || !$uploadFileId) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Parametri mancanti: chat_id, upload_file_id']);
            exit;
        }

        $db = Database::getInstance()->getPDO();
        $stmt = $db->prepare("SELECT storage_account_id, storage_path FROM uploaded_files WHERE id = ? AND chat_id = ? AND upload_status = 'pending'");
        $stmt->execute([$uploadFileId, $chatId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Upload non trovato o gia\' processato']);
            exit;
        }

        $provider = $storageManager->getProviderById($row['storage_account_id']);

        if (!$provider) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Provider non valido']);
            exit;
        }

        try {
            $result = $provider->upload($file['tmp_name'], $row['storage_path']);

            if (!$result) {
                throw new Exception('Upload fallito, nessun risultato dal provider');
            }

            $update = $db->prepare("UPDATE uploaded_files SET upload_status = 'uploaded', storage_file_id = ? WHERE id = ?");
            $update->execute([$result['file_id'] ?? null, $uploadFileId]);
            echo json_encode([
                'success' => true,
                'chat_id' => $chatId,
                'storage_file_id' => $result['file_id'] ?? null,
            ]);
        } catch (Exception $e) {
            $update = $db->prepare("UPDATE uploaded_files SET upload_status = 'failed' WHERE id = ?");
            $update->execute([$uploadFileId]);
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }

        exit;
    }

    if ($action === 'upload_multipart_part_server') {
        if (!isset($_FILES['chunk']) || $_FILES['chunk']['error'] !== UPLOAD_ERR_OK) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Nessun chunk ricevuto o errore upload (codice ' . ($_FILES['chunk']['error'] ?? 'n/a') . ')']);
            exit;
        }

        $chatId = $_POST['chat_id'] ?? '';
        $uploadId = $_POST['upload_id'] ?? '';
        $partNumber = intval($_POST['part_number'] ?? 0);

        if (!$chatId || !$uploadId || $partNumber <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Parametri mancanti: chat_id, upload_id, part_number']);
            exit;
        }

        $db = Database::getInstance()->getPDO();
        $stmt = $db->prepare("SELECT storage_account_id, storage_path FROM uploaded_files WHERE chat_id = ? AND storage_file_id = ? AND user_id = ? AND upload_status = 'uploading'");
        $stmt->execute([$chatId, $uploadId, $currentUser['id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Upload non trovato o già completato']);
            exit;
        }

        $provider = $storageManager->getProviderById($row['storage_account_id']);

        if (!$provider || $provider->getProviderName() !== 'backblaze') {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Provider non valido per upload parte lato server']);
            exit;
        }

        try {
            $etag = $provider->uploadPartFromFileWithRetry($row['storage_path'], $uploadId, $partNumber, $_FILES['chunk']['tmp_name']);
            echo json_encode(['success' => true, 'etag' => $etag]);
        } catch (Exception $e) {
            if (isCapExceededError($e)) {
                respondCapExceeded($e->getMessage());
            }

            http_response_code(500);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }

        exit;
    }

    if ($action === 'upload_multipart_part_url') {
        $input = json_decode(file_get_contents('php://input'), true);

        if (!$input) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Dati JSON non validi']);
            exit;
        }

        $chatId = $input['chat_id'] ?? '';
        $uploadId = $input['upload_id'] ?? '';
        $partNumber = intval($input['part_number'] ?? 0);

        if (!$chatId || !$uploadId || $partNumber <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Parametri mancanti: chat_id, upload_id, part_number']);
            exit;
        }

        $db = Database::getInstance()->getPDO();
        $stmt = $db->prepare("SELECT storage_account_id, storage_path FROM uploaded_files WHERE chat_id = ? AND storage_file_id = ? AND user_id = ? AND upload_status = 'uploading'");
        $stmt->execute([$chatId, $uploadId, $currentUser['id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Upload non trovato o già completato']);
            exit;
        }

        $storageAccountId = $row['storage_account_id'];
        $storagePath = $row['storage_path'];
        $provider = $storageManager->getProviderById($storageAccountId);

        if (!$provider || !method_exists($provider, 'supportsDirectClientUpload') || !$provider->supportsDirectClientUpload()) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Provider non supportato per upload diretto (CORS non attivo su questo account)']);
            exit;
        }

        try {
            $url = $provider->generatePresignedPartUrl($storagePath, $uploadId, $partNumber);

            if (!$url) {
                throw new Exception('Impossibile generare URL presigned');
            }

            echo json_encode(['success' => true, 'url' => $url]);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }

        exit;
    }

    if ($action === 'upload_multipart_cap_switch') {
        $input = json_decode(file_get_contents('php://input'), true);
        $chatId = $input['chat_id'] ?? '';
        $uploadId = $input['upload_id'] ?? '';
        $fileSize = intval($input['size'] ?? 0);
        $knownCap = !empty($input['cap']);

        if (!$chatId || !$uploadId || $fileSize <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Parametri mancanti: chat_id, upload_id, size']);
            exit;
        }

        $db = Database::getInstance()->getPDO();
        $stmt = $db->prepare("SELECT id, storage_account_id, storage_path FROM uploaded_files WHERE chat_id = ? AND storage_file_id = ? AND user_id = ? AND upload_status = 'uploading'");
        $stmt->execute([$chatId, $uploadId, $currentUser['id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            echo json_encode(['success' => true, 'switched' => false, 'reason' => 'upload_non_trovato']);
            exit;
        }

        $provider = $storageManager->getProviderById($row['storage_account_id']);
        $broken = $knownCap;
        $probeError = null;

        if (!$broken && $provider && method_exists($provider, 'uploadPart')) {
            try {
                $provider->uploadPart($row['storage_path'], $uploadId, 10000, 'x');
            } catch (Exception $e) {
                $broken = true;
                $probeError = $e->getMessage();
            }
        }

        if (!$broken) {
            echo json_encode(['success' => true, 'switched' => false, 'reason' => 'account_ok']);
            exit;
        }

        $storageManager->markAccountCapped($row['storage_account_id']);
        $alternatives = $storageManager->getDirectUploadProvidersForSize($fileSize, true);

        if (empty($alternatives)) {
            $alternatives = $storageManager->getProvidersForSize($fileSize, true);
        }

        if (empty($alternatives)) {
            $storageManager->clearAccountCapped($row['storage_account_id']);
            echo json_encode(array_merge(['success' => true, 'switched' => false, 'reason' => 'nessuna_alternativa', 'detail' => $probeError], capResetInfo()));
            exit;
        }

        if ($provider && method_exists($provider, 'abortMultipartUpload')) {
            try { $provider->abortMultipartUpload($row['storage_path'], $uploadId); } catch (Exception $ignore) {}
        }

        $db->prepare("UPDATE uploaded_files SET upload_status = 'aborted' WHERE id = ?")->execute([$row['id']]);
        error_log("upload_multipart_cap_switch[$chatId]: account {$row['storage_account_id']} escluso (" . ($probeError ?: 'cap') . "), passo al successivo");
        echo json_encode(['success' => true, 'switched' => true, 'excluded_account_id' => $row['storage_account_id']]);
        exit;
    }

    if ($action === 'upload_multipart_status') {
        $chatId = $_GET['chat_id'] ?? '';
        $uploadId = $_GET['upload_id'] ?? '';

        if (!$chatId || !$uploadId) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Parametri mancanti: chat_id, upload_id']);
            exit;
        }

        $db = Database::getInstance()->getPDO();
        $stmt = $db->prepare("SELECT storage_account_id, storage_path, upload_status FROM uploaded_files WHERE chat_id = ? AND storage_file_id = ? AND user_id = ?");
        $stmt->execute([$chatId, $uploadId, $currentUser['id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            echo json_encode(['success' => true, 'found' => false, 'parts' => []]);
            exit;
        }

        if ($row['upload_status'] === 'uploaded') {
            echo json_encode(['success' => true, 'found' => true, 'completed' => true, 'parts' => []]);
            exit;
        }

        if ($storageManager->isAccountCapped($row['storage_account_id'])) {
            echo json_encode(['success' => true, 'found' => false, 'parts' => []]);
            exit;
        }

        $provider = $storageManager->getProviderById($row['storage_account_id']);

        if (!$provider || !method_exists($provider, 'listUploadedParts')) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Provider non supporta la ripresa di upload multipart']);
            exit;
        }

        try {
            $maxStatusAttempts = 3;
            $lastStatusError = null;
            $parts = null;

            for ($statusAttempt = 1; $statusAttempt <= $maxStatusAttempts; $statusAttempt++) {
                try {
                    $parts = $provider->listUploadedParts($row['storage_path'], $uploadId);
                    $lastStatusError = null;
                    break;
                } catch (Exception $statusEx) {
                    $lastStatusError = $statusEx;
                    error_log("upload_multipart_status[$chatId]: tentativo $statusAttempt/$maxStatusAttempts fallito per upload_id $uploadId: " . $statusEx->getMessage());

                    if ($statusAttempt < $maxStatusAttempts) {
                        usleep(500000 * $statusAttempt);
                    }
                }
            }

            if ($lastStatusError !== null) {
                throw new Exception("Lettura stato multipart fallita dopo $maxStatusAttempts tentativi: " . $lastStatusError->getMessage());
            }

            $isDirectCapable = method_exists($provider, 'supportsDirectClientUpload') && $provider->supportsDirectClientUpload();
            echo json_encode([
                'success' => true,
                'found' => true,
                'completed' => false,
                'storage_account_id' => $row['storage_account_id'],
                'storage_path' => $row['storage_path'],
                'direct_client_upload' => $isDirectCapable,
                'parts' => array_map(function($p) {
                    return ['part_number' => $p['PartNumber'], 'etag' => $p['ETag'], 'size' => $p['Size']];
                }, $parts),
            ]);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }

        exit;
    }

    if ($action === 'upload_multipart_complete') {
        @set_time_limit(120);
        $input = json_decode(file_get_contents('php://input'), true);

        if (!$input) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Dati JSON non validi']);
            exit;
        }

        $chatId = $input['chat_id'] ?? '';
        $uploadId = $input['upload_id'] ?? '';
        $parts = $input['parts'] ?? [];

        if (!$chatId || !$uploadId || empty($parts)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Parametri mancanti: chat_id, upload_id, parts']);
            exit;
        }

        $db = Database::getInstance()->getPDO();
        $stmt = $db->prepare("SELECT storage_account_id, storage_path FROM uploaded_files WHERE chat_id = ? AND storage_file_id = ? AND user_id = ? AND upload_status = 'uploading'");
        $stmt->execute([$chatId, $uploadId, $currentUser['id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Upload non trovato']);
            exit;
        }

        $storageAccountId = $row['storage_account_id'];
        $storagePath = $row['storage_path'];
        $provider = $storageManager->getProviderById($storageAccountId);

        if (!$provider) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Provider non valido']);
            exit;
        }

        try {
            $maxCompleteAttempts = 3;
            $lastCompleteError = null;
            $result = null;

            for ($completeAttempt = 1; $completeAttempt <= $maxCompleteAttempts; $completeAttempt++) {
                try {
                    $result = $provider->completeMultipartUpload($storagePath, $uploadId, $parts);

                    if (!$result) {
                        throw new Exception('Impossibile completare il multipart upload');
                    }

                    $lastCompleteError = null;
                    break;
                } catch (Exception $completeEx) {
                    $lastCompleteError = $completeEx;
                    error_log("upload_multipart_complete[$chatId]: tentativo $completeAttempt/$maxCompleteAttempts fallito per upload_id $uploadId: " . $completeEx->getMessage());

                    if ($completeAttempt < $maxCompleteAttempts) {
                        usleep(500000 * $completeAttempt);
                    }
                }
            }

            if ($lastCompleteError !== null) {
                throw new Exception("Completamento multipart fallito dopo $maxCompleteAttempts tentativi: " . $lastCompleteError->getMessage());
            }

            $update = $db->prepare("UPDATE uploaded_files SET upload_status = 'uploaded' WHERE chat_id = ? AND storage_file_id = ? AND user_id = ?");
            $update->execute([$chatId, $uploadId, $currentUser['id']]);
            $targetDir = getChatDir($baseDir, $currentUser['id'], $chatId, true);
            $prepState = [
                'chat_id' => $chatId,
                'owner_id' => $currentUser['id'],
                'storage_account_id' => $storageAccountId,
                'storage_path' => $storagePath,
                'filename' => $input['filename'] ?? 'chat',
            ];
            file_put_contents($targetDir . '/extraction_prep.json', json_encode($prepState));
            echo json_encode([
                'success' => true,
                'chat_id' => $chatId,
                'needsExtraction' => true,
            ]);
        } catch (Exception $e) {
            if (isCapExceededError($e)) {
                respondCapExceeded($e->getMessage());
            }

            http_response_code(500);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }

        exit;
    }

    if ($action === 'media_processing_status') {
        $jobs = [];

        foreach (findAllChatDirs($baseDir) as $chatDir) {
            $jobPath = $chatDir . '/media_job.json';

            if (!file_exists($jobPath)) {
                continue;
            }

            $job = json_decode(file_get_contents($jobPath), true);

            if (!$job || (int)($job['owner_id'] ?? 0) !== (int)$currentUser['id']) {
                continue;
            }

            $total = count($job['media_entries'] ?? []);
            $processed = min((int)($job['next_index'] ?? 0), $total);
            $jobs[] = [
                'chat_id' => $job['chat_id'] ?? basename(dirname($jobPath)),
                'filename' => $job['filename'] ?? 'chat',
                'processed' => $processed,
                'total' => $total,
                'updated_at' => filemtime($jobPath) ?: 0,
            ];
        }

        usort($jobs, function ($a, $b) { return $b['updated_at'] <=> $a['updated_at']; });
        echo json_encode(['success' => true, 'jobs' => $jobs]);
        exit;
    }

    if ($action === 'find_existing_import') {
        $filename = basename((string)($_GET['filename'] ?? ''));
        $safeName = safeBaseName(pathinfo($filename, PATHINFO_FILENAME));

        if ($filename === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'filename mancante']);
            exit;
        }

        $knownChatIds = [];

        try {
            $db = Database::getInstance()->getPDO();
            $stmt = $db->prepare("SELECT chat_id FROM uploaded_files WHERE user_id = ? AND original_filename = ? AND upload_status = 'uploaded' ORDER BY id DESC");
            $stmt->execute([$currentUser['id'], $filename]);

            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $knownChatId) {
                $knownChatIds[(string)$knownChatId] = true;
            }
        } catch (Exception $e) {
            error_log('find_existing_import: lookup database non riuscito: ' . $e->getMessage());
        }

        $matches = [];

        foreach (findAllChatDirs($baseDir) as $chatDir) {
            $chatId = basename($chatDir);

            if (!isset($knownChatIds[$chatId]) && $chatId !== $safeName && strpos($chatId, $safeName . '_') !== 0) {
                continue;
            }

            $jobPath = $chatDir . '/media_job.json';

            if (file_exists($jobPath)) {
                $job = json_decode(file_get_contents($jobPath), true);

                if ($job && (int)($job['owner_id'] ?? 0) === (int)$currentUser['id']) {
                    $matches[] = [
                        'state' => 'media_processing',
                        'chat_id' => $job['chat_id'] ?? $chatId,
                        'filename' => $job['filename'] ?? $filename,
                        'processed' => min((int)($job['next_index'] ?? 0), count($job['media_entries'] ?? [])),
                        'total' => count($job['media_entries'] ?? []),
                        'updated_at' => filemtime($jobPath) ?: 0,
                    ];
                }

                continue;
            }

            $messagesPath = $chatDir . '/messages.json';

            if (file_exists($messagesPath)) {
                $chat = json_decode(file_get_contents($messagesPath), true);

                if ($chat && (int)($chat['owner_id'] ?? 0) === (int)$currentUser['id'] && !empty($chat['mediaProcessingComplete'])) {
                    $matches[] = [
                        'state' => 'completed',
                        'chat_id' => $chatId,
                        'name' => $chat['name'] ?? $filename,
                        'updated_at' => filemtime($messagesPath) ?: 0,
                    ];
                }
            }
        }

        usort($matches, function ($a, $b) {
            $priority = ['media_processing' => 2, 'completed' => 1];
            $pa = $priority[$a['state']] ?? 0;
            $pb = $priority[$b['state']] ?? 0;
            return $pa === $pb ? (($b['updated_at'] ?? 0) <=> ($a['updated_at'] ?? 0)) : ($pb <=> $pa);
        });

        echo json_encode(['success' => true, 'match' => $matches[0] ?? null]);
        exit;
    }

    if ($action === 'start_media_extraction') {
        @set_time_limit(120);
        $chatId = $_GET['chat_id'] ?? '';

        if (!$chatId) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'chat_id mancante']);
            exit;
        }

        $targetDir = getChatDir($baseDir, $currentUser['id'], $chatId);
        $prepPath = $targetDir . '/extraction_prep.json';

        if (file_exists($targetDir . '/messages.json') || file_exists($targetDir . '/media_job.json')) {
            $existingJob = file_exists($targetDir . '/media_job.json') ? json_decode(file_get_contents($targetDir . '/media_job.json'), true) : null;
            echo json_encode([
                'success' => true,
                'chat_id' => $chatId,
                'needsMoreSteps' => false,
                'needsMediaProcessing' => $existingJob !== null,
                'totalMediaFiles' => $existingJob ? count($existingJob['media_entries']) : 0,
                'alreadyStarted' => true,
            ]);
            exit;
        }

        if (!file_exists($prepPath)) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Nessuna preparazione trovata per questa chat: upload_multipart_complete non e\' stato completato correttamente.']);
            exit;
        }

        $prepState = json_decode(file_get_contents($prepPath), true);

        if (!$prepState) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'File di preparazione estrazione corrotto']);
            exit;
        }

        $storageAccountId = $prepState['storage_account_id'];
        $storagePath = $prepState['storage_path'];
        $provider = $storageManager->getProviderById($storageAccountId);

        if (!$provider) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Provider non valido']);
            exit;
        }

        $cdCachePath = $targetDir . '/zip_index.json';
        $chatTxtPath = $targetDir . '/chat.txt';

        try {
            if (!file_exists($cdCachePath)) {
                error_log("start_media_extraction[$chatId]: FASE A - inizio lettura Central Directory, storage_account_id=$storageAccountId, storage_path=$storagePath");
                $reader = resolveReaderWithCapFallback($provider, $storageAccountId, $storagePath, $targetDir, $chatId, $prepState['owner_id'], $storageManager, 'start_media_extraction');

                if ($storageAccountId !== $prepState['storage_account_id'] || $storagePath !== $prepState['storage_path']) {
                    $prepState['storage_account_id'] = $storageAccountId;
                    $prepState['storage_path'] = $storagePath;
                    atomicWriteJson($prepPath, $prepState);
                }

                $t0 = microtime(true);
                $entries = $reader->readCentralDirectory();
                error_log("start_media_extraction[$chatId]: FASE A completata in " . round(microtime(true) - $t0, 2) . "s, " . count($entries) . " voci");
                atomicWriteJson($cdCachePath, $entries);
                echo json_encode([
                    'success' => true,
                    'chat_id' => $chatId,
                    'needsMoreSteps' => true,
                    'phase' => 'central_directory_read',
                ]);
                exit;
            }

            $entries = json_decode(file_get_contents($cdCachePath), true);
            $txtEntry = null;
            $mediaEntries = [];
            $allowedMediaExt = ['jpg', 'jpeg', 'png', 'gif', 'mp4', 'mov', 'webp', 'ogg', 'mp3', 'opus', 'aac', 'wav', 'm4a', 'pdf', 'docx', 'doc', 'xlsx', 'xls', 'pptx', 'ppt', 'txt', 'zip', 'apk'];

            foreach ($entries as $entry) {
                $ext = strtolower(pathinfo($entry['name'], PATHINFO_EXTENSION));

                if ($ext === 'txt' && $txtEntry === null) {
                    $txtEntry = $entry;
                } elseif (in_array($ext, $allowedMediaExt, true)) {
                    $mediaEntries[] = $entry;
                }
            }

            if (!$txtEntry) {
                throw new Exception('Nessun file .txt trovato nello ZIP (' . count($entries) . ' file totali analizzati).');
            }

            if (!file_exists($chatTxtPath)) {
                error_log("start_media_extraction[$chatId]: FASE B - inizio lettura chat.txt");
                $reader = resolveReaderWithCapFallback($provider, $storageAccountId, $storagePath, $targetDir, $chatId, $prepState['owner_id'], $storageManager, 'start_media_extraction');

                if ($storageAccountId !== $prepState['storage_account_id'] || $storagePath !== $prepState['storage_path']) {
                    $prepState['storage_account_id'] = $storageAccountId;
                    $prepState['storage_path'] = $storagePath;
                    atomicWriteJson($prepPath, $prepState);
                }

                $t0 = microtime(true);
                $txtContent = $reader->readEntry($txtEntry);
                file_put_contents($chatTxtPath, $txtContent);
                error_log("start_media_extraction[$chatId]: FASE B completata in " . round(microtime(true) - $t0, 2) . "s (" . strlen($txtContent) . " byte)");
                echo json_encode([
                    'success' => true,
                    'chat_id' => $chatId,
                    'needsMoreSteps' => true,
                    'phase' => 'chat_txt_read',
                ]);
                exit;
            }

            $txtContent = file_get_contents($chatTxtPath);
            $t0 = microtime(true);
            $messages = parseWhatsAppChat($txtContent);
            applyOwnerIdentityToMessages($messages, $currentUser['username'] ?? '');
            error_log("start_media_extraction[$chatId]: FASE C - chat.txt parsato in " . round(microtime(true) - $t0, 2) . "s, " . count($messages) . " messaggi, " . count($mediaEntries) . " media da elaborare");
            usort($mediaEntries, function ($a, $b) {
                return strnatcasecmp(basename($a['name']), basename($b['name']));
            });

            if (empty($mediaEntries)) {
                $messages = repairImportedMessages($messages);
            }

            $startFallbackName = cleanFilenameChatName(pathinfo($prepState['filename'] ?? 'chat', PATHINFO_FILENAME));
            $startName = defaultChatNameFromSenders(extractSenders($messages), $currentUser['username'] ?? '', $startFallbackName);
            $chatDataPartial = [
                'id' => $chatId,
                'owner_id' => $prepState['owner_id'],
                'name' => $startName,
                'photo' => null,
                'pinned' => false,
                'theme' => null,
                'createdAt' => date('c'),
                'messages' => $messages,
                'mediaFiles' => [],
                'mediaProcessingComplete' => empty($mediaEntries),
            ];
            atomicWriteJson($targetDir . '/messages.json', $chatDataPartial);

            if (empty($mediaEntries)) {
                @unlink($prepPath);
                @unlink($cdCachePath);

                try {
                    $provider->delete($storagePath);
                    error_log("start_media_extraction[$chatId]: original.zip eliminato da storage (nessun media da elaborare)");
                } catch (Exception $cleanupEx) {
                    error_log("start_media_extraction[$chatId]: impossibile eliminare original.zip: " . $cleanupEx->getMessage());
                }

                error_log("start_media_extraction[$chatId]: nessun media da elaborare, chat completata");
                echo json_encode(['success' => true, 'chat_id' => $chatId, 'needsMoreSteps' => false, 'needsMediaProcessing' => false]);
                exit;
            }

            $jobState = [
                'chat_id' => $chatId,
                'owner_id' => $prepState['owner_id'],
                'storage_account_id' => $storageAccountId,
                'storage_path' => $storagePath,
                'filename' => $prepState['filename'] ?? 'chat',
                'media_entries' => $mediaEntries,
                'processed_media' => [],
                'failed_media' => [],
                'next_index' => 0,
            ];
            atomicWriteJson($targetDir . '/media_job.json', $jobState);
            @unlink($prepPath);
            @unlink($cdCachePath);
            error_log("start_media_extraction[$chatId]: job media creato, " . count($mediaEntries) . " file da elaborare");
            echo json_encode([
                'success' => true,
                'chat_id' => $chatId,
                'needsMoreSteps' => false,
                'needsMediaProcessing' => true,
                'totalMediaFiles' => count($mediaEntries),
            ]);
        } catch (Exception $e) {
            error_log("start_media_extraction[$chatId]: ERRORE - " . $e->getMessage());

            if (isCapExceededError($e)) {
                respondCapExceeded($e->getMessage());
            }

            http_response_code(500);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }

        exit;
    }

    if ($action === 'process_media_batch') {
        $BATCH_SIZE = 1;
        @set_time_limit(600);
        $chatId = $_GET['chat_id'] ?? ($_POST['chat_id'] ?? '');

        if (!$chatId) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Parametro chat_id mancante']);
            exit;
        }

        $targetDir = getChatDir($baseDir, $currentUser['id'], $chatId);
        $jobPath = $targetDir . '/media_job.json';

        if (!file_exists($jobPath)) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Nessun job di elaborazione media trovato per questa chat (potrebbe essere gia\' stato completato, o mai iniziato).']);
            exit;
        }

        $jobState = json_decode(file_get_contents($jobPath), true);

        if (!$jobState) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Stato del job di elaborazione media corrotto o illeggibile.']);
            exit;
        }

        if ((int)($jobState['owner_id'] ?? 0) !== $currentUser['id']) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Non hai accesso a questa elaborazione.']);
            exit;
        }

        $provider = $storageManager->getProviderById($jobState['storage_account_id']);

        if (!$provider) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Provider di storage non disponibile per completare l\'elaborazione media.']);
            exit;
        }

        $crossCopyStatePath = $targetDir . '/cross_account_copy.json';

        if (file_exists($crossCopyStatePath)) {
            try {
                $copyState = json_decode(file_get_contents($crossCopyStatePath), true);
                $sourceProvider = $storageManager->getProviderById($copyState['source_account_id']);
                $destProvider = $storageManager->getProviderById($copyState['dest_account_id']);

                if (!$sourceProvider || !$destProvider) {
                    throw new Exception('Provider non disponibile per continuare la copia cross-account.');
                }

                $copyResult = advanceCrossAccountCopy($targetDir, $sourceProvider, $destProvider, $copyState['source_path'], $copyState['dest_path']);

                if (!$copyResult['done']) {
                    echo json_encode([
                        'success' => true,
                        'done' => false,
                        'processed' => $jobState['next_index'],
                        'total' => count($jobState['media_entries']),
                        'phase' => 'copying_zip',
                        'copied_bytes' => $copyResult['processed_bytes'],
                        'copy_total_bytes' => $copyResult['total_bytes'],
                    ]);
                    exit;
                }

                $jobState['storage_account_id'] = $destProvider->getAccountId();
                $jobState['storage_path'] = $copyState['dest_path'];
                atomicWriteJson($jobPath, $jobState);
                $provider = $destProvider;
                error_log("process_media_batch[{$jobState['chat_id']}]: copia cross-account completata, ora su account {$jobState['storage_account_id']}");
            } catch (Exception $e) {
                http_response_code(500);

                if (isCapExceededError($e)) {
                    respondCapExceeded('Anche l\'account di storage alternativo ha esaurito un cap Backblaze durante la copia. ' . $e->getMessage());
                } else {
                    echo json_encode(['success' => false, 'error' => 'Copia cross-account fallita: ' . $e->getMessage()]);
                }

                exit;
            }
        }

        try {
            $zipUrl = $provider->getDirectReadUrl($jobState['storage_path']);
            $authHeadersProvider = $provider->getReadAuthHeaderForDirectRead($jobState['storage_path']);
            $reader = new RemoteZipReader($zipUrl, $authHeadersProvider);

            try {
                $reader->primeFileSize();
            } catch (Exception $sizeEx) {
                if (!isCapExceededError($sizeEx)) {
                    throw $sizeEx;
                }

                error_log("process_media_batch[{$jobState['chat_id']}]: cap esaurito su account {$jobState['storage_account_id']}, cerco account alternativo");
                $fileSizeEstimate = 0;

                try {
                    $dbTmp = Database::getInstance()->getPDO();
                    $sizeStmt = $dbTmp->prepare("SELECT size FROM uploaded_files WHERE chat_id = ? AND storage_path = ? ORDER BY id DESC LIMIT 1");
                    $sizeStmt->execute([$jobState['chat_id'], $jobState['storage_path']]);
                    $fileSizeEstimate = (int)($sizeStmt->fetchColumn() ?: 0);
                } catch (Exception $ignore) {}

                $altProvider = $storageManager->getAlternativeRemoteReadProvider($jobState['storage_account_id'], $fileSizeEstimate);

                if (!$altProvider) {
                    throw new Exception(
                        'Il cap Backblaze dell\'account corrente e\' esaurito e non e\' disponibile nessun account alternativo con quota sufficiente. ' .
                        'Alza il cap su Backblaze oppure attendi il reset. ' . formatWaitUntilMidnightPacific() .
                        ' Dettaglio originale: ' . $sizeEx->getMessage()
                    );
                }

                $newDestPath = 'users/' . $jobState['owner_id'] . '/chats/' . $jobState['chat_id'] . '/original.zip';
                $copyResult = advanceCrossAccountCopy($targetDir, $provider, $altProvider, $jobState['storage_path'], $newDestPath);

                if (!$copyResult['done']) {
                    echo json_encode([
                        'success' => true,
                        'done' => false,
                        'processed' => $jobState['next_index'],
                        'total' => count($jobState['media_entries']),
                        'phase' => 'copying_zip',
                        'copied_bytes' => $copyResult['processed_bytes'],
                        'copy_total_bytes' => $copyResult['total_bytes'],
                    ]);
                    exit;
                }

                $jobState['storage_account_id'] = $altProvider->getAccountId();
                $jobState['storage_path'] = $newDestPath;
                atomicWriteJson($jobPath, $jobState);
                $provider = $altProvider;
                $zipUrl = $provider->getDirectReadUrl($jobState['storage_path']);
                $authHeadersProvider = $provider->getReadAuthHeaderForDirectRead($jobState['storage_path']);
                $reader = new RemoteZipReader($zipUrl, $authHeadersProvider);
                $reader->primeFileSize();
                error_log("process_media_batch[{$jobState['chat_id']}]: passato ad account alternativo {$jobState['storage_account_id']} dopo cap-exceeded");
            }

            $totalMedia = count($jobState['media_entries']);
            $startIndex = $jobState['next_index'];
            $endIndex = min($startIndex + $BATCH_SIZE, $totalMedia);
            $MAX_ATTEMPTS_PER_FILE = 3;

            if (!isset($jobState['failed_media'])) {
                $jobState['failed_media'] = [];
            }

            if (!isset($jobState['attempt_counts'])) {
                $jobState['attempt_counts'] = [];
            }

            for ($i = $startIndex; $i < $endIndex; $i++) {
                $entry = $jobState['media_entries'][$i];
                $originalName = basename($entry['name']);
                $safeName = safeBaseName(pathinfo($originalName, PATHINFO_FILENAME)) . '.' . strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
                $destinationPath = 'users/' . $jobState['owner_id'] . '/chats/' . $jobState['chat_id'] . '/media/' . $safeName;
                $attemptKey = (string)$i;
                $attempts = (int)($jobState['attempt_counts'][$attemptKey] ?? 0);

                if ($attempts >= $MAX_ATTEMPTS_PER_FILE) {
                    $jobState['failed_media'][] = [
                        'name' => $originalName,
                        'error' => "Superato il numero massimo di tentativi ($MAX_ATTEMPTS_PER_FILE) per questo file, viene saltato.",
                    ];
                    error_log("process_media_batch[{$jobState['chat_id']}]: '$originalName' definitivamente saltato dopo $attempts tentativi");
                    $jobState['next_index'] = $i + 1;
                    atomicWriteJson($jobPath, $jobState);
                    continue;
                }

                $jobState['attempt_counts'][$attemptKey] = $attempts + 1;
                atomicWriteJson($jobPath, $jobState);
                $t0 = microtime(true);

                try {
                    $tmpMediaPath = revivoTempDir() . '/media_batch_' . uniqid();
                    $reader->readEntryToFile($entry, $tmpMediaPath);
                    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
                    $mediaContentHash = null;

                    if ($ext === 'webp') {
                        $mediaContentHash = @md5_file($tmpMediaPath);
                    }

                    $mediaProvider = null;
                    $uploadResult = null;
                    $lastUploadEx = null;

                    try {
                        $mediaSize = filesize($tmpMediaPath);
                        $candidates = $storageManager->getMediaUploadCandidates($mediaSize, $provider);

                        foreach ($candidates as $cand) {
                            try {
                                $uploadResult = $cand->upload($tmpMediaPath, $destinationPath);

                                if ($uploadResult) {
                                    $mediaProvider = $cand;
                                    break;
                                }
                            } catch (Exception $upEx) {
                                $lastUploadEx = $upEx;
                                error_log("process_media_batch[{$jobState['chat_id']}]: upload di '$originalName' su {$cand->getProviderName()}#{$cand->getAccountId()} fallito: " . $upEx->getMessage());
                            }
                        }
                    } finally {
                        if (file_exists($tmpMediaPath)) unlink($tmpMediaPath);
                    }

                    if (!$mediaProvider) {
                        throw $lastUploadEx ?? new Exception("Nessun provider disponibile per '$originalName'.");
                    }

                    $jobState['processed_media'][] = [
                        'name' => $originalName,
                        'type' => $ext,
                        'provider' => $mediaProvider->getProviderName(),
                        'storage_account_id' => $mediaProvider->getAccountId(),
                        'storage_path' => $destinationPath,
                        'storage_file_id' => $uploadResult['file_id'] ?? $destinationPath,
                        'contentHash' => $mediaContentHash ?: null,
                    ];
                    error_log("process_media_batch[{$jobState['chat_id']}]: '$originalName' completato in " . round(microtime(true) - $t0, 2) . "s");
                } catch (Exception $mediaEx) {
                    if (isCapExceededError($mediaEx)) {
                        error_log("process_media_batch[{$jobState['chat_id']}]: cap esaurito durante '$originalName', interrompo il batch senza consumare tentativi");
                        $jobState['attempt_counts'][$attemptKey] = $attempts;
                        atomicWriteJson($jobPath, $jobState);
                        respondCapExceeded($mediaEx->getMessage());
                    }

                    $attempts++;
                    error_log("process_media_batch[{$jobState['chat_id']}]: '$originalName' fallito (tentativo $attempts/$MAX_ATTEMPTS_PER_FILE): " . $mediaEx->getMessage());

                    if ($attempts >= $MAX_ATTEMPTS_PER_FILE) {
                        $jobState['failed_media'][] = [
                            'name' => $originalName,
                            'error' => $mediaEx->getMessage(),
                        ];
                        error_log("process_media_batch[{$jobState['chat_id']}]: '$originalName' definitivamente saltato dopo $attempts tentativi");
                    } else {
                        atomicWriteJson($jobPath, $jobState);
                        echo json_encode([
                            'success' => true,
                            'done' => false,
                            'processed' => $jobState['next_index'],
                            'total' => $totalMedia,
                            'retrying' => $originalName,
                        ]);
                        exit;
                    }
                }

                $jobState['next_index'] = $i + 1;
            }

            $done = $jobState['next_index'] >= $totalMedia;
            atomicWriteJson($jobPath, $jobState);

            if (!$done) {
                echo json_encode([
                    'success' => true,
                    'done' => false,
                    'processed' => $endIndex,
                    'total' => $totalMedia,
                ]);
                exit;
            }

            finalizeMediaJob($jobState, $targetDir, $jobPath, $provider);
            echo json_encode([
                'success' => true,
                'done' => true,
                'processed' => $totalMedia,
                'total' => $totalMedia,
                'chat_id' => $jobState['chat_id'],
            ]);
        } catch (Exception $e) {
            if (isCapExceededError($e)) {
                respondCapExceeded($e->getMessage());
            }

            http_response_code(500);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }

        exit;
    }

    if ($action === 'upload_multipart_abort') {
        $input = json_decode(file_get_contents('php://input'), true);
        $chatId = $input['chat_id'] ?? '';
        $uploadId = $input['upload_id'] ?? '';

        if (!$chatId || !$uploadId) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Parametri mancanti: chat_id, upload_id']);
            exit;
        }

        $db = Database::getInstance()->getPDO();
        $stmt = $db->prepare("SELECT storage_account_id, storage_path FROM uploaded_files WHERE chat_id = ? AND storage_file_id = ? AND user_id = ? AND upload_status = 'uploading'");
        $stmt->execute([$chatId, $uploadId, $currentUser['id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row) {
            $provider = $storageManager->getProviderById($row['storage_account_id']);

            if ($provider && method_exists($provider, 'abortMultipartUpload')) {
                try {
                    $provider->abortMultipartUpload($row['storage_path'], $uploadId);
                } catch (Exception $e) {
                    error_log("upload_multipart_abort: errore ignorato: " . $e->getMessage());
                }
            }

            $update = $db->prepare("UPDATE uploaded_files SET upload_status = 'aborted' WHERE chat_id = ? AND storage_file_id = ? AND user_id = ?");
            $update->execute([$chatId, $uploadId, $currentUser['id']]);
        }

        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'upload_multipart_diagnose_direct') {
        $accountId = intval($_GET['account_id'] ?? 0);
        $provider = $storageManager->getProviderById($accountId);

        if (!$provider || !method_exists($provider, 'supportsDirectClientUpload') || !$provider->supportsDirectClientUpload()) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Account non valido o non abilitato per upload diretto. Passa account_id=1 o account_id=2.']);
            exit;
        }

        $testPath = 'diagnostics/cors-test-' . bin2hex(random_bytes(4)) . '.txt';
        $result = ['success' => true, 'account_id' => $accountId, 'steps' => []];

        try {
            $uploadId = $provider->initiateMultipartUpload($testPath);
            $result['steps'][] = ['step' => 'initiateMultipartUpload', 'ok' => (bool)$uploadId, 'upload_id' => $uploadId];
            $url = $provider->generatePresignedPartUrl($testPath, $uploadId, 1);
            $result['steps'][] = ['step' => 'generatePresignedPartUrl', 'ok' => (bool)$url, 'url' => $url];
            $testData = 'diagnostica revivo ' . date('c');
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT');
            curl_setopt($ch, CURLOPT_POSTFIELDS, $testData);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_HEADER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 30);
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);
            curl_close($ch);
            $etagFound = false;

            if ($response !== false) {
                $parts = explode("\r\n\r\n", $response, 2);
                $headers = $parts[0] ?? '';
                $etagFound = stripos($headers, 'ETag:') !== false;
            }

            $result['steps'][] = [
                'step' => 'server_side_test_put',
                'ok' => $httpCode >= 200 && $httpCode < 300,
                'http_code' => $httpCode,
                'curl_error' => $curlErr ?: null,
                'etag_header_present' => $etagFound,
                'response_preview' => substr($response ?: '', 0, 500),
            ];

            if ($httpCode >= 200 && $httpCode < 300) {
                $result['diagnosis'] = $etagFound
                    ? 'La firma e la richiesta funzionano correttamente dal server. Se il browser continua a fallire con "senza ETag", il bucket probabilmente NON ha la regola CORS con ExposeHeaders che include ETag.'
                    : 'PUT riuscito ma senza header ETag nella risposta anche lato server: verifica se questa configurazione di Backblaze B2 restituisce sempre ETag per le UploadPart (potrebbe essere un comportamento specifico del bucket/regione).';
            } else {
                $result['diagnosis'] = 'Il PUT e\' fallito anche dal server (fuori da qualsiasi CORS del browser): il problema e\' nella firma AWS4 o nelle credenziali, non nel CORS. Controlla response_preview per il codice errore S3 esatto (es. SignatureDoesNotMatch, RequestTimeTooSkewed, AccessDenied).';
            }

            try { $provider->abortMultipartUpload($testPath, $uploadId); } catch (Exception $ignore) {}
        } catch (Exception $e) {
            $result['success'] = false;
            $result['error'] = $e->getMessage();
        }

        echo json_encode($result);
        exit;
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Azione non valida']);
    exit;
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage(),
        'file' => $e->getFile(),
        'line' => $e->getLine()
    ]);
}
