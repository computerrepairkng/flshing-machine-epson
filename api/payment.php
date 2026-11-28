<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

const KOMERCE_PAYMENT_API_KEY = 'ysNOb6DMpQeh7NsCN2wfvKy8lTRPFroo';
const KOMERCE_PAYMENT_BASE_URL = 'https://api-sandbox.collaborator.komerce.id/user/api/v1';
const PAYMENT_SANDBOX_MODE = true;
const PAYMENT_GATEWAY_ENABLED = false;

if (!PAYMENT_GATEWAY_ENABLED) {
    http_response_code(503);
    echo json_encode([
        'ok' => false,
        'message' => 'Payment Gateway Sandbox sedang dinonaktifkan. Gunakan pembayaran transfer manual.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

const PRODUCT_CATALOG = [
    '4 Nozzle' => 365000,
    '6 Nozzle' => 475000,
];

$cacheDir = __DIR__ . '/cache';

function respondJson(int $statusCode, array $payload): void {
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function getCached(string $cacheDir, string $cacheKey, int $ttlSeconds): ?array {
    $file = $cacheDir . '/' . md5($cacheKey) . '.json';
    if (!is_file($file)) {
        return null;
    }
    if ((time() - filemtime($file)) > $ttlSeconds) {
        @unlink($file);
        return null;
    }
    $raw = @file_get_contents($file);
    if ($raw === false) {
        return null;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}

function setCached(string $cacheDir, string $cacheKey, array $data): void {
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0755, true);
    }
    if (is_dir($cacheDir) && is_writable($cacheDir)) {
        $file = $cacheDir . '/' . md5($cacheKey) . '.json';
        @file_put_contents($file, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }
}

function callPaymentApi(string $method, string $endpoint, ?array $jsonPayload = null): array {
    $url = KOMERCE_PAYMENT_BASE_URL . $endpoint;
    $jsonBody = $jsonPayload !== null ? json_encode($jsonPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $headers = [
            'x-api-key: ' . KOMERCE_PAYMENT_API_KEY,
            'Accept: application/json',
        ];
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        if ($method === 'POST') {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonBody ?? '{}');
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $body = curl_exec($ch);
        $err = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false) {
            return ['ok' => false, 'code' => 502, 'message' => 'Koneksi ke Payment API gagal: ' . $err];
        }
        $decoded = json_decode($body, true);
        return [
            'ok' => ($httpCode >= 200 && $httpCode < 300 && is_array($decoded)),
            'code' => $httpCode,
            'body' => is_array($decoded) ? $decoded : ['raw' => $body],
        ];
    }

    $headerStr = "x-api-key: " . KOMERCE_PAYMENT_API_KEY . "\r\nAccept: application/json\r\n";
    $opts = [
        'http' => [
            'method' => $method,
            'header' => $headerStr,
            'timeout' => 20,
            'ignore_errors' => true,
        ],
    ];
    if ($method === 'POST') {
        $opts['http']['header'] .= "Content-Type: application/json\r\n";
        $opts['http']['content'] = $jsonBody ?? '{}';
    }
    $ctx = stream_context_create($opts);
    $body = @file_get_contents($url, false, $ctx);
    if ($body === false) {
        return ['ok' => false, 'code' => 502, 'message' => 'Gagal menghubungi Payment API Komerce.'];
    }
    $decoded = json_decode($body, true);
    $code = (int) ($decoded['meta']['code'] ?? 200);
    return [
        'ok' => ($code >= 200 && $code < 300 && is_array($decoded)),
        'code' => $code,
        'body' => is_array($decoded) ? $decoded : ['raw' => $body],
    ];
}

$action = $_GET['action'] ?? '';

if ($action === 'methods') {
    $cacheKey = 'komerce_payment_methods_sandbox_v1';
    $cached = getCached($cacheDir, $cacheKey, 3600);
    if ($cached !== null) {
        respondJson(200, [
            'ok' => true,
            'sandbox' => PAYMENT_SANDBOX_MODE,
            'cached' => true,
            'data' => $cached,
        ]);
    }

    $res = callPaymentApi('GET', '/user/methods');
    if (!$res['ok']) {
        $msg = $res['body']['meta']['message'] ?? ($res['message'] ?? 'Gagal memuat metode pembayaran.');
        respondJson($res['code'] >= 400 ? $res['code'] : 502, ['ok' => false, 'message' => $msg]);
    }

    $methods = $res['body']['data'] ?? [];
    setCached($cacheDir, $cacheKey, $methods);
    respondJson(200, [
        'ok' => true,
        'sandbox' => PAYMENT_SANDBOX_MODE,
        'cached' => false,
        'data' => $methods,
    ]);
}

if ($action === 'create') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        respondJson(405, ['ok' => false, 'message' => 'Method harus POST.']);
    }

    $rawInput = file_get_contents('php://input');
    $input = json_decode($rawInput ?: '', true);
    if (!is_array($input)) {
        respondJson(400, ['ok' => false, 'message' => 'Payload JSON tidak valid.']);
    }

    $model = trim((string) ($input['model'] ?? '4 Nozzle'));
    if (!array_key_exists($model, PRODUCT_CATALOG)) {
        respondJson(400, ['ok' => false, 'message' => 'Varian produk tidak valid.']);
    }

    $qty = (int) ($input['qty'] ?? 1);
    if ($qty < 1 || $qty > 99) {
        respondJson(400, ['ok' => false, 'message' => 'Jumlah pesanan harus antara 1 dan 99.']);
    }

    $shippingCost = (int) ($input['shipping_cost'] ?? 0);
    if ($shippingCost < 0) {
        respondJson(400, ['ok' => false, 'message' => 'Ongkos kirim tidak valid.']);
    }

    $paymentType = strtolower(trim((string) ($input['payment_type'] ?? '')));
    $channelCode = strtoupper(trim((string) ($input['channel_code'] ?? '')));
    if (!in_array($paymentType, ['bank_transfer', 'qris'], true)) {
        respondJson(400, ['ok' => false, 'message' => 'Tipe pembayaran harus bank_transfer atau qris.']);
    }
    if ($paymentType === 'bank_transfer' && ($channelCode === '' || !preg_match('/^[A-Z0-9_]+$/', $channelCode))) {
        respondJson(400, ['ok' => false, 'message' => 'Kode bank Virtual Account harus dipilih.']);
    }

    $customerName = trim((string) ($input['customer_name'] ?? ''));
    $customerPhone = trim((string) ($input['customer_phone'] ?? ''));
    $customerEmail = trim((string) ($input['customer_email'] ?? ''));
    if ($customerName === '' || $customerPhone === '') {
        respondJson(400, ['ok' => false, 'message' => 'Nama dan nomor WhatsApp pembeli wajib diisi.']);
    }
    if ($customerEmail === '' || !filter_var($customerEmail, FILTER_VALIDATE_EMAIL)) {
        $digitsPhone = preg_replace('/\D+/', '', $customerPhone) ?: 'buyer';
        $customerEmail = $digitsPhone . '@customer.printercare.id';
    }

    $courierLabel = trim((string) ($input['courier_label'] ?? 'Kurir'));
    $orderId = trim((string) ($input['order_id'] ?? ''));
    if ($orderId === '' || !preg_match('/^[A-Za-z0-9_-]{4,64}$/', $orderId)) {
        $orderId = 'INV-' . date('Ymd-His') . '-' . random_int(100, 999);
    }

    $unitPrice = PRODUCT_CATALOG[$model];
    $itemSubtotal = $unitPrice * $qty;
    $totalAmount = $itemSubtotal + $shippingCost;

    $items = [
        [
            'name' => 'Flushing Machine Epson - Tipe ' . $model,
            'price' => $unitPrice,
            'quantity' => $qty,
        ],
    ];
    if ($shippingCost > 0) {
        $items[] = [
            'name' => 'Ongkos Kirim (' . $courierLabel . ')',
            'price' => $shippingCost,
            'quantity' => 1,
        ];
    }

    $payload = [
        'order_id' => $orderId,
        'payment_type' => $paymentType,
        'amount' => $totalAmount,
        'customer' => [
            'name' => $customerName,
            'email' => $customerEmail,
            'phone' => $customerPhone,
        ],
        'items' => $items,
    ];
    if ($paymentType === 'bank_transfer') {
        $payload['channel_code'] = $channelCode;
    }

    $res = callPaymentApi('POST', '/user/payment/create', $payload);
    if (!$res['ok']) {
        $msg = $res['body']['meta']['message'] ?? ($res['message'] ?? 'Gagal membuat transaksi pembayaran.');
        respondJson($res['code'] >= 400 ? $res['code'] : 502, [
            'ok' => false,
            'message' => $msg,
            'detail' => $res['body'] ?? null,
        ]);
    }

    $data = $res['body']['data'] ?? [];
    $data['order_id'] = $orderId;
    $data['payment_type'] = $paymentType;
    $data['item_subtotal'] = $itemSubtotal;
    $data['shipping_cost'] = $shippingCost;
    $data['sandbox'] = PAYMENT_SANDBOX_MODE;

    respondJson(200, [
        'ok' => true,
        'sandbox' => PAYMENT_SANDBOX_MODE,
        'data' => $data,
    ]);
}

if ($action === 'status') {
    $paymentId = trim((string) ($_GET['payment_id'] ?? ''));
    if ($paymentId === '' || strpos($paymentId, '..') !== false || !preg_match('/^[A-Za-z0-9\/_-]+$/', $paymentId)) {
        respondJson(400, ['ok' => false, 'message' => 'Parameter payment_id tidak valid.']);
    }

    $res = callPaymentApi('GET', '/user/payment/status/' . $paymentId);
    if (!$res['ok']) {
        $msg = $res['body']['meta']['message'] ?? ($res['message'] ?? 'Gagal mengecek status pembayaran.');
        respondJson($res['code'] >= 400 ? $res['code'] : 502, ['ok' => false, 'message' => $msg]);
    }

    respondJson(200, [
        'ok' => true,
        'sandbox' => PAYMENT_SANDBOX_MODE,
        'data' => $res['body']['data'] ?? [],
    ]);
}

respondJson(400, ['ok' => false, 'message' => 'Action tidak valid. Gunakan: methods, create, atau status.']);
