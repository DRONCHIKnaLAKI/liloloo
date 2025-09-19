<?php
// Главный API файл для Rust Shop
require_once 'config.php';
require_once 'database.php';
require_once 'auth.php';
require_once 'payment.php';

// Установка заголовков
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-Key');

// Обработка preflight запросов
if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
    http_response_code(200);
    exit();
}

// Получение пути запроса
$request_uri = $_SERVER['REQUEST_URI'];
$path = parse_url($request_uri, PHP_URL_PATH);
$path = str_replace('/api/', '', $path);
$path = trim($path, '/');

// Получение метода запроса
$method = $_SERVER['REQUEST_METHOD'];

// Проверка API ключа
if (!verifyApiKey()) {
    sendResponse(['error' => 'Invalid API key'], 401);
    exit();
}

try {
    // Маршрутизация запросов
    switch ($path) {
        case 'items':
            handleItems($method);
            break;
        case 'orders':
            handleOrders($method);
            break;
        case 'players':
            handlePlayers($method);
            break;
        case 'payments':
            handlePayments($method);
            break;
        case 'vip':
            handleVip($method);
            break;
        case 'server':
            handleServer($method);
            break;
        case 'webhook/payment':
            handlePaymentWebhook($method);
            break;
        default:
            sendResponse(['error' => 'Endpoint not found'], 404);
    }
} catch (Exception $e) {
    error_log("API Error: " . $e->getMessage());
    sendResponse(['error' => 'Internal server error'], 500);
}

// Функция проверки API ключа
function verifyApiKey() {
    $headers = getallheaders();
    $apiKey = $headers['X-API-Key'] ?? $_GET['api_key'] ?? '';
    return $apiKey === API_KEY;
}

// Функция отправки ответа
function sendResponse($data, $statusCode = 200) {
    http_response_code($statusCode);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit();
}

// Обработка товаров
function handleItems($method) {
    $db = new Database();
    
    switch ($method) {
        case 'GET':
            $category = $_GET['category'] ?? '';
            $search = $_GET['search'] ?? '';
            $page = (int)($_GET['page'] ?? 1);
            $limit = (int)($_GET['limit'] ?? 20);
            
            $items = $db->getItems($category, $search, $page, $limit);
            $total = $db->getItemsCount($category, $search);
            
            sendResponse([
                'items' => $items,
                'pagination' => [
                    'page' => $page,
                    'limit' => $limit,
                    'total' => $total,
                    'pages' => ceil($total / $limit)
                ]
            ]);
            break;
            
        case 'POST':
            $data = json_decode(file_get_contents('php://input'), true);
            $itemId = $db->createItem($data);
            sendResponse(['id' => $itemId, 'message' => 'Item created successfully']);
            break;
            
        default:
            sendResponse(['error' => 'Method not allowed'], 405);
    }
}

// Обработка заказов
function handleOrders($method) {
    $db = new Database();
    
    switch ($method) {
        case 'GET':
            $steamId = $_GET['steam_id'] ?? '';
            $status = $_GET['status'] ?? '';
            $page = (int)($_GET['page'] ?? 1);
            $limit = (int)($_GET['limit'] ?? 20);
            
            $orders = $db->getOrders($steamId, $status, $page, $limit);
            $total = $db->getOrdersCount($steamId, $status);
            
            sendResponse([
                'orders' => $orders,
                'pagination' => [
                    'page' => $page,
                    'limit' => $limit,
                    'total' => $total,
                    'pages' => ceil($total / $limit)
                ]
            ]);
            break;
            
        case 'POST':
            $data = json_decode(file_get_contents('php://input'), true);
            $orderId = $db->createOrder($data);
            
            // Обработка платежа
            $payment = new Payment();
            $paymentResult = $payment->processPayment($data, $orderId);
            
            if ($paymentResult['success']) {
                sendResponse([
                    'order_id' => $orderId,
                    'payment_url' => $paymentResult['payment_url'],
                    'message' => 'Order created successfully'
                ]);
            } else {
                sendResponse(['error' => $paymentResult['error']], 400);
            }
            break;
            
        default:
            sendResponse(['error' => 'Method not allowed'], 405);
    }
}

// Обработка игроков
function handlePlayers($method) {
    $db = new Database();
    
    switch ($method) {
        case 'GET':
            $steamId = $_GET['steam_id'] ?? '';
            if (!$steamId) {
                sendResponse(['error' => 'Steam ID required'], 400);
            }
            
            $player = $db->getPlayer($steamId);
            if (!$player) {
                sendResponse(['error' => 'Player not found'], 404);
            }
            
            sendResponse(['player' => $player]);
            break;
            
        case 'POST':
            $data = json_decode(file_get_contents('php://input'), true);
            $playerId = $db->createPlayer($data);
            sendResponse(['id' => $playerId, 'message' => 'Player created successfully']);
            break;
            
        default:
            sendResponse(['error' => 'Method not allowed'], 405);
    }
}

// Обработка платежей
function handlePayments($method) {
    $payment = new Payment();
    
    switch ($method) {
        case 'POST':
            $data = json_decode(file_get_contents('php://input'), true);
            $result = $payment->processPayment($data);
            sendResponse($result);
            break;
            
        case 'GET':
            $paymentId = $_GET['payment_id'] ?? '';
            if (!$paymentId) {
                sendResponse(['error' => 'Payment ID required'], 400);
            }
            
            $status = $payment->getPaymentStatus($paymentId);
            sendResponse(['status' => $status]);
            break;
            
        default:
            sendResponse(['error' => 'Method not allowed'], 405);
    }
}

// Обработка VIP
function handleVip($method) {
    $db = new Database();
    
    switch ($method) {
        case 'GET':
            $steamId = $_GET['steam_id'] ?? '';
            if (!$steamId) {
                sendResponse(['error' => 'Steam ID required'], 400);
            }
            
            $vip = $db->getVipStatus($steamId);
            sendResponse(['vip' => $vip]);
            break;
            
        case 'POST':
            $data = json_decode(file_get_contents('php://input'), true);
            $db->setVipStatus($data);
            sendResponse(['message' => 'VIP status set successfully']);
            break;
            
        case 'DELETE':
            $data = json_decode(file_get_contents('php://input'), true);
            $db->removeVipStatus($data['steam_id']);
            sendResponse(['message' => 'VIP status removed successfully']);
            break;
            
        default:
            sendResponse(['error' => 'Method not allowed'], 405);
    }
}

// Обработка сервера
function handleServer($method) {
    if ($method !== 'GET') {
        sendResponse(['error' => 'Method not allowed'], 405);
    }
    
    $serverInfo = [
        'name' => RUST_SERVER_NAME,
        'ip' => RUST_SERVER_IP,
        'online' => 86, // В реальной реализации получать от Rust сервера
        'max_players' => 110,
        'map_size' => 3650,
        'mode' => 'PVP',
        'rates' => 'x2',
        'green_zone' => 32,
        'last_wipe' => '2024-09-18T17:00:00Z'
    ];
    
    sendResponse(['server' => $serverInfo]);
}

// Обработка webhook платежей
function handlePaymentWebhook($method) {
    if ($method !== 'POST') {
        sendResponse(['error' => 'Method not allowed'], 405);
    }
    
    $data = json_decode(file_get_contents('php://input'), true);
    $payment = new Payment();
    
    $result = $payment->handlePaymentCallback(
        $data['payment_id'],
        $data['status'],
        $data['external_id'] ?? null
    );
    
    sendResponse($result);
}
?>
