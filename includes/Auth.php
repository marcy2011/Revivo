<?php
require_once __DIR__ . '/Database.php';

class Auth {
    const SESSION_COOKIE_NAME = 'revivo_session';
    const SESSION_LIFETIME_DAYS = 3650;

    public static function register($username, $email, $password) {
        $username = trim($username);
        $email = trim($email);

        if ($username === '' || $email === '' || $password === '') {
            return ['success' => false, 'error' => 'Username, email e password sono obbligatori'];
        }
        if (strlen($username) < 3 || strlen($username) > 50) {
            return ['success' => false, 'error' => 'Lo username deve essere tra 3 e 50 caratteri'];
        }
        if (!preg_match('/^[a-zA-Z0-9_.]+$/', $username)) {
            return ['success' => false, 'error' => 'Lo username puo\' contenere solo lettere, numeri, punti e underscore'];
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'error' => 'Email non valida'];
        }
        if (strlen($password) < 8) {
            return ['success' => false, 'error' => 'La password deve essere di almeno 8 caratteri'];
        }

        $db = Database::getInstance()->getPDO();

        $stmt = $db->prepare("SELECT id FROM users WHERE username = ? OR email = ?");
        $stmt->execute([$username, $email]);
        if ($stmt->fetch()) {
            return ['success' => false, 'error' => 'Username o email gia\' in uso'];
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $db->prepare("INSERT INTO users (username, email, password_hash, created_at) VALUES (?, ?, ?, NOW())");
        $stmt->execute([$username, $email, $hash]);
        $userId = $db->lastInsertId();

        $token = self::createSession($userId);

        return [
            'success' => true,
            'user' => ['id' => (int)$userId, 'username' => $username, 'display_name' => null, 'email' => $email, 'profile_photo' => null],
            'token' => $token,
        ];
    }

    public static function login($username, $password) {
        $username = trim($username);
        if ($username === '' || $password === '') {
            return ['success' => false, 'error' => 'Username e password sono obbligatori'];
        }

        $db = Database::getInstance()->getPDO();
        $stmt = $db->prepare("SELECT id, username, display_name, email, password_hash, profile_photo FROM users WHERE username = ?");
        $stmt->execute([$username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user || !$user['password_hash'] || !password_verify($password, $user['password_hash'])) {
            return ['success' => false, 'error' => 'Username o password non corretti'];
        }

        $token = self::createSession($user['id']);

        return [
            'success' => true,
            'user' => [
                'id' => (int)$user['id'],
                'username' => $user['username'],
                'display_name' => $user['display_name'],
                'email' => $user['email'],
                'profile_photo' => $user['profile_photo'],
            ],
            'token' => $token,
        ];
    }

    public static function createSession($userId) {
        $db = Database::getInstance()->getPDO();
        $token = bin2hex(random_bytes(32));
        $expiresAt = (new DateTime('+' . self::SESSION_LIFETIME_DAYS . ' days'))->format('Y-m-d H:i:s');
        $stmt = $db->prepare("INSERT INTO sessions (token, user_id, created_at, expires_at) VALUES (?, ?, NOW(), ?)");
        $stmt->execute([$token, $userId, $expiresAt]);
        return $token;
    }

    private static function getTokenFromRequest($allowQueryToken = false) {
        if (!empty($_COOKIE[self::SESSION_COOKIE_NAME])) {
            return $_COOKIE[self::SESSION_COOKIE_NAME];
        }
        $headers = function_exists('getallheaders') ? getallheaders() : [];
        foreach ($headers as $k => $v) {
            if (strtolower($k) === 'authorization' && stripos($v, 'Bearer ') === 0) {
                return substr($v, 7);
            }
        }
        if ($allowQueryToken && !empty($_GET['auth_token'])) {
            return $_GET['auth_token'];
        }
        return null;
    }

    public static function currentUser($allowQueryToken = false) {
        $token = self::getTokenFromRequest($allowQueryToken);
        if (!$token || !preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }

        $db = Database::getInstance()->getPDO();
        $stmt = $db->prepare("
            SELECT u.id, u.username, u.display_name, u.email, u.profile_photo, s.expires_at
            FROM sessions s
            JOIN users u ON u.id = s.user_id
            WHERE s.token = ?
        ");
        $stmt->execute([$token]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }
        if (strtotime($row['expires_at']) < time()) {
            $del = $db->prepare("DELETE FROM sessions WHERE token = ?");
            $del->execute([$token]);
            return null;
        }

        return [
            'id' => (int)$row['id'],
            'username' => $row['username'],
            'display_name' => $row['display_name'],
            'email' => $row['email'],
            'profile_photo' => $row['profile_photo'],
        ];
    }

    public static function requireAuth($allowQueryToken = false) {
        $user = self::currentUser($allowQueryToken);
        if (!$user) {
            http_response_code(401);
            echo json_encode(['success' => false, 'error' => 'Non autenticato. Effettua il login.']);
            exit;
        }
        return $user;
    }

    public static function logout() {
        $token = self::getTokenFromRequest();
        if ($token) {
            $db = Database::getInstance()->getPDO();
            $stmt = $db->prepare("DELETE FROM sessions WHERE token = ?");
            $stmt->execute([$token]);
        }
        setcookie(self::SESSION_COOKIE_NAME, '', time() - 3600, '/', '', true, true);
    }

    public static function setSessionCookie($token) {
        setcookie(self::SESSION_COOKIE_NAME, $token, [
            'expires' => time() + (self::SESSION_LIFETIME_DAYS * 86400),
            'path' => '/',
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}
