<?php
/**
 * Panel privado de estadísticas de visitas — Solo para Matías Dangelo.
 * URL: https://matiasdangelo.com.ar/md-visitas/
 * Sin base de datos (lee md-visitas/visits.json), no indexable por buscadores.
 */

declare(strict_types=1);

if (!is_file(__DIR__ . '/config.php')) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Robots-Tag: noindex, nofollow');
    echo "Falta configurar md-visitas/config.php.\nCopiá md-visitas/config.example.php a md-visitas/config.php y pegá tu STATS_TOTP_SECRET.";
    exit;
}

if (function_exists('opcache_invalidate')) {
    @opcache_invalidate(__DIR__ . '/config.php', true);
}

require_once __DIR__ . '/config.php';

date_default_timezone_set(STATS_TIMEZONE);

header('X-Robots-Tag: noindex, nofollow');
header('X-LiteSpeed-Cache-Control: no-cache');
header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
    || (($_SERVER['SERVER_PORT'] ?? '') === '443');

const AUTH_COOKIE_NAME = 'md_visitas_auth';
const RATE_LIMIT_FILE = __DIR__ . '/rate-limit.json';
const RATE_LIMIT_MAX_ATTEMPTS = 5;
const RATE_LIMIT_WINDOW_SEC = 900; // 15 minutos

function getClientKey(): string
{
    $ip = (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? 'unknown');
    return substr(hash('sha256', 'rl|' . $ip . '|' . STATS_SALT), 0, 20);
}

function checkRateLimit(): int
{
    if (!is_file(RATE_LIMIT_FILE)) {
        return 0;
    }
    $raw = @file_get_contents(RATE_LIMIT_FILE);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($data)) {
        return 0;
    }
    $key = getClientKey();
    $entry = $data[$key] ?? null;
    if (!is_array($entry)) {
        return 0;
    }
    $now = time();
    $attempts = array_values(array_filter((array)($entry['ts'] ?? []), static fn($t) => is_int($t) && ($now - $t) < RATE_LIMIT_WINDOW_SEC));
    if (count($attempts) >= RATE_LIMIT_MAX_ATTEMPTS) {
        $oldest = min($attempts);
        return max(1, RATE_LIMIT_WINDOW_SEC - ($now - $oldest));
    }
    return 0;
}

function recordFailedLogin(): void
{
    $fp = @fopen(RATE_LIMIT_FILE, 'c+');
    if (!$fp) {
        return;
    }
    if (flock($fp, LOCK_EX)) {
        $raw = stream_get_contents($fp);
        $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($data)) {
            $data = [];
        }
        $now = time();
        $key = getClientKey();
        $prev = array_values(array_filter((array)($data[$key]['ts'] ?? []), static fn($t) => is_int($t) && ($now - $t) < RATE_LIMIT_WINDOW_SEC));
        $prev[] = $now;
        $data[$key] = ['ts' => array_slice($prev, -RATE_LIMIT_MAX_ATTEMPTS)];
        if (count($data) > 500) {
            $data = array_slice($data, -300, null, true);
        }
        rewind($fp);
        ftruncate($fp, 0);
        fwrite($fp, json_encode($data));
        fflush($fp);
        flock($fp, LOCK_UN);
        @chmod(RATE_LIMIT_FILE, 0600);
    }
    fclose($fp);
}

function clearFailedLogins(): void
{
    if (!is_file(RATE_LIMIT_FILE)) {
        return;
    }
    $fp = @fopen(RATE_LIMIT_FILE, 'c+');
    if (!$fp) {
        return;
    }
    if (flock($fp, LOCK_EX)) {
        $raw = stream_get_contents($fp);
        $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        if (is_array($data)) {
            unset($data[getClientKey()]);
            rewind($fp);
            ftruncate($fp, 0);
            fwrite($fp, json_encode($data));
            fflush($fp);
        }
        flock($fp, LOCK_UN);
    }
    fclose($fp);
}

function csvSafe(string $val): string
{
    $clean = str_replace(["\r", "\n"], ' ', $val);
    if ($clean !== '' && in_array($clean[0], ['=', '+', '-', '@', "\t"], true)) {
        return "'" . $clean;
    }
    return $clean;
}

function authSigningKey(): string
{
    $secret = defined('STATS_TOTP_SECRET') ? strtoupper(preg_replace('/\s+/', '', (string)STATS_TOTP_SECRET)) : '';
    return hash('sha256', 'md-panel-totp-key|' . STATS_SALT . '|' . $secret);
}

/**
 * Decodificador Base32 RFC 4648 (sin dependencias externas).
 */
function base32Decode(string $input): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $clean = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $input) ?? '');
    if ($clean === '') {
        return '';
    }
    $bits = '';
    $len = strlen($clean);
    for ($i = 0; $i < $len; $i++) {
        $pos = strpos($alphabet, $clean[$i]);
        if ($pos === false) {
            return '';
        }
        $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    $bitLen = strlen($bits);
    for ($i = 0; $i + 8 <= $bitLen; $i += 8) {
        $out .= chr((int)bindec(substr($bits, $i, 8)));
    }
    return $out;
}

/**
 * Genera el código TOTP de 6 dígitos (RFC 6238, SHA-1, período 30 s) compatible con Google Authenticator.
 */
function generateTotpCode(string $base32Secret, int $timeSlice): string
{
    $key = base32Decode($base32Secret);
    if ($key === '') {
        return '';
    }
    $high = intdiv($timeSlice, 4294967296);
    $low  = $timeSlice & 0xFFFFFFFF;
    $binaryTime = pack('NN', $high, $low);
    $hmac = hash_hmac('sha1', $binaryTime, $key, true);
    $offset = ord($hmac[19]) & 0x0F;
    $codeInt = (
        ((ord($hmac[$offset]) & 0x7F) << 24) |
        ((ord($hmac[$offset + 1]) & 0xFF) << 16) |
        ((ord($hmac[$offset + 2]) & 0xFF) << 8) |
        (ord($hmac[$offset + 3]) & 0xFF)
    ) % 1000000;
    return str_pad((string)$codeInt, 6, '0', STR_PAD_LEFT);
}

/**
 * Verifica el token de 6 dígitos con tolerancia de ±30 s y protección anti-reutilización (replay).
 */
function verifyTotpToken(string $input): bool
{
    if (!defined('STATS_TOTP_SECRET')) {
        return false;
    }
    $secret = strtoupper(preg_replace('/\s+/', '', (string)STATS_TOTP_SECRET) ?? '');
    if (strlen($secret) < 16 || $secret === 'CAMBIAR_POR_TU_SECRETO_BASE32') {
        return false;
    }

    $code = preg_replace('/\D+/', '', $input) ?? '';
    if (strlen($code) !== 6) {
        return false;
    }

    $currentSlice = (int)floor(time() / 30);
    $matchedSlice = null;

    foreach ([$currentSlice - 1, $currentSlice, $currentSlice + 1] as $slice) {
        $expected = generateTotpCode($secret, $slice);
        if ($expected !== '' && hash_equals($expected, $code)) {
            $matchedSlice = $slice;
            break;
        }
    }

    if ($matchedSlice === null) {
        return false;
    }

    // Protección anti-replay: rechazar si ese mismo período de 30 s ya fue usado
    $fp = @fopen(RATE_LIMIT_FILE, 'c+');
    if ($fp && flock($fp, LOCK_EX)) {
        $raw = stream_get_contents($fp);
        $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($data)) {
            $data = [];
        }
        $lastSlice = (int)($data['_lastTotpSlice'] ?? 0);
        if ($matchedSlice <= $lastSlice) {
            flock($fp, LOCK_UN);
            fclose($fp);
            return false;
        }
        $data['_lastTotpSlice'] = $matchedSlice;
        unset($data[getClientKey()]);
        rewind($fp);
        ftruncate($fp, 0);
        fwrite($fp, json_encode($data));
        fflush($fp);
        flock($fp, LOCK_UN);
        @chmod(RATE_LIMIT_FILE, 0600);
        fclose($fp);
    } elseif ($fp) {
        fclose($fp);
    }

    return true;
}

function makeAuthToken(int $ttlSeconds = 604800): string
{
    $exp = time() + $ttlSeconds;
    $sig = hash_hmac('sha256', (string)$exp, authSigningKey());
    return $exp . '.' . $sig;
}

function isValidAuthToken(string $token): bool
{
    $parts = explode('.', $token, 2);
    if (count($parts) !== 2 || !ctype_digit($parts[0])) {
        return false;
    }
    $exp = (int)$parts[0];
    if ($exp < time()) {
        return false;
    }
    $expected = hash_hmac('sha256', (string)$exp, authSigningKey());
    return hash_equals($expected, $parts[1]);
}

function makeActionToken(): string
{
    $bucket = (string)floor(time() / 3600);
    return hash_hmac('sha256', 'csrf|' . $bucket, authSigningKey());
}

function isValidActionToken(string $token): bool
{
    $now = (int)floor(time() / 3600);
    foreach ([$now, $now - 1] as $bucket) {
        $expected = hash_hmac('sha256', 'csrf|' . $bucket, authSigningKey());
        if (hash_equals($expected, $token)) {
            return true;
        }
    }
    return false;
}

function setAuthCookie(string $value, int $expires, bool $isHttps): void
{
    setcookie(AUTH_COOKIE_NAME, $value, [
        'expires'  => $expires,
        'path'     => '/md-visitas',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function h(string $str): string
{
    return htmlspecialchars($str, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function loadStats(): array
{
    $empty = [
        'totalHits'   => 0,
        'totalUnique' => 0,
        'devices'     => ['desktop' => 0, 'mobile' => 0, 'tablet' => 0],
        'countries'   => [],
        'regions'     => [],
        'cities'      => [],
        'daily'       => [],
        'recent'      => [],
        'updatedAt'   => '',
    ];
    if (!is_file(STATS_VISITS_FILE)) {
        return $empty;
    }
    $raw = @file_get_contents(STATS_VISITS_FILE);
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($decoded) ? array_merge($empty, $decoded) : $empty;
}

$error = '';
$notice = '';
$authed = isValidAuthToken((string)($_COOKIE[AUTH_COOKIE_NAME] ?? ''));
$actionToken = makeActionToken();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'login') {
        $waitSec = checkRateLimit();
        if ($waitSec > 0) {
            http_response_code(429);
            $mins = (int)ceil($waitSec / 60);
            $error = "Demasiados intentos fallidos. Probá nuevamente en {$mins} min.";
        } else {
            $code = (string)($_POST['totp'] ?? '');
            if (verifyTotpToken($code)) {
                $token = makeAuthToken();
                setAuthCookie($token, time() + 604800, $isHttps);
                $_COOKIE[AUTH_COOKIE_NAME] = $token;
                $authed = true;
                header('Location: ./?t=' . time());
                exit;
            }
            recordFailedLogin();
            usleep(450000);
            $error = 'Código inválido o vencido.';
        }
    } elseif ($authed) {
        $csrf = (string)($_POST['csrf'] ?? '');
        if (!isValidActionToken($csrf)) {
            $error = 'Sesión vencida. Recargá la página e intentá nuevamente.';
        } elseif ($action === 'logout') {
            setAuthCookie('', time() - 3600, $isHttps);
            unset($_COOKIE[AUTH_COOKIE_NAME]);
            header('Location: ./');
            exit;
        } elseif ($action === 'reset') {
            @unlink(STATS_VISITS_FILE);
            $notice = 'Contador reiniciado a cero.';
        } elseif ($action === 'export_csv') {
            $stats = loadStats();
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="visitas-matiasdangelo-' . date('Y-m-d') . '.csv"');
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Localidad', 'Provincia', 'Pais', 'Visitas Unicas', 'Vistas Totales']);
            $cities = $stats['cities'];
            uasort($cities, static fn($a, $b) => ($b['unique'] ?? 0) <=> ($a['unique'] ?? 0));
            foreach ($cities as $c) {
                fputcsv($out, [
                    csvSafe((string)($c['city'] ?? '')),
                    csvSafe((string)($c['region'] ?? '')),
                    csvSafe((string)($c['country'] ?? '')),
                    (int)($c['unique'] ?? 0),
                    (int)($c['hits'] ?? 0),
                ]);
            }
            fclose($out);
            exit;
        }
    }
}

$stats = $authed ? loadStats() : [];
?>
<!DOCTYPE html>
<html lang="es-AR">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <meta name="robots" content="noindex, nofollow" />
  <title>Estadísticas — Matias Dangelo</title>
  <link rel="icon" type="image/svg+xml" href="../assets/img/favicon.svg?v=2" />
  <link rel="shortcut icon" href="../favicon.ico?v=2" />
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=Raleway:wght@300;400;500;600;700&display=swap" rel="stylesheet" />
  <style>
    @font-face {
      font-family: 'Pointless';
      src: url('../assets/fonts/Pointless.ttf') format('truetype');
      font-weight: 400;
      font-style: normal;
      font-display: swap;
    }
    :root {
      --bg: #05080b;
      --surface: #0d161f;
      --surface-2: #121f2b;
      --border: rgba(148, 163, 184, 0.14);
      --green: #10b981;
      --teal: #14b8a6;
      --blue: #0ea5e9;
      --grad: linear-gradient(135deg, #10b981, #0ea5e9);
      --text: #f1f5f9;
      --muted: #94a3b8;
    }
    * { box-sizing: border-box; margin: 0; padding: 0; }
    body {
      font-family: 'Raleway', system-ui, sans-serif;
      background: var(--bg);
      background-image:
        radial-gradient(ellipse 70% 45% at 15% 10%, rgba(16,185,129,0.09), transparent 65%),
        radial-gradient(ellipse 70% 45% at 85% 25%, rgba(14,165,233,0.09), transparent 65%);
      color: var(--text);
      min-height: 100svh;
      line-height: 1.5;
    }
    .wrap { max-width: 1120px; margin: 0 auto; padding: 28px 20px 64px; }
    .topbar {
      display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between;
      gap: 16px; padding-bottom: 22px; margin-bottom: 28px;
      border-bottom: 1px solid var(--border);
    }
    .brand { display: inline-flex; align-items: center; gap: 12px; text-decoration: none; color: var(--text); }
    .brand img { height: 28px; width: auto; }
    .brand span { font-family: 'Pointless', sans-serif; font-size: 0.86rem; letter-spacing: 0.04em; }
    .actions { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }
    .btn {
      display: inline-flex; align-items: center; gap: 8px; padding: 9px 16px;
      border-radius: 999px; font-family: inherit; font-weight: 600; font-size: 0.85rem;
      border: 1px solid var(--border); background: var(--surface); color: var(--text);
      text-decoration: none; cursor: pointer; transition: 0.2s ease;
    }
    .btn:hover { border-color: var(--teal); background: rgba(20,184,166,0.12); }
    .btn--primary { background: var(--grad); color: #04130f; border: none; }
    .btn--danger:hover { border-color: #f43f5e; background: rgba(244,63,94,0.12); color: #fda4af; }

    /* Login */
    .login-box {
      max-width: 400px; margin: 12vh auto 0; padding: 32px;
      border-radius: 18px; background: var(--surface); border: 1px solid var(--border);
      box-shadow: 0 24px 60px rgba(0,0,0,0.6);
    }
    .login-box h1 { font-size: 1.35rem; font-weight: 600; margin: 14px 0 20px; }
    .input {
      width: 100%; padding: 14px 16px; border-radius: 10px;
      background: #060b10; border: 1px solid var(--border); color: var(--text);
      font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
      font-size: 1.55rem; font-weight: 600; letter-spacing: 0.38em;
      text-align: center; margin-bottom: 16px;
    }
    .input:focus { outline: none; border-color: var(--teal); }
    .alert {
      padding: 10px 14px; border-radius: 10px; font-size: 0.88rem; margin-bottom: 16px;
      background: rgba(244,63,94,0.12); border: 1px solid rgba(244,63,94,0.35); color: #fda4af;
    }
    .alert--ok {
      background: rgba(16,185,129,0.12); border-color: rgba(16,185,129,0.35); color: #6ee7b7;
    }

    /* Dashboard */
    .kpis { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; margin-bottom: 24px; }
    .card {
      background: var(--surface); border: 1px solid var(--border); border-radius: 16px; padding: 20px;
    }
    .kpi-label { font-size: 0.78rem; text-transform: uppercase; letter-spacing: 0.1em; color: var(--teal); font-weight: 600; }
    .kpi-val { font-size: 2rem; font-weight: 700; margin-top: 6px; }
    .kpi-sub { font-size: 0.82rem; color: var(--muted); margin-top: 2px; }

    .grid-2 { display: grid; grid-template-columns: 1.35fr 0.65fr; gap: 16px; margin-bottom: 24px; }
    .grid-3 { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 16px; margin-bottom: 24px; }
    .card h2 { font-size: 1.06rem; font-weight: 600; margin-bottom: 16px; display: flex; justify-content: space-between; align-items: center; }
    .card h2 span { font-size: 0.8rem; color: var(--muted); font-weight: 400; }

    /* Bar chart */
    .chart { display: grid; grid-template-columns: repeat(14, 1fr); gap: 6px; align-items: end; height: 150px; padding-top: 12px; }
    .bar-col { display: flex; flex-direction: column; align-items: center; gap: 6px; height: 100%; justify-content: flex-end; }
    .bar {
      width: 100%; max-width: 28px; min-height: 4px; border-radius: 6px 6px 2px 2px;
      background: var(--grad); transition: opacity 0.2s;
    }
    .bar-val { font-size: 0.7rem; color: var(--muted); }
    .bar-day { font-size: 0.68rem; color: var(--muted); }

    /* Ranked list */
    .rank-list { display: flex; flex-direction: column; gap: 12px; }
    .rank-row { display: flex; flex-direction: column; gap: 5px; }
    .rank-top { display: flex; justify-content: space-between; gap: 10px; font-size: 0.9rem; }
    .rank-name { font-weight: 500; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .rank-sub { font-size: 0.78rem; color: var(--muted); font-weight: 400; }
    .rank-num { font-weight: 600; color: var(--teal); white-space: nowrap; }
    .progress { height: 5px; border-radius: 99px; background: rgba(148,163,184,0.12); overflow: hidden; }
    .progress > span { display: block; height: 100%; background: var(--grad); border-radius: 99px; }

    /* Table */
    .table-wrap { overflow-x: auto; }
    table { width: 100%; border-collapse: collapse; font-size: 0.88rem; }
    th, td { text-align: left; padding: 10px 12px; border-bottom: 1px solid var(--border); }
    th { color: var(--muted); font-weight: 600; font-size: 0.78rem; text-transform: uppercase; letter-spacing: 0.08em; }
    .empty { color: var(--muted); font-size: 0.9rem; padding: 12px 0; }
    .note { color: var(--muted); font-size: 0.82rem; margin-top: 18px; }

    @media (max-width: 960px) {
      .kpis { grid-template-columns: repeat(2, 1fr); }
      .grid-2, .grid-3 { grid-template-columns: 1fr; }
    }
    @media (max-width: 520px) {
      .kpis { grid-template-columns: 1fr; }
    }
  </style>
</head>
<body>
  <div class="wrap">
    <?php if (!$authed): ?>
      <div class="login-box">
        <a class="brand" href="../">
          <span>Matias Dangelo</span>
        </a>
        <h1>Panel de visitas</h1>
        <?php if ($error !== ''): ?>
          <div class="alert"><?= h($error) ?></div>
        <?php endif; ?>
        <form method="post" autocomplete="off">
          <input type="hidden" name="action" value="login" />
          <input
            class="input"
            type="text"
            name="totp"
            inputmode="numeric"
            pattern="[0-9]{6}"
            maxlength="6"
            autocomplete="one-time-code"
            placeholder="000000"
            aria-label="Código de 6 dígitos de Google Authenticator"
            required
            autofocus
          />
          <button class="btn btn--primary" type="submit" style="width:100%; justify-content:center;">Ingresar</button>
        </form>
      </div>
    <?php else: ?>
      <?php
        $todayKey = date('Y-m-d');
        $todayUnique = (int)($stats['daily'][$todayKey]['unique'] ?? 0);
        $todayHits = (int)($stats['daily'][$todayKey]['hits'] ?? 0);

        $countries = $stats['countries'];
        uasort($countries, static fn($a, $b) => ($b['unique'] ?? 0) <=> ($a['unique'] ?? 0));

        $regions = $stats['regions'];
        uasort($regions, static fn($a, $b) => ($b['unique'] ?? 0) <=> ($a['unique'] ?? 0));

        $cities = $stats['cities'];
        uasort($cities, static fn($a, $b) => ($b['unique'] ?? 0) <=> ($a['unique'] ?? 0));

        // Últimos 14 días
        $days14 = [];
        $maxDay = 1;
        for ($i = 13; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime("-{$i} days"));
            $u = (int)($stats['daily'][$d]['unique'] ?? 0);
            $days14[] = ['date' => $d, 'label' => date('d/m', strtotime($d)), 'unique' => $u];
            if ($u > $maxDay) $maxDay = $u;
        }

        $devDesktop = (int)($stats['devices']['desktop'] ?? 0);
        $devMobile = (int)($stats['devices']['mobile'] ?? 0);
        $devTablet = (int)($stats['devices']['tablet'] ?? 0);
        $devTotal = max(1, $devDesktop + $devMobile + $devTablet);
      ?>
      <header class="topbar">
        <a class="brand" href="../">
          <span>Matias Dangelo · Estadísticas</span>
        </a>
        <div class="actions">
          <a class="btn" href="../">Ver sitio</a>
          <form method="post">
            <input type="hidden" name="csrf" value="<?= h($actionToken) ?>" />
            <input type="hidden" name="action" value="export_csv" />
            <button class="btn" type="submit">Exportar CSV</button>
          </form>
          <form method="post" id="resetStatsForm">
            <input type="hidden" name="csrf" value="<?= h($actionToken) ?>" />
            <input type="hidden" name="action" value="reset" />
            <button class="btn btn--danger" type="submit">Reiniciar</button>
          </form>
          <form method="post">
            <input type="hidden" name="csrf" value="<?= h($actionToken) ?>" />
            <input type="hidden" name="action" value="logout" />
            <button class="btn btn--primary" type="submit">Salir</button>
          </form>
        </div>
      </header>

      <?php if ($notice !== ''): ?>
        <div class="alert alert--ok"><?= h($notice) ?></div>
      <?php endif; ?>

      <?php if (defined('STATS_TOTP_SECRET') && STATS_TOTP_SECRET === 'CAMBIAR_POR_TU_SECRETO_BASE32'): ?>
        <div class="alert">Configurá tu <code>STATS_TOTP_SECRET</code> en <code>md-visitas/config.php</code>.</div>
      <?php endif; ?>

      <section class="kpis">
        <div class="card">
          <div class="kpi-label">Visitas únicas</div>
          <div class="kpi-val"><?= number_format((int)$stats['totalUnique'], 0, ',', '.') ?></div>
          <div class="kpi-sub">Deduplicadas por día</div>
        </div>
        <div class="card">
          <div class="kpi-label">Vistas totales</div>
          <div class="kpi-val"><?= number_format((int)$stats['totalHits'], 0, ',', '.') ?></div>
          <div class="kpi-sub">Cargas acumuladas</div>
        </div>
        <div class="card">
          <div class="kpi-label">Hoy (<?= date('d/m') ?>)</div>
          <div class="kpi-val"><?= number_format($todayUnique, 0, ',', '.') ?></div>
          <div class="kpi-sub"><?= number_format($todayHits, 0, ',', '.') ?> vistas hoy</div>
        </div>
        <div class="card">
          <div class="kpi-label">Países</div>
          <div class="kpi-val"><?= count($countries) ?></div>
          <div class="kpi-sub"><?= count($cities) ?> localidades registradas</div>
        </div>
      </section>

      <section class="grid-2">
        <div class="card">
          <h2>Últimos 14 días <span>visitas únicas</span></h2>
          <div class="chart">
            <?php foreach ($days14 as $day): ?>
              <?php $pct = max(4, (int)round(($day['unique'] / $maxDay) * 100)); ?>
              <div class="bar-col" title="<?= h($day['date']) ?>: <?= $day['unique'] ?> visitas">
                <span class="bar-val"><?= $day['unique'] > 0 ? $day['unique'] : '' ?></span>
                <div class="bar" style="height: <?= $pct ?>%; opacity: <?= $day['unique'] > 0 ? '1' : '0.2' ?>;"></div>
                <span class="bar-day"><?= h($day['label']) ?></span>
              </div>
            <?php endforeach; ?>
          </div>
        </div>

        <div class="card">
          <h2>Dispositivos</h2>
          <div class="rank-list">
            <?php
              $devItems = [
                'Celular'    => $devMobile,
                'Escritorio' => $devDesktop,
                'Tablet'     => $devTablet,
              ];
              foreach ($devItems as $label => $cnt):
                $pct = (int)round(($cnt / $devTotal) * 100);
            ?>
              <div class="rank-row">
                <div class="rank-top">
                  <span class="rank-name"><?= h($label) ?></span>
                  <span class="rank-num"><?= $cnt ?> (<?= $pct ?>%)</span>
                </div>
                <div class="progress"><span style="width: <?= $pct ?>%;"></span></div>
              </div>
            <?php endforeach; ?>
          </div>
          <?php if (!empty($stats['updatedAt'])): ?>
            <p class="note">Última actualización: <?= h((string)$stats['updatedAt']) ?> (hora Argentina)</p>
          <?php endif; ?>
        </div>
      </section>

      <section class="grid-3">
        <div class="card">
          <h2>Por Localidad <span>top 15</span></h2>
          <?php if (empty($cities)): ?>
            <p class="empty">Todavía no hay visitas registradas.</p>
          <?php else: ?>
            <?php $topCity = max(1, (int)(reset($cities)['unique'] ?? 1)); ?>
            <div class="rank-list">
              <?php foreach (array_slice($cities, 0, 15, true) as $c): ?>
                <?php $u = (int)($c['unique'] ?? 0); $w = max(5, (int)round(($u / $topCity) * 100)); ?>
                <div class="rank-row">
                  <div class="rank-top">
                    <span class="rank-name"><?= h((string)$c['city']) ?> <span class="rank-sub">· <?= h((string)$c['region']) ?></span></span>
                    <span class="rank-num"><?= $u ?></span>
                  </div>
                  <div class="progress"><span style="width: <?= $w ?>%;"></span></div>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </div>

        <div class="card">
          <h2>Por Provincia / Región <span>top 15</span></h2>
          <?php if (empty($regions)): ?>
            <p class="empty">Todavía no hay visitas registradas.</p>
          <?php else: ?>
            <?php $topReg = max(1, (int)(reset($regions)['unique'] ?? 1)); ?>
            <div class="rank-list">
              <?php foreach (array_slice($regions, 0, 15, true) as $r): ?>
                <?php $u = (int)($r['unique'] ?? 0); $w = max(5, (int)round(($u / $topReg) * 100)); ?>
                <div class="rank-row">
                  <div class="rank-top">
                    <span class="rank-name"><?= h((string)$r['region']) ?> <span class="rank-sub">· <?= h((string)$r['country']) ?></span></span>
                    <span class="rank-num"><?= $u ?></span>
                  </div>
                  <div class="progress"><span style="width: <?= $w ?>%;"></span></div>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </div>

        <div class="card">
          <h2>Por País <span>top 15</span></h2>
          <?php if (empty($countries)): ?>
            <p class="empty">Todavía no hay visitas registradas.</p>
          <?php else: ?>
            <?php $topCountry = max(1, (int)(reset($countries)['unique'] ?? 1)); ?>
            <div class="rank-list">
              <?php foreach (array_slice($countries, 0, 15, true) as $name => $c): ?>
                <?php $u = (int)($c['unique'] ?? 0); $w = max(5, (int)round(($u / $topCountry) * 100)); ?>
                <div class="rank-row">
                  <div class="rank-top">
                    <span class="rank-name"><?= h((string)$name) ?></span>
                    <span class="rank-num"><?= $u ?></span>
                  </div>
                  <div class="progress"><span style="width: <?= $w ?>%;"></span></div>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </div>
      </section>

      <section class="card">
        <h2>Últimas visitas <span>anónimas, sin IPs ni cookies</span></h2>
        <?php if (empty($stats['recent'])): ?>
          <p class="empty">Cuando recibas visitas en Hostinger aparecerán acá en tiempo real.</p>
        <?php else: ?>
          <div class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Fecha y hora</th>
                  <th>Localidad</th>
                  <th>Provincia</th>
                  <th>País</th>
                  <th>Dispositivo</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($stats['recent'] as $row): ?>
                  <tr>
                    <td><?= h((string)($row['time'] ?? '')) ?></td>
                    <td><?= h((string)($row['city'] ?? '')) ?></td>
                    <td><?= h((string)($row['region'] ?? '')) ?></td>
                    <td><?= h((string)($row['country'] ?? '')) ?></td>
                    <td><?= h((string)($row['device'] ?? '')) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </section>
    <?php endif; ?>
  </div>
  <script src="panel.js" defer></script>
</body>
</html>
