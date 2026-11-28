<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

const KOMERCE_API_KEY = 'sCUz3ULiXBnJ33qT9xnzw6xZCj6xp8db';
const ORIGIN_SUBDISTRICT_ID = '16561'; // KARAMATMULYA, KRAMAT MULYA, KUNINGAN, JAWA BARAT (45553)
const BASE_API_URL = 'https://rajaongkir.komerce.id/api/v1';

$cacheDir = __DIR__ . '/cache';

function respondJson(int $statusCode, array $payload): void {
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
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
        @file_put_contents($file, json_encode($data, JSON_UNESCAPED_UNICODE), LOCK_EX);
    }
}

function callKomerceApi(string $method, string $url, array $postParams = []): array {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $headers = ['key: ' . KOMERCE_API_KEY];
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 8);
        if ($method === 'POST') {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postParams));
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $body = curl_exec($ch);
        $err = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false) {
            return ['ok' => false, 'code' => 502, 'message' => 'Koneksi ke server ongkir gagal: ' . $err];
        }
        $decoded = json_decode($body, true);
        return ['ok' => ($httpCode >= 200 && $httpCode < 300), 'code' => $httpCode, 'body' => $decoded];
    }

    $headers = "key: " . KOMERCE_API_KEY . "\r\n";
    $opts = [
        'http' => [
            'method' => $method,
            'header' => $headers,
            'timeout' => 15,
            'ignore_errors' => true,
        ],
    ];
    if ($method === 'POST') {
        $opts['http']['header'] .= "Content-Type: application/x-www-form-urlencoded\r\n";
        $opts['http']['content'] = http_build_query($postParams);
    }
    $ctx = stream_context_create($opts);
    $body = @file_get_contents($url, false, $ctx);
    if ($body === false) {
        return ['ok' => false, 'code' => 502, 'message' => 'Gagal menghubungi API ongkir.'];
    }
    $decoded = json_decode($body, true);
    $code = (int) ($decoded['meta']['code'] ?? 200);
    return ['ok' => ($code >= 200 && $code < 300), 'code' => $code, 'body' => $decoded];
}

function fetchRegionList(string $cacheDir, string $cacheKey, string $endpoint, int $ttl = 86400 * 30): void {
    $cached = getCached($cacheDir, $cacheKey, $ttl);
    if ($cached !== null) {
        respondJson(200, ['ok' => true, 'cached' => true, 'data' => $cached]);
    }
    $res = callKomerceApi('GET', BASE_API_URL . $endpoint);
    if (!$res['ok']) {
        $apiMsg = $res['body']['meta']['message'] ?? ($res['message'] ?? 'Gagal memuat data wilayah.');
        respondJson(502, ['ok' => false, 'message' => $apiMsg]);
    }
    $items = $res['body']['data'] ?? [];
    usort($items, static fn(array $a, array $b): int => strcmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? '')));
    setCached($cacheDir, $cacheKey, $items);
    respondJson(200, ['ok' => true, 'cached' => false, 'data' => $items]);
}

$action = $_GET['action'] ?? '';

if ($action === 'provinces') {
    fetchRegionList($cacheDir, 'provinces_v1', '/destination/province');
}

if ($action === 'cities') {
    $provinceId = trim((string) ($_GET['province_id'] ?? ''));
    if (!preg_match('/^\d+$/', $provinceId)) {
        respondJson(400, ['ok' => false, 'message' => 'ID provinsi tidak valid.']);
    }
    fetchRegionList($cacheDir, 'cities_v1_' . $provinceId, '/destination/city/' . $provinceId);
}

if ($action === 'districts') {
    $cityId = trim((string) ($_GET['city_id'] ?? ''));
    if (!preg_match('/^\d+$/', $cityId)) {
        respondJson(400, ['ok' => false, 'message' => 'ID kota/kabupaten tidak valid.']);
    }
    fetchRegionList($cacheDir, 'districts_v1_' . $cityId, '/destination/district/' . $cityId);
}

if ($action === 'subdistricts') {
    $districtId = trim((string) ($_GET['district_id'] ?? ''));
    if (!preg_match('/^\d+$/', $districtId)) {
        respondJson(400, ['ok' => false, 'message' => 'ID kecamatan tidak valid.']);
    }
    fetchRegionList($cacheDir, 'subdistricts_v1_' . $districtId, '/destination/sub-district/' . $districtId);
}

if ($action === 'cost') {
    $destId = trim((string) ($_GET['destination'] ?? ''));
    $weight = (int) ($_GET['weight'] ?? 500);
    if (!preg_match('/^\d+$/', $destId)) {
        respondJson(400, ['ok' => false, 'message' => 'Pilih desa/kelurahan tujuan terlebih dahulu.']);
    }
    if ($weight < 100) {
        $weight = 500;
    }
    if ($weight > 50000) {
        $weight = 50000;
    }

    $cacheKey = 'cost_v1_' . ORIGIN_SUBDISTRICT_ID . '_' . $destId . '_' . $weight;
    $cached = getCached($cacheDir, $cacheKey, 86400);
    if ($cached !== null) {
        respondJson(200, ['ok' => true, 'cached' => true, 'data' => $cached]);
    }

    $url = BASE_API_URL . '/calculate/domestic-cost';
    $res = callKomerceApi('POST', $url, [
        'origin' => ORIGIN_SUBDISTRICT_ID,
        'destination' => $destId,
        'weight' => $weight,
        'courier' => 'sicepat:jnt',
    ]);

    if (!$res['ok']) {
        $apiMsg = $res['body']['meta']['message'] ?? ($res['message'] ?? 'Gagal menghitung ongkir');
        respondJson(502, ['ok' => false, 'message' => $apiMsg]);
    }

    $items = $res['body']['data'] ?? [];
    $cleaned = [];
    foreach ($items as $item) {
        $cleaned[] = [
            'name' => (string) ($item['name'] ?? ''),
            'code' => (string) ($item['code'] ?? ''),
            'service' => (string) ($item['service'] ?? ''),
            'description' => (string) ($item['description'] ?? ''),
            'cost' => (int) ($item['cost'] ?? 0),
            'etd' => (string) ($item['etd'] ?? ''),
        ];
    }

    usort($cleaned, static fn(array $a, array $b): int => $a['cost'] <=> $b['cost']);

    setCached($cacheDir, $cacheKey, $cleaned);
    respondJson(200, ['ok' => true, 'cached' => false, 'data' => $cleaned]);
}

respondJson(400, ['ok' => false, 'message' => 'Parameter action tidak valid.']);
