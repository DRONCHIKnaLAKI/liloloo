<?php
require_once 'config.php';

class Auth {
    private $db;
    
    public function __construct() {
        $this->db = new Database();
    }
    
    // Проверка Steam ID
    public function verifySteamId($steamId) {
        // Проверка формата Steam ID
        if (!preg_match('/^7656119[0-9]{10}$/', $steamId)) {
            return false;
        }
        
        // Дополнительная проверка через Steam API (опционально)
        if (STEAM_API_KEY) {
            return $this->verifySteamIdWithAPI($steamId);
        }
        
        return true;
    }
    
    // Проверка через Steam Web API
    private function verifySteamIdWithAPI($steamId) {
        $url = "https://api.steampowered.com/ISteamUser/GetPlayerSummaries/v0002/?key=" . STEAM_API_KEY . "&steamids=" . $steamId;
        
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        
        if ($httpCode === 200) {
            $data = json_decode($response, true);
            return !empty($data['response']['players']);
        }
        
        return false;
    }
    
    // Создание JWT токена
    public function createToken($steamId, $expiration = 3600) {
        $header = json_encode(['typ' => 'JWT', 'alg' => 'HS256']);
        $payload = json_encode([
            'steam_id' => $steamId,
            'exp' => time() + $expiration,
            'iat' => time()
        ]);
        
        $base64Header = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($header));
        $base64Payload = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($payload));
        
        $signature = hash_hmac('sha256', $base64Header . "." . $base64Payload, JWT_SECRET, true);
        $base64Signature = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($signature));
        
        return $base64Header . "." . $base64Payload . "." . $base64Signature;
    }
    
    // Проверка JWT токена
    public function verifyToken($token) {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return false;
        }
        
        list($base64Header, $base64Payload, $base64Signature) = $parts;
        
        $signature = hash_hmac('sha256', $base64Header . "." . $base64Payload, JWT_SECRET, true);
        $expectedSignature = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($signature));
        
        if (!hash_equals($expectedSignature, $base64Signature)) {
            return false;
        }
        
        $payload = json_decode(base64_decode(str_replace(['-', '_'], ['+', '/'], $base64Payload)), true);
        
        if (!$payload || $payload['exp'] < time()) {
            return false;
        }
        
        return $payload;
    }
    
    // Получение текущего пользователя
    public function getCurrentUser() {
        $headers = getallheaders();
        $authHeader = $headers['Authorization'] ?? '';
        
        if (preg_match('/Bearer\s+(.*)$/i', $authHeader, $matches)) {
            $token = $matches[1];
            $payload = $this->verifyToken($token);
            
            if ($payload) {
                return $this->db->getPlayer($payload['steam_id']);
            }
        }
        
        return null;
    }
    
    // Проверка прав доступа
    public function hasPermission($steamId, $permission) {
        $vip = $this->db->getVipStatus($steamId);
        if (!$vip) {
            return false;
        }
        
        $permissions = json_decode($vip['permissions'], true);
        return in_array($permission, $permissions);
    }
    
    // Проверка является ли пользователь админом
    public function isAdmin($steamId) {
        // Здесь можно добавить проверку админских прав
        // Например, через отдельную таблицу админов
        $adminSteamIds = [
            '76561198000000000', // Замените на реальные Steam ID админов
            // Добавьте другие Steam ID админов
        ];
        
        return in_array($steamId, $adminSteamIds);
    }
    
    // Шифрование данных
    public function encrypt($data) {
        $iv = openssl_random_pseudo_bytes(16);
        $encrypted = openssl_encrypt($data, 'AES-256-CBC', ENCRYPTION_KEY, 0, $iv);
        return base64_encode($iv . $encrypted);
    }
    
    // Расшифровка данных
    public function decrypt($encryptedData) {
        $data = base64_decode($encryptedData);
        $iv = substr($data, 0, 16);
        $encrypted = substr($data, 16);
        return openssl_decrypt($encrypted, 'AES-256-CBC', ENCRYPTION_KEY, 0, $iv);
    }
    
    // Генерация случайного ключа
    public function generateApiKey($length = 32) {
        return bin2hex(random_bytes($length));
    }
    
    // Проверка IP адреса (защита от брутфорса)
    public function checkIpRateLimit($ip, $maxAttempts = 10, $timeWindow = 300) {
        $key = 'rate_limit_' . md5($ip);
        
        // В реальной реализации используйте Redis или Memcached
        // Здесь упрощенная версия с файлами
        $file = sys_get_temp_dir() . '/' . $key;
        
        if (file_exists($file)) {
            $data = json_decode(file_get_contents($file), true);
            if ($data['count'] >= $maxAttempts && (time() - $data['first_attempt']) < $timeWindow) {
                return false;
            }
            if ((time() - $data['first_attempt']) >= $timeWindow) {
                unlink($file);
            }
        }
        
        return true;
    }
    
    // Запись попытки входа
    public function recordLoginAttempt($ip, $success = false) {
        $key = 'rate_limit_' . md5($ip);
        $file = sys_get_temp_dir() . '/' . $key;
        
        if (file_exists($file)) {
            $data = json_decode(file_get_contents($file), true);
            $data['count']++;
        } else {
            $data = [
                'count' => 1,
                'first_attempt' => time(),
                'last_attempt' => time()
            ];
        }
        
        $data['last_attempt'] = time();
        $data['success'] = $success;
        
        file_put_contents($file, json_encode($data));
    }
    
    // Очистка старых записей rate limit
    public function cleanupRateLimit() {
        $tempDir = sys_get_temp_dir();
        $files = glob($tempDir . '/rate_limit_*');
        
        foreach ($files as $file) {
            if (file_exists($file)) {
                $data = json_decode(file_get_contents($file), true);
                if ((time() - $data['first_attempt']) > 3600) { // 1 час
                    unlink($file);
                }
            }
        }
    }
}
?>
