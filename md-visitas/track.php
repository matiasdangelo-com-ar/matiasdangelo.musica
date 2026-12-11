<?php
/**
 * Registro silencioso y sin cookies de visitas por País / Provincia / Localidad.
 * - No usa base de datos (guarda agregados en stats/visits.json con bloqueo flock).
 * - No guarda IPs reales (solo un hash anónimo diario para contar visitas únicas).
 * - Filtra bots conocidos y responde 204 No Content.
 */

declare(strict_types=1);

if (!is_file(__DIR__ . '/config.php')) {
    http_response_code(204);
    exit;
}

if (function_exists('opcache_invalidate')) {
    @opcache_invalidate(__DIR__ . '/config.php', true);
}

require_once __DIR__ . '/config.php';

date_default_timezone_set(STATS_TIMEZONE);
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Robots-Tag: noindex, nofollow');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}

$ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
if ($ua === '' || preg_match('/bot|crawl|spider|slurp|bingpreview|lighthouse|pagespeed|curl|wget|python|headless|whatsapp|facebookexternalhit|telegrambot|discordbot|twitterbot|semrush|ahrefs|mj12bot|yandex/i', $ua)) {
    http_response_code(204);
    exit;
}

/**
 * Obtiene la IP del visitante (solo en memoria para geolocalización y hash anónimo).
 */
function getVisitorIp(): string
{
    $candidates = [
        $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '',
        $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '',
        $_SERVER['REMOTE_ADDR'] ?? '',
    ];

    foreach ($candidates as $raw) {
        if ($raw === '') {
            continue;
        }
        $parts = array_map('trim', explode(',', $raw));
        foreach ($parts as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return $ip;
            }
        }
    }

    return (string)($_SERVER['REMOTE_ADDR'] ?? '');
}

/**
 * Detecta dispositivo de forma simple (móvil / tablet / escritorio).
 */
function detectDevice(string $ua): string
{
    if (preg_match('/ipad|tablet|playbook|silk/i', $ua)) {
        return 'tablet';
    }
    if (preg_match('/mobile|iphone|ipod|android|blackberry|iemobile|opera mini/i', $ua)) {
        return 'mobile';
    }
    return 'desktop';
}

/**
 * Consulta ubicación aproximada (país, provincia, localidad) con caché local de 30 días.
 */
function resolveGeo(string $ip): array
{
    $fallback = [
        'country' => 'Desconocido',
        'region'  => 'Desconocida',
        'city'    => 'Desconocida',
    ];

    if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        return [
            'country' => 'Local',
            'region'  => 'Prueba local',
            'city'    => 'Localhost',
        ];
    }

    $ipKey = substr(hash('sha256', $ip . '|' . STATS_SALT), 0, 20);
    $now = time();
    $cache = [];

    if (is_file(STATS_GEO_CACHE_FILE)) {
        $rawCache = @file_get_contents(STATS_GEO_CACHE_FILE);
        $decoded = is_string($rawCache) ? json_decode($rawCache, true) : null;
        if (is_array($decoded)) {
            $cache = $decoded;
        }
    }

    if (isset($cache[$ipKey]) && is_array($cache[$ipKey]) && (($cache[$ipKey]['ts'] ?? 0) > $now - 2592000)) {
        return [
            'country' => (string)($cache[$ipKey]['country'] ?? 'Desconocido'),
            'region'  => (string)($cache[$ipKey]['region'] ?? 'Desconocida'),
            'city'    => (string)($cache[$ipKey]['city'] ?? 'Desconocida'),
        ];
    }

    $geo = $fallback;
    $ctx = stream_context_create([
        'http' => [
            'method'  => 'GET',
            'timeout' => 2.0,
            'header'  => "Accept: application/json\r\nUser-Agent: MatiasDangeloStats/1.0\r\n",
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ]);

    // 1) ipwho.is (HTTPS gratuito, en español, sin API key)
    $resp = @file_get_contents('https://ipwho.is/' . rawurlencode($ip) . '?lang=es', false, $ctx);
    if (is_string($resp)) {
        $data = json_decode($resp, true);
        if (is_array($data) && !empty($data['success'])) {
            $geo['country'] = trim((string)($data['country'] ?? '')) ?: 'Desconocido';
            $geo['region']  = trim((string)($data['region'] ?? '')) ?: 'Desconocida';
            $geo['city']    = trim((string)($data['city'] ?? '')) ?: 'Desconocida';
        }
    }

    // 2) Fallback: ip-api.com si ipwho.is no devolvió datos
    if ($geo['country'] === 'Desconocido') {
        $resp2 = @file_get_contents('http://ip-api.com/json/' . rawurlencode($ip) . '?fields=status,country,regionName,city&lang=es', false, $ctx);
        if (is_string($resp2)) {
            $data2 = json_decode($resp2, true);
            if (is_array($data2) && ($data2['status'] ?? '') === 'success') {
                $geo['country'] = trim((string)($data2['country'] ?? '')) ?: 'Desconocido';
                $geo['region']  = trim((string)($data2['regionName'] ?? '')) ?: 'Desconocida';
                $geo['city']    = trim((string)($data2['city'] ?? '')) ?: 'Desconocida';
            }
        }
    }

    // 3) Fallback Cloudflare country header si existe
    if ($geo['country'] === 'Desconocido' && !empty($_SERVER['HTTP_CF_IPCOUNTRY'])) {
        $geo['country'] = strtoupper(trim((string)$_SERVER['HTTP_CF_IPCOUNTRY']));
    }

    // Guardar en caché anónima (límite 2000 entradas para mantener el archivo liviano)
    if ($geo['country'] !== 'Desconocido') {
        $cache[$ipKey] = [
            'country' => $geo['country'],
            'region'  => $geo['region'],
            'city'    => $geo['city'],
            'ts'      => $now,
        ];
        if (count($cache) > 2000) {
            uasort($cache, static fn($a, $b) => ($b['ts'] ?? 0) <=> ($a['ts'] ?? 0));
            $cache = array_slice($cache, 0, 1500, true);
        }
        @file_put_contents(STATS_GEO_CACHE_FILE, json_encode($cache, JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    return $geo;
}

$ip = getVisitorIp();
$today = date('Y-m-d');
$visitorHash = substr(hash('sha256', $ip . '|' . $ua . '|' . $today . '|' . STATS_SALT), 0, 16);
$device = detectDevice($ua);
$geo = resolveGeo($ip);

$fp = @fopen(STATS_VISITS_FILE, 'c+');
if (!$fp) {
    http_response_code(204);
    exit;
}

if (flock($fp, LOCK_EX)) {
    $raw = stream_get_contents($fp);
    $stats = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
    if (!is_array($stats)) {
        $stats = [
            'totalHits'   => 0,
            'totalUnique' => 0,
            'devices'     => ['desktop' => 0, 'mobile' => 0, 'tablet' => 0],
            'countries'   => [],
            'regions'     => [],
            'cities'      => [],
            'daily'       => [],
            'seenToday'   => ['date' => $today, 'hashes' => []],
            'recent'      => [],
            'updatedAt'   => '',
        ];
    }

    // Reiniciar hashes diarios cuando cambia de fecha
    if (($stats['seenToday']['date'] ?? '') !== $today) {
        $stats['seenToday'] = ['date' => $today, 'hashes' => []];
    }

    $isUnique = !in_array($visitorHash, $stats['seenToday']['hashes'], true);
    if ($isUnique) {
        $stats['seenToday']['hashes'][] = $visitorHash;
        if (count($stats['seenToday']['hashes']) > 5000) {
            $stats['seenToday']['hashes'] = array_slice($stats['seenToday']['hashes'], -4000);
        }
    }

    $stats['totalHits'] = (int)($stats['totalHits'] ?? 0) + 1;
    if ($isUnique) {
        $stats['totalUnique'] = (int)($stats['totalUnique'] ?? 0) + 1;
    }

    // Dispositivo
    $stats['devices'][$device] = (int)($stats['devices'][$device] ?? 0) + 1;

    // País
    $country = $geo['country'];
    if (!isset($stats['countries'][$country])) {
        $stats['countries'][$country] = ['hits' => 0, 'unique' => 0];
    }
    $stats['countries'][$country]['hits']++;
    if ($isUnique) {
        $stats['countries'][$country]['unique']++;
    }

    // Provincia / Región
    $region = $geo['region'];
    $regionKey = $region . ' · ' . $country;
    if (!isset($stats['regions'][$regionKey])) {
        $stats['regions'][$regionKey] = [
            'region'  => $region,
            'country' => $country,
            'hits'    => 0,
            'unique'  => 0,
        ];
    }
    $stats['regions'][$regionKey]['hits']++;
    if ($isUnique) {
        $stats['regions'][$regionKey]['unique']++;
    }

    // Localidad / Ciudad
    $city = $geo['city'];
    $cityKey = $city . ' · ' . $region . ' · ' . $country;
    if (!isset($stats['cities'][$cityKey])) {
        $stats['cities'][$cityKey] = [
            'city'    => $city,
            'region'  => $region,
            'country' => $country,
            'hits'    => 0,
            'unique'  => 0,
        ];
    }
    $stats['cities'][$cityKey]['hits']++;
    if ($isUnique) {
        $stats['cities'][$cityKey]['unique']++;
    }

    // Histórico diario (conserva últimos 90 días)
    if (!isset($stats['daily'][$today])) {
        $stats['daily'][$today] = ['hits' => 0, 'unique' => 0];
    }
    $stats['daily'][$today]['hits']++;
    if ($isUnique) {
        $stats['daily'][$today]['unique']++;
    }
    if (count($stats['daily']) > 90) {
        ksort($stats['daily']);
        $stats['daily'] = array_slice($stats['daily'], -90, null, true);
    }

    // Últimas 30 visitas anónimas (sin IPs)
    array_unshift($stats['recent'], [
        'time'    => date('Y-m-d H:i'),
        'city'    => $city,
        'region'  => $region,
        'country' => $country,
        'device'  => $device,
    ]);
    $stats['recent'] = array_slice($stats['recent'], 0, 30);
    $stats['updatedAt'] = date('Y-m-d H:i:s');

    rewind($fp);
    ftruncate($fp, 0);
    fwrite($fp, json_encode($stats, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    fflush($fp);
    flock($fp, LOCK_UN);
}

fclose($fp);
http_response_code(204);
