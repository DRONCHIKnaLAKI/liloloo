<?php
require_once 'config.php';

class Database {
    private $pdo;
    
    public function __construct() {
        try {
            $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4";
            $this->pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false
            ]);
        } catch (PDOException $e) {
            error_log("Database connection failed: " . $e->getMessage());
            throw new Exception("Database connection failed");
        }
    }
    
    // Товары
    public function getItems($category = '', $search = '', $page = 1, $limit = 20) {
        $offset = ($page - 1) * $limit;
        $sql = "SELECT * FROM items WHERE is_active = 1";
        $params = [];
        
        if ($category) {
            $sql .= " AND category_id = (SELECT id FROM categories WHERE slug = ?)";
            $params[] = $category;
        }
        
        if ($search) {
            $sql .= " AND (name LIKE ? OR description LIKE ?)";
            $params[] = "%$search%";
            $params[] = "%$search%";
        }
        
        $sql .= " ORDER BY sort_order ASC, name ASC LIMIT ? OFFSET ?";
        $params[] = $limit;
        $params[] = $offset;
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }
    
    public function getItemsCount($category = '', $search = '') {
        $sql = "SELECT COUNT(*) FROM items WHERE is_active = 1";
        $params = [];
        
        if ($category) {
            $sql .= " AND category_id = (SELECT id FROM categories WHERE slug = ?)";
            $params[] = $category;
        }
        
        if ($search) {
            $sql .= " AND (name LIKE ? OR description LIKE ?)";
            $params[] = "%$search%";
            $params[] = "%$search%";
        }
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }
    
    public function createItem($data) {
        $sql = "INSERT INTO items (name, description, category_id, item_type, item_id, price, old_price, currency, quantity, image_url, is_popular, item_data) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            $data['name'],
            $data['description'],
            $data['category_id'],
            $data['item_type'],
            $data['item_id'],
            $data['price'],
            $data['old_price'] ?? null,
            $data['currency'] ?? 'RUB',
            $data['quantity'] ?? 1,
            $data['image_url'] ?? null,
            $data['is_popular'] ?? false,
            json_encode($data['item_data'] ?? [])
        ]);
        
        return $this->pdo->lastInsertId();
    }
    
    // Заказы
    public function getOrders($steamId = '', $status = '', $page = 1, $limit = 20) {
        $offset = ($page - 1) * $limit;
        $sql = "SELECT * FROM orders WHERE 1=1";
        $params = [];
        
        if ($steamId) {
            $sql .= " AND steam_id = ?";
            $params[] = $steamId;
        }
        
        if ($status) {
            $sql .= " AND status = ?";
            $params[] = $status;
        }
        
        $sql .= " ORDER BY created_at DESC LIMIT ? OFFSET ?";
        $params[] = $limit;
        $params[] = $offset;
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }
    
    public function getOrdersCount($steamId = '', $status = '') {
        $sql = "SELECT COUNT(*) FROM orders WHERE 1=1";
        $params = [];
        
        if ($steamId) {
            $sql .= " AND steam_id = ?";
            $params[] = $steamId;
        }
        
        if ($status) {
            $sql .= " AND status = ?";
            $params[] = $status;
        }
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }
    
    public function createOrder($data) {
        // Сначала создаем или получаем игрока
        $playerId = $this->getOrCreatePlayer($data['steam_id'], $data['display_name'] ?? 'Unknown');
        
        $orderId = 'ORD_' . time() . '_' . substr(md5(uniqid()), 0, 8);
        
        $sql = "INSERT INTO orders (order_id, player_id, steam_id, status, total_amount, currency, payment_method, items) VALUES (?, ?, ?, 'pending', ?, ?, ?, ?)";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            $orderId,
            $playerId,
            $data['steam_id'],
            $data['total_amount'],
            $data['currency'] ?? 'RUB',
            $data['payment_method'] ?? 'qiwi',
            json_encode($data['items'])
        ]);
        
        return $orderId;
    }
    
    public function updateOrder($orderId, $data) {
        $sql = "UPDATE orders SET status = ?, delivered_at = ?, updated_at = NOW() WHERE order_id = ?";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            $data['status'],
            $data['status'] === 'delivered' ? date('Y-m-d H:i:s') : null,
            $orderId
        ]);
    }
    
    public function updateOrderStatus($orderId, $status) {
        $sql = "UPDATE orders SET status = ?, delivered_at = ?, updated_at = NOW() WHERE order_id = ?";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            $status,
            $status === 'delivered' ? date('Y-m-d H:i:s') : null,
            $orderId
        ]);
    }
    
    // Игроки
    public function getPlayer($steamId) {
        $sql = "SELECT * FROM players WHERE steam_id = ?";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$steamId]);
        return $stmt->fetch();
    }
    
    public function createPlayer($data) {
        $sql = "INSERT INTO players (steam_id, display_name, email) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE display_name = VALUES(display_name), last_seen = NOW()";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            $data['steam_id'],
            $data['display_name'],
            $data['email'] ?? null
        ]);
        
        return $this->pdo->lastInsertId() ?: $this->getPlayer($data['steam_id'])['id'];
    }
    
    public function getOrCreatePlayer($steamId, $displayName) {
        $player = $this->getPlayer($steamId);
        if ($player) {
            return $player['id'];
        }
        
        return $this->createPlayer([
            'steam_id' => $steamId,
            'display_name' => $displayName
        ]);
    }
    
    // Платежи
    public function createPayment($data) {
        $sql = "INSERT INTO payments (payment_id, order_id, player_id, steam_id, amount, currency, payment_method, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?)";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            $data['payment_id'],
            $data['order_id'],
            $data['player_id'],
            $data['steam_id'],
            $data['amount'],
            $data['currency'],
            $data['payment_method'],
            $data['status']
        ]);
    }
    
    public function getPayment($paymentId) {
        $sql = "SELECT * FROM payments WHERE payment_id = ?";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$paymentId]);
        return $stmt->fetch();
    }
    
    public function updatePaymentStatus($paymentId, $status, $externalId = null) {
        $sql = "UPDATE payments SET status = ?, external_id = ?, paid_at = ?, updated_at = NOW() WHERE payment_id = ?";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            $status,
            $externalId,
            $status === 'paid' ? date('Y-m-d H:i:s') : null,
            $paymentId
        ]);
    }
    
    // VIP
    public function getVipStatus($steamId) {
        $sql = "SELECT vs.*, p.display_name FROM vip_status vs 
                JOIN players p ON vs.player_id = p.id 
                WHERE vs.steam_id = ? AND vs.is_active = 1 AND vs.end_date > NOW()";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$steamId]);
        return $stmt->fetch();
    }
    
    public function setVipStatus($data) {
        $playerId = $this->getOrCreatePlayer($data['steam_id'], $data['display_name'] ?? 'Unknown');
        
        // Деактивируем старый VIP статус
        $sql = "UPDATE vip_status SET is_active = 0 WHERE player_id = ?";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$playerId]);
        
        // Создаем новый VIP статус
        $endDate = date('Y-m-d H:i:s', strtotime("+{$data['days']} days"));
        $permissions = $this->getVipPermissions($data['vip_type']);
        
        $sql = "INSERT INTO vip_status (player_id, steam_id, vip_type, start_date, end_date, is_active, permissions) VALUES (?, ?, ?, NOW(), ?, 1, ?)";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            $playerId,
            $data['steam_id'],
            $data['vip_type'],
            $endDate,
            json_encode($permissions)
        ]);
    }
    
    public function removeVipStatus($steamId) {
        $sql = "UPDATE vip_status SET is_active = 0 WHERE steam_id = ?";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$steamId]);
    }
    
    private function getVipPermissions($vipType) {
        $permissions = [
            'vip' => ['vip.use', 'vip.chat', 'vip.teleport'],
            'vip+' => ['vip.use', 'vip.chat', 'vip.teleport', 'vip.kit', 'vip.home'],
            'vip++' => ['vip.use', 'vip.chat', 'vip.teleport', 'vip.kit', 'vip.home', 'vip.god', 'vip.fly']
        ];
        
        return $permissions[$vipType] ?? [];
    }
    
    // Статистика
    public function getServerStats() {
        $sql = "SELECT 
                    COUNT(DISTINCT p.id) as total_players,
                    COUNT(DISTINCT o.id) as total_orders,
                    COALESCE(SUM(o.total_amount), 0) as total_revenue,
                    COUNT(DISTINCT vs.id) as active_vip
                FROM players p
                LEFT JOIN orders o ON p.id = o.player_id
                LEFT JOIN vip_status vs ON p.id = vs.player_id AND vs.is_active = 1 AND vs.end_date > NOW()";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute();
        return $stmt->fetch();
    }
    
    // Логирование
    public function log($level, $message, $context = [], $steamId = null) {
        $sql = "INSERT INTO logs (level, message, context, steam_id, ip_address, user_agent) VALUES (?, ?, ?, ?, ?, ?)";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            $level,
            $message,
            json_encode($context),
            $steamId,
            $_SERVER['REMOTE_ADDR'] ?? null,
            $_SERVER['HTTP_USER_AGENT'] ?? null
        ]);
    }
}
?>
