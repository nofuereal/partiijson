<?php
declare(strict_types=1);

const COMPETITIONS = [
    'PD'  => 'Movistar Plus+ / DAZN',
    'CL'  => 'Movistar Plus+ (Liga de Campeones)',
    'PL'  => 'DAZN',
    'SA'  => 'DAZN',
    'BL1' => 'DAZN',
    'FL1' => 'DAZN',
];
const DAYS_AHEAD = 2;    // hoy + 2 días
const COOLDOWN   = 600;  // segundos entre llamadas a la API

$isCli = PHP_SAPI === 'cli';
ini_set('display_errors', '0');
set_time_limit(25);

function finish(int $status, string $message, array $extra = []): never
{
    $body = json_encode(['status' => $status, 'message' => $message] + $extra, JSON_UNESCAPED_UNICODE) . "\n";
    if (PHP_SAPI === 'cli') {
        fwrite($status >= 400 ? STDERR : STDOUT, $body);
        exit($status >= 400 ? 1 : 0);
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo $body;
    exit;
}

function writeAtomic(string $path, string $data): void
{
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, $data) !== strlen($data) || !chmod($tmp, 0644) || !rename($tmp, $path)) {
        @unlink($tmp);
        finish(500, 'No se pudo escribir ' . basename($path));
    }
}

function loadConfig(): array
{
    foreach ([dirname(__DIR__) . '/private/config.php', __DIR__ . '/config.php'] as $file) {
        if (is_file($file)) {
            return require $file;
        }
    }
    return ['api_token' => getenv('FOOTBALL_DATA_TOKEN') ?: '', 'cron_token' => ''];
}

function team(array $t): array
{
    return [
        'id'    => $t['id'] ?? null,
        'name'  => $t['shortName'] ?? $t['name'] ?? 'Por determinar',
        'tla'   => $t['tla'] ?? null,
        'crest' => $t['crest'] ?? null,
    ];
}

function normalize(array $m): ?array
{
    $code = $m['competition']['code'] ?? '';
    if (!isset($m['id'], $m['utcDate'], COMPETITIONS[$code])) {
        return null;
    }
    $raw = $m['status'] ?? 'SCHEDULED';
    $status = match ($raw) {
        'IN_PLAY', 'PAUSED', 'EXTRA_TIME', 'PENALTY_SHOOTOUT' => 'LIVE',
        'SCHEDULED', 'TIMED' => 'SCHEDULED',
        'FINISHED', 'AWARDED' => 'FINISHED',
        default => $raw, // POSTPONED, SUSPENDED, CANCELLED
    };
    $home = $m['score']['fullTime']['home'] ?? null;
    $away = $m['score']['fullTime']['away'] ?? null;

    return [
        'id'          => $m['id'],
        'competition' => $code,
        'utcDate'     => $m['utcDate'],
        'status'      => $status,
        'home'        => team($m['homeTeam'] ?? []),
        'away'        => team($m['awayTeam'] ?? []),
        'score'       => ($home === null || $away === null) ? null : ['home' => $home, 'away' => $away],
        'channelHint' => COMPETITIONS[$code],
    ];
}

$config = loadConfig();

// 1. Autorización (solo por HTTP)
if (!$isCli) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        finish(405, 'Solo GET');
    }
    $given    = $_SERVER['HTTP_X_CRON_TOKEN'] ?? $_GET['token'] ?? '';
    $expected = (string) ($config['cron_token'] ?? '');
    if (strlen($expected) < 32 || str_starts_with($expected, 'CAMBIA') || !is_string($given) || !hash_equals($expected, $given)) {
        finish(403, 'Prohibido');
    }
}
if (empty($config['api_token'])) {
    finish(500, 'Falta api_token');
}
if (!function_exists('curl_init')) {
    finish(500, 'PHP sin extensión cURL');
}

$output   = $config['output'] ?? ($isCli ? __DIR__ . '/public/partidos.json' : __DIR__ . '/partidos.json');
$stateDir = $config['state_dir'] ?? (is_dir(dirname(__DIR__) . '/private') ? dirname(__DIR__) . '/private' : __DIR__);
foreach ([dirname($output), $stateDir] as $dir) {
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
        finish(500, 'No se pudo crear un directorio');
    }
}

// 2. Candado y cooldown
$lock = fopen($stateDir . '/sync.lock', 'c');
if (!$lock) {
    finish(500, 'No se pudo abrir el candado');
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    finish(200, 'Omitido: ya hay una sincronización en curso');
}
$stateFile = $stateDir . '/state.json';
$state = is_file($stateFile) ? (json_decode((string) file_get_contents($stateFile), true) ?: []) : [];
$wait = ($state['lastAttempt'] ?? 0) + COOLDOWN - time();
if ($wait > 0) {
    // Si el último intento falló, se sigue avisando en vez de dar un OK falso
    $last = $state['lastStatus'] ?? 500;
    finish($last, $last < 400 ? 'Omitido por cooldown' : 'El último intento falló', ['retryIn' => $wait]);
}
$state['lastAttempt'] = time();
$state['lastStatus']  = 500;
writeAtomic($stateFile, json_encode($state));

function done(int $status, string $message, array $extra = []): never
{
    global $state, $stateFile;
    $state['lastStatus'] = $status;
    writeAtomic($stateFile, json_encode($state));
    finish($status, $message, $extra);
}

// 3. Una única petición para las 6 ligas
$today = new DateTimeImmutable('today', new DateTimeZone('UTC'));
$url = ($config['api_url'] ?? 'https://api.football-data.org/v4/matches') . '?' . http_build_query([
    'competitions' => implode(',', array_keys(COMPETITIONS)),
    'dateFrom'     => $today->modify('-1 day')->format('Y-m-d'),
    'dateTo'       => $today->modify('+' . (DAYS_AHEAD + 1) . ' days')->format('Y-m-d'), // límite exclusivo
]);

$headers = ['X-Auth-Token: ' . $config['api_token']];
if (is_file($output) && ($state['url'] ?? '') === $url && !empty($state['etag'])) {
    $headers[] = 'If-None-Match: ' . $state['etag'];
}

$etag = null;
$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER     => $headers,
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_TIMEOUT        => 15,
    CURLOPT_ENCODING       => '', // acepta gzip
    CURLOPT_USERAGENT      => 'partidos-sync/1.0',
    CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$etag): int {
        if (stripos($line, 'etag:') === 0) {
            $etag = trim(substr($line, 5));
        }
        return strlen($line);
    },
]);
$response = curl_exec($ch);
$code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
$error = curl_error($ch);

// 4. Cualquier error deja intacto el JSON anterior
if ($response === false) {
    done(502, 'Error de red: ' . $error);
}
if ($code === 304) {
    done(200, 'Sin cambios en la API');
}
if ($code === 429) {
    done(429, 'Límite de la API superado');
}
if ($code !== 200) {
    done(502, 'La API respondió ' . $code);
}
$data = json_decode($response, true);
if (!is_array($data) || !is_array($data['matches'] ?? null)) {
    done(502, 'Respuesta de la API no válida');
}

$matches = array_values(array_filter(array_map('normalize', $data['matches'])));
if (count($data['matches']) > 0 && $matches === []) {
    done(502, 'El formato de la API ha cambiado');
}
usort($matches, fn(array $a, array $b): int => [$a['utcDate'], $a['id']] <=> [$b['utcDate'], $b['id']]);

// 5. Solo reescribe si cambian los partidos (así la app recibe 304)
$old = is_file($output) ? json_decode((string) file_get_contents($output), true) : null;
$changed = !is_array($old) || ($old['matches'] ?? null) !== $matches;
if ($changed) {
    writeAtomic($output, json_encode([
        'schema'    => 1,
        'updatedAt' => gmdate('Y-m-d\TH:i:s\Z'),
        'source'    => 'football-data.org',
        'matches'   => $matches,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}
$state['url'] = $url;
$state['etag'] = $etag;
done(200, $changed ? 'Guardado' : 'Sin cambios', ['matches' => count($matches)]);
