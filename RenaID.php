<?php
require_once __DIR__ . '/includes/Database.php';
require_once __DIR__ . '/includes/Auth.php';

class RenaID {
    const COOKIE = 'revivo_rena_oauth';
    const MAX_AGE = 600;

    private static function cfg() {
        static $c = null;
        if ($c === null) $c = require __DIR__ . '/rena_config.php';
        return $c;
    }

    private static function b64url($raw) {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function setCookie($value, $expires, $sameSite = 'Lax') {
        setcookie(self::COOKIE, $value, [
            'expires' => $expires, 'path' => '/', 'secure' => true,
            'httponly' => true,
            'samesite' => $sameSite,
        ]);
    }

    public static function isEmbedFlow() {
        $s = json_decode(base64_decode($_COOKIE[self::COOKIE] ?? '', true) ?: '', true);
        return is_array($s) && !empty($s['e']);
    }

    public static function flowId() {
        $s = json_decode(base64_decode($_COOKIE[self::COOKIE] ?? '', true) ?: '', true);
        $f = is_array($s) ? (string)($s['f'] ?? '') : '';
        return preg_match('/^[a-f0-9]{64}$/', $f) ? $f : null;
    }

    private static function flowTable() {
        $db = Database::getInstance()->getPDO();
        $db->exec('CREATE TABLE IF NOT EXISTS rena_flows (
            flow CHAR(64) NOT NULL PRIMARY KEY,
            token CHAR(64) NULL,
            error VARCHAR(30) NULL,
            created INT NOT NULL
        )');
        $db->prepare('DELETE FROM rena_flows WHERE created < ?')->execute([time() - 900]);
        return $db;
    }

    public static function storeFlow($flow, $token, $error) {
        $db = self::flowTable();
        $db->prepare('REPLACE INTO rena_flows (flow, token, error, created) VALUES (?, ?, ?, ?)')
           ->execute([$flow, $token, $error, time()]);
    }

    public static function pollFlow($flow) {
        if (!preg_match('/^[a-f0-9]{64}$/', (string)$flow)) return ['status' => 'error'];
        $db = self::flowTable();
        $st = $db->prepare('SELECT token, error FROM rena_flows WHERE flow = ?');
        $st->execute([$flow]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return ['status' => 'pending'];
        $db->prepare('DELETE FROM rena_flows WHERE flow = ?')->execute([$flow]);
        return $r['token'] ? ['status' => 'ok', 'token' => $r['token']]
                           : ['status' => 'error', 'error' => $r['error'] ?: 'server'];
    }

    public static function start() {
        $c = self::cfg();
        $state    = bin2hex(random_bytes(16));
        $verifier = self::b64url(random_bytes(32));
        $challenge = self::b64url(hash('sha256', $verifier, true));
        $embed = !empty($_GET['embed']);
        $flow = (isset($_GET['flow']) && preg_match('/^[a-f0-9]{64}$/', (string)$_GET['flow'])) ? $_GET['flow'] : null;

        self::setCookie(base64_encode(json_encode(['s' => $state, 'v' => $verifier, 't' => time(), 'e' => $embed ? 1 : 0, 'f' => $flow])),
                        time() + self::MAX_AGE, $embed ? 'None' : 'Lax');

        $params = [
            'response_type'         => 'code',
            'client_id'             => $c['client_id'],
            'redirect_uri'          => $c['redirect_uri'],
            'scope'                 => 'profile',
            'state'                 => $state,
            'code_challenge'        => $challenge,
            'code_challenge_method' => 'S256',
        ];
        if ($embed) $params['embed'] = '1';
        $url = $c['authorize_url'] . '?' . http_build_query($params);
        header('Location: ' . $url);
        exit;
    }

    public static function handleCallback(array $query) {
        $c = self::cfg();

        $raw = $_COOKIE[self::COOKIE] ?? '';
        self::setCookie('', time() - 3600, self::isEmbedFlow() ? 'None' : 'Lax'); 
        $saved = json_decode(base64_decode($raw, true) ?: '', true);

        if (!is_array($saved) || empty($saved['s']) || empty($saved['v'])
            || (time() - (int)($saved['t'] ?? 0)) > self::MAX_AGE
            || !hash_equals($saved['s'], (string)($query['state'] ?? ''))) {
            return ['success' => false, 'code' => 'state'];  
        }
        if (!empty($query['error'])) {
            return ['success' => false, 'code' => ($query['error'] === 'access_denied') ? 'access_denied' : 'server'];
        }
        $code = (string)($query['code'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/', $code)) return ['success' => false, 'code' => 'server'];

        try {
            $tok = self::http('POST', $c['token_url'], [
                'grant_type' => 'authorization_code', 'code' => $code,
                'redirect_uri' => $c['redirect_uri'], 'client_id' => $c['client_id'],
                'client_secret' => $c['client_secret'], 'code_verifier' => $saved['v'],
            ]);
            if (empty($tok['access_token'])) throw new Exception('token mancante');

            $info = self::http('POST', $c['userinfo_url'], ['access_token' => $tok['access_token']],
                               ['Authorization: Bearer ' . $tok['access_token']]);
            if (empty($info['sub']) || empty($info['username'])) throw new Exception('userinfo incompleto');

            $userId = self::findOrCreateUser((string)$info['sub'], (string)$info['username'], $info['profile_photo'] ?? null);
            return ['success' => true, 'token' => Auth::createSession($userId)];
        } catch (Throwable $e) {
            error_log('RenaID callback: ' . $e->getMessage());
            return ['success' => false, 'code' => 'server'];
        }
    }

    private static function http($method, $url, array $post, array $headers = []) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post),
            CURLOPT_HTTPHEADER => $headers,
        ]);
        $body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false) throw new Exception('cURL: ' . $err);
        $json = json_decode($body, true);
        if ($status >= 400 || !is_array($json)) throw new Exception("HTTP $status da $url");
        return $json;
    }

    private static function findOrCreateUser($sub, $renaUsername, $photoUrl) {
        $db = Database::getInstance()->getPDO();

        $stmt = $db->prepare('SELECT id, profile_photo FROM users WHERE rena_id_sub = ?');
        $stmt->execute([$sub]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            if (empty($row['profile_photo']) && $photoUrl) {
                $p = self::importPhoto($photoUrl, $sub);
                if ($p) $db->prepare('UPDATE users SET profile_photo = ? WHERE id = ?')->execute([$p, $row['id']]);
            }
            return (int)$row['id'];
        }

        $base = preg_replace('/[^a-zA-Z0-9_.]/', '_', $renaUsername);
        $base = substr($base, 0, 44);
        if (strlen($base) < 3) $base = str_pad($base, 3, '_');
        $photo = $photoUrl ? self::importPhoto($photoUrl, $sub) : null;

        for ($i = 0; $i < 8; $i++) {
            $username = $i === 0 ? $base : $base . '_' . ($i < 5 ? ($i + 1) : random_int(100, 9999));
            try {
                $stmt = $db->prepare('INSERT INTO users (username, email, password_hash, profile_photo, rena_id_sub, created_at) VALUES (?, NULL, NULL, ?, ?, NOW())');
                $stmt->execute([$username, $photo, $sub]);
                return (int)$db->lastInsertId();
            } catch (PDOException $e) {
                if ($e->getCode() !== '23000') throw $e;  
                $s = $db->prepare('SELECT id FROM users WHERE rena_id_sub = ?');
                $s->execute([$sub]);
                if ($r = $s->fetch(PDO::FETCH_ASSOC)) return (int)$r['id'];
            }
        }
        throw new Exception('impossibile generare uno username libero');
    }

    private static function importPhoto($url, $sub) {
        $c = self::cfg();
        $parts = parse_url($url);
        if (!$parts || ($parts['scheme'] ?? '') !== 'https' || strcasecmp($parts['host'] ?? '', $c['photo_host']) !== 0) return null;

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_NOPROGRESS => false,
            CURLOPT_PROGRESSFUNCTION => function ($r, $dlTotal, $dlNow) { return $dlNow > 5 * 1024 * 1024 ? 1 : 0; },
        ]);
        $data = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $fallback = $url; 
        if ($data === false || $status !== 200) return $fallback;

        $info = @getimagesizefromstring($data);
        $extByMime = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
        if (!$info || !isset($extByMime[$info['mime']])) return $fallback;

        $dir = __DIR__ . '/fp';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return $fallback;
        $name = 'rena_' . preg_replace('/[^a-zA-Z0-9]/', '', $sub) . '_' . bin2hex(random_bytes(4)) . '.' . $extByMime[$info['mime']];
        if (file_put_contents($dir . '/' . $name, $data) === false) return $fallback;

        return rtrim($c['public_base'], '/') . '/fp/' . $name;
    }
}
