<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function out($code, $data) {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function fail($code, $msg) { out($code, ['success' => false, 'error' => $msg]); }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail(405, 'Metodo non consentito');
if (!function_exists('curl_init')) fail(500, 'Estensione cURL non disponibile sul server');

$cfgFile = __DIR__ . '/cloudflare_config.php';
$cfg = is_file($cfgFile) ? include $cfgFile : null;
if (!is_array($cfg) || empty($cfg['api_token'])) fail(500, 'Configurazione Cloudflare mancante (cloudflare_config.php)');

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '') {
    $oh = parse_url($origin, PHP_URL_HOST);
    $hh = preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? '');
    if (!$oh || strcasecmp($oh, $hh) !== 0) fail(403, 'Origine non consentita');
}

function request_token() {
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if ($h === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) { if (strtolower($k) === 'authorization') { $h = $v; break; } }
    }
    if ($h !== '' && stripos($h, 'Bearer ') === 0) return trim(substr($h, 7));
    return isset($_GET['auth_token']) ? (string)$_GET['auth_token'] : '';
}

function is_logged_in($cfg, $token) {
    if (array_key_exists('require_auth', $cfg) && !$cfg['require_auth']) return true;
    try {
        require_once __DIR__ . '/includes/Database.php';
        require_once __DIR__ . '/includes/Auth.php';
        return (bool) Auth::currentUser();
    } catch (Throwable $e) {
        error_log('transcribe auth: ' . $e->getMessage());
        return false;
    }
}

function rate_limited($key, $limit, $window) {
    $f = sys_get_temp_dir() . '/revivo_tr_' . md5($key) . '.json';
    $now = time();
    $hits = [];
    if (is_file($f)) {
        $d = json_decode((string)@file_get_contents($f), true);
        if (is_array($d)) {
            foreach ($d as $t) { if ($t > $now - $window) $hits[] = $t; }
        }
    }
    if (count($hits) >= $limit) return true;
    $hits[] = $now;
    @file_put_contents($f, json_encode($hits), LOCK_EX);
    return false;
}

$token = request_token();
if (!is_logged_in($cfg, $token)) fail(401, 'Non autorizzato: accedi di nuovo');

$ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? ($_SERVER['REMOTE_ADDR'] ?? '');
$limit = isset($cfg['rate_limit']) ? (int)$cfg['rate_limit'] : 40;
$window = isset($cfg['rate_window']) ? (int)$cfg['rate_window'] : 600;
if (rate_limited($token !== '' ? $token : $ip, $limit, $window)) fail(429, 'Troppe richieste, riprova tra qualche minuto');

$audio = file_get_contents('php://input');
if ($audio === false || $audio === '') fail(400, 'Audio mancante');
$maxBytes = isset($cfg['max_bytes']) ? (int)$cfg['max_bytes'] : 25 * 1024 * 1024;
if (strlen($audio) > $maxBytes) fail(413, 'Audio troppo grande');

$lang = isset($_GET['language']) ? strtolower((string)$_GET['language']) : '';
if (!preg_match('/^[a-z]{2}$/', $lang)) $lang = '';

function cf_request($method, $url, $token, $payload) {
    $ch = curl_init($url);
    $opts = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
        CURLOPT_TIMEOUT => 180,
        CURLOPT_CONNECTTIMEOUT => 10,
    ];
    if ($payload !== null) $opts[CURLOPT_POSTFIELDS] = json_encode($payload);
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false) return [0, null, $err ?: 'Connessione a Cloudflare non riuscita'];
    return [$code, json_decode($body, true), ''];
}
function cf_error($j, $code) {
    if (is_array($j) && !empty($j['errors'][0]['message'])) return $j['errors'][0]['message'];
    return 'Cloudflare ha risposto HTTP ' . $code;
}

$cfToken = $cfg['api_token'];
$account = isset($cfg['account_id']) ? trim($cfg['account_id']) : '';
if ($account === '') {
    $cache = sys_get_temp_dir() . '/revivo_cf_account_' . md5($cfToken) . '.txt';
    if (is_file($cache)) $account = trim((string)@file_get_contents($cache));
    if ($account === '') {
        list($c, $j, $e) = cf_request('GET', 'https://api.cloudflare.com/client/v4/accounts?per_page=5', $cfToken, null);
        if ($e !== '') fail(502, $e);
        if (!is_array($j) || empty($j['success']) || empty($j['result'][0]['id'])) {
            fail(500, "Impossibile ricavare l'ID account Cloudflare: scrivilo in cloudflare_config.php (account_id)");
        }
        $account = $j['result'][0]['id'];
        @file_put_contents($cache, $account);
    }
}
if (!preg_match('/^[a-f0-9]{32}$/i', $account)) fail(500, 'ID account Cloudflare non valido');

$model = isset($cfg['model']) ? $cfg['model'] : '@cf/openai/whisper-large-v3-turbo';
$payload = ['audio' => base64_encode($audio), 'task' => 'transcribe', 'vad_filter' => true];
if ($lang !== '') $payload['language'] = $lang;
unset($audio);

list($code, $j, $err) = cf_request('POST', 'https://api.cloudflare.com/client/v4/accounts/' . $account . '/ai/run/' . $model, $cfToken, $payload);
if ($err !== '') fail(502, $err);
if (!is_array($j) || empty($j['success'])) fail(502, cf_error($j, $code));

$text = isset($j['result']['text']) ? trim((string)$j['result']['text']) : '';
out(200, ['success' => true, 'text' => $text]);
