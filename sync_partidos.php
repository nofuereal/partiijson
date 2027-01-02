<?php
declare(strict_types=1);

/**
 * Sincronizador multi-deporte -> partidos.json (schema 2, sin marcadores).
 *
 * Fuentes gratuitas:
 *  - football-data.org (requiere FOOTBALL_DATA_TOKEN): PD, CL, PL, SA, BL1, FL1
 *  - ESPN pública (sin clave): Europa League, Conference, Libertadores, Sudamericana,
 *    Liga Argentina (solo Boca Juniors / River Plate), UFC, F1 (sesiones) y Tenis (ATP)
 *  - TheSportsDB pública (clave gratuita 123): Boxeo (próximas veladas)
 *  - MotoGP PulseLive pública (sin clave): calendario de GPs reales (sin tests)
 *
 * Cada fuente falla de forma aislada: si una cae, el resto se sigue publicando.
 */

const FD_COMPETITIONS = [
    'PD'  => 'Movistar Plus+ / DAZN',
    'CL'  => 'Movistar Plus+',
    'PL'  => 'DAZN',
    'SA'  => 'DAZN',
    'BL1' => 'DAZN',
    'FL1' => 'DAZN',
];

const ESPN_SOCCER_LEAGUES = [
    'uefa.europa'           => ['code' => 'EL',   'hint' => 'Movistar Plus+', 'filterTeams' => []],
    'uefa.europa.conf'      => ['code' => 'UECL', 'hint' => 'Movistar Plus+', 'filterTeams' => []],
    'conmebol.libertadores' => ['code' => 'LIB',  'hint' => 'LaLiga+ / ESPN', 'filterTeams' => []],
    'conmebol.sudamericana' => ['code' => 'SUD',  'hint' => 'LaLiga+ / ESPN', 'filterTeams' => []],
    'arg.1'                 => ['code' => 'ARG',  'hint' => 'Fanatiz / ESPN', 'filterTeams' => ['boca juniors', 'river plate']],
];

const TENNIS_PLAYERS = [
    'alcaraz',
    'djokovic',
    'sinner',
    'zverev',
    'medvedev'
];

const DAYS_AHEAD_FD       = 7;   // football-data.org solo permite máx. 10 días de rango (hoy + 8 exclusive = 8)
const DAYS_AHEAD_FOOTBALL = 14;  // hoy + 14 días para ESPN (Europa, Libertadores, Boca/River)
const DAYS_AHEAD_EVENTS   = 35;  // hoy + 35 días (UFC, Boxeo, F1, MotoGP)
const DAYS_AHEAD_BOXING   = 45;  // hoy + 45 días para grandes veladas de boxeo
const CLUBS_CACHE_TTL     = 604800; // 7 días de caché para el diccionario de escudos `clubs`
const COOLDOWN            = 600; // segundos entre ejecuciones HTTP

$isCli = PHP_SAPI === 'cli';
ini_set('display_errors', '0');
set_time_limit(55);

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
            $cfg = require $file;
            if (empty($cfg['api_token']) || str_starts_with((string) $cfg['api_token'], 'TU_TOKEN')) {
                $cfg['api_token'] = getenv('FOOTBALL_DATA_TOKEN') ?: '';
            }
            return $cfg;
        }
    }
    return ['api_token' => getenv('FOOTBALL_DATA_TOKEN') ?: '', 'cron_token' => ''];
}

function httpGetJson(string $url, array $headers = [], int $timeout = 12): array
{
    $ch = curl_init($url);
    $mergedHeaders = array_merge(['Accept: application/json'], $headers);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 3,
        CURLOPT_HTTPHEADER     => $mergedHeaders,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_ENCODING       => '',
        CURLOPT_USERAGENT      => 'partidos-sync/2.0',
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err  = curl_error($ch);
    if ($body === false || $code < 200 || $code >= 300) {
        return ['ok' => false, 'code' => $code, 'error' => $err ?: "HTTP $code", 'data' => null];
    }
    $decoded = json_decode($body, true);
    if (!is_array($decoded)) {
        return ['ok' => false, 'code' => $code, 'error' => 'JSON inválido', 'data' => null];
    }
    return ['ok' => true, 'code' => $code, 'error' => '', 'data' => $decoded];
}

function normalizeUtcIso(string $raw): string
{
    $ts = strtotime($raw);
    return $ts === false ? '' : gmdate('Y-m-d\TH:i:s\Z', $ts);
}

function mapFdStatus(string $raw): string
{
    return match ($raw) {
        'IN_PLAY', 'PAUSED', 'EXTRA_TIME', 'PENALTY_SHOOTOUT' => 'LIVE',
        'SCHEDULED', 'TIMED' => 'SCHEDULED',
        'FINISHED', 'AWARDED' => 'FINISHED',
        default => $raw,
    };
}

function mapEspnStatus(string $raw): string
{
    return match (strtoupper($raw)) {
        'STATUS_IN_PROGRESS', 'STATUS_HALFTIME', 'STATUS_END_PERIOD', 'STATUS_OVERTIME', 'STATUS_SHOOTOUT' => 'LIVE',
        'STATUS_FINAL', 'STATUS_FULL_TIME', 'STATUS_FINAL_AET', 'STATUS_FINAL_PEN', 'STATUS_FINAL_OT' => 'FINISHED',
        'STATUS_POSTPONED' => 'POSTPONED',
        'STATUS_SUSPENDED', 'STATUS_DELAYED', 'STATUS_RAIN_DELAY' => 'SUSPENDED',
        'STATUS_CANCELED', 'STATUS_CANCELLED', 'STATUS_ABANDONED' => 'CANCELLED',
        default => 'SCHEDULED',
    };
}

function isWithinWindow(string $iso, int $minTs, int $maxTs): bool
{
    $ts = strtotime($iso);
    return $ts !== false && $ts >= $minTs && $ts <= $maxTs;
}

function teamMatchesFilter(string $name, array $filters): bool
{
    if ($filters === []) return true;
    $lower = mb_strtolower($name, 'UTF-8');
    foreach ($filters as $needle) {
        if (str_contains($lower, $needle)) return true;
    }
    return false;
}

function fetchFootballData(string $token, string $apiUrl, int $nowTs, int $maxTs): array
{
    if ($token === '' || str_starts_with($token, 'TU_TOKEN')) {
        return ['ok' => false, 'reason' => 'missing_token', 'items' => []];
    }
    $today = new DateTimeImmutable('today', new DateTimeZone('UTC'));
    $url = $apiUrl . '?' . http_build_query([
        'competitions' => implode(',', array_keys(FD_COMPETITIONS)),
        'dateFrom'     => $today->format('Y-m-d'),
        'dateTo'       => $today->modify('+' . (DAYS_AHEAD_FD + 1) . ' days')->format('Y-m-d'),
    ]);
    $res = httpGetJson($url, ['X-Auth-Token: ' . $token], 15);
    if (!$res['ok'] || !is_array($res['data']['matches'] ?? null)) {
        return ['ok' => false, 'reason' => $res['error'], 'items' => []];
    }
    $items = [];
    foreach ($res['data']['matches'] as $m) {
        $code = (string) ($m['competition']['code'] ?? '');
        if (!isset($m['id'], $m['utcDate'], FD_COMPETITIONS[$code])) continue;
        $status = mapFdStatus((string) ($m['status'] ?? 'SCHEDULED'));
        if ($status === 'FINISHED') continue;
        $iso = normalizeUtcIso((string) $m['utcDate']);
        if ($iso === '' || !isWithinWindow($iso, $nowTs - 10800, $maxTs)) continue;
        $ht = $m['homeTeam'] ?? [];
        $at = $m['awayTeam'] ?? [];
        $items[] = [
            'id'          => 'fd_' . $m['id'],
            'kind'        => 'match',
            'sport'       => 'football',
            'competition' => $code,
            'utcDate'     => $iso,
            'status'      => $status,
            'home'        => [
                'id'       => $ht['id'] ?? null,
                'name'     => $ht['shortName'] ?? $ht['name'] ?? 'Por determinar',
                'fullName' => $ht['name'] ?? null,
                'tla'      => isset($ht['tla']) ? trim((string) $ht['tla']) : null,
                'crest'    => $ht['crest'] ?? null,
            ],
            'away'        => [
                'id'       => $at['id'] ?? null,
                'name'     => $at['shortName'] ?? $at['name'] ?? 'Por determinar',
                'fullName' => $at['name'] ?? null,
                'tla'      => isset($at['tla']) ? trim((string) $at['tla']) : null,
                'crest'    => $at['crest'] ?? null,
            ],
            'title'       => null,
            'subtitle'    => null,
            'channelHint' => FD_COMPETITIONS[$code],
        ];
    }
    return ['ok' => true, 'reason' => '', 'items' => $items];
}

function httpGetEspnScoreboard(string $baseUrl, int $nowTs, int $maxTs): array
{
    $from = gmdate('Ymd', $nowTs);
    $to   = gmdate('Ymd', $maxTs);
    $res  = httpGetJson($baseUrl . '?dates=' . $from . '-' . $to, [], 12);
    if ($res['ok']) return $res;
    // Respaldo automático si ESPN rechaza ?dates= con HTTP 400 en alguna liga
    return httpGetJson($baseUrl, [], 12);
}

function normClubKey(string $raw): string
{
    $s = mb_strtolower(trim($raw), 'UTF-8');
    $trans = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
    if (is_string($trans) && $trans !== '') $s = $trans;
    $s = (string) preg_replace('/[^a-z0-9\s]/', ' ', $s);
    return trim((string) preg_replace('/\s+/', ' ', $s));
}

function fetchEspnSoccer(string $slug, array $meta, int $nowTs, int $maxTs): array
{
    $url = "https://site.api.espn.com/apis/site/v2/sports/soccer/{$slug}/scoreboard";
    $res = httpGetEspnScoreboard($url, $nowTs, $maxTs);
    if (!$res['ok']) return ['ok' => false, 'reason' => $res['error'], 'items' => []];

    $items = [];
    foreach (($res['data']['events'] ?? []) as $ev) {
        $comp = $ev['competitions'][0] ?? null;
        if (!is_array($comp)) continue;
        $status = mapEspnStatus((string) ($ev['status']['type']['name'] ?? 'STATUS_SCHEDULED'));
        if ($status === 'FINISHED') continue;
        $iso = normalizeUtcIso((string) ($ev['date'] ?? ''));
        if ($iso === '' || !isWithinWindow($iso, $nowTs - 10800, $maxTs)) continue;

        $home = null;
        $away = null;
        foreach (($comp['competitors'] ?? []) as $c) {
            $t = $c['team'] ?? [];
            $entry = [
                'id'       => $t['id'] ?? null,
                'name'     => $t['shortDisplayName'] ?? $t['displayName'] ?? $t['name'] ?? 'Por determinar',
                'fullName' => $t['displayName'] ?? $t['name'] ?? null,
                'tla'      => $t['abbreviation'] ?? null,
                'crest'    => $t['logo'] ?? null,
            ];
            if (($c['homeAway'] ?? '') === 'home') $home = $entry;
            else $away = $entry;
        }
        if ($home === null || $away === null) continue;
        if ($meta['filterTeams'] !== [] &&
            !teamMatchesFilter($home['name'], $meta['filterTeams']) &&
            !teamMatchesFilter($away['name'], $meta['filterTeams'])) {
            continue;
        }
        $items[] = [
            'id'          => "espn_{$meta['code']}_" . ($ev['id'] ?? md5($iso . $home['name'])),
            'kind'        => 'match',
            'sport'       => 'football',
            'competition' => $meta['code'],
            'utcDate'     => $iso,
            'status'      => $status,
            'home'        => $home,
            'away'        => $away,
            'title'       => null,
            'subtitle'    => null,
            'channelHint' => $meta['hint'],
        ];
    }
    return ['ok' => true, 'reason' => '', 'items' => $items];
}

function fetchEspnUfc(int $nowTs, int $maxTs): array
{
    $url = "https://site.api.espn.com/apis/site/v2/sports/mma/ufc/scoreboard";
    $res = httpGetEspnScoreboard($url, $nowTs, $maxTs);
    if (!$res['ok']) return ['ok' => false, 'reason' => $res['error'], 'items' => []];

    $items = [];
    foreach (($res['data']['events'] ?? []) as $ev) {
        $status = mapEspnStatus((string) ($ev['status']['type']['name'] ?? 'STATUS_SCHEDULED'));
        if ($status === 'FINISHED') continue;
        $iso = normalizeUtcIso((string) ($ev['date'] ?? ''));
        if ($iso === '' || !isWithinWindow($iso, $nowTs - 18000, $maxTs)) continue;
        $name = trim((string) ($ev['name'] ?? 'Evento UFC'));
        $short = trim((string) ($ev['shortName'] ?? 'UFC'));
        $numFights = is_array($ev['competitions'] ?? null) ? count($ev['competitions']) : 0;
        $items[] = [
            'id'          => 'ufc_' . ($ev['id'] ?? md5($iso . $name)),
            'kind'        => 'event',
            'sport'       => 'ufc',
            'competition' => 'UFC',
            'utcDate'     => $iso,
            'status'      => $status,
            'home'        => null,
            'away'        => null,
            'title'       => $name,
            'subtitle'    => $numFights > 0 ? "$short · $numFights combates" : $short,
            'channelHint' => 'Eurosport / Max',
        ];
    }
    return ['ok' => true, 'reason' => '', 'items' => $items];
}

function fetchEspnF1(int $nowTs, int $maxTs): array
{
    $url = "https://site.api.espn.com/apis/site/v2/sports/racing/f1/scoreboard";
    $res = httpGetEspnScoreboard($url, $nowTs, $maxTs);
    if (!$res['ok']) return ['ok' => false, 'reason' => $res['error'], 'items' => []];

    $sessionLabels = [
        'FP1'    => 'Libres 1',
        'FP2'    => 'Libres 2',
        'FP3'    => 'Libres 3',
        'Qual'   => 'Clasificación',
        'SS'     => 'Sprint Shootout',
        'SR'     => 'Sprint',
        'Sprint' => 'Sprint',
        'Race'   => 'Carrera',
    ];
    $items = [];
    foreach (($res['data']['events'] ?? []) as $ev) {
        $gpName = trim((string) ($ev['shortName'] ?? $ev['name'] ?? 'Gran Premio F1'));
        foreach (($ev['competitions'] ?? []) as $c) {
            $status = mapEspnStatus((string) ($c['status']['type']['name'] ?? 'STATUS_SCHEDULED'));
            if ($status === 'FINISHED') continue;
            $iso = normalizeUtcIso((string) ($c['date'] ?? ''));
            if ($iso === '' || !isWithinWindow($iso, $nowTs - 10800, $maxTs)) continue;
            $abbr = (string) ($c['type']['abbreviation'] ?? 'Session');
            $label = $sessionLabels[$abbr] ?? $abbr;
            $items[] = [
                'id'          => 'f1_' . ($ev['id'] ?? 'ev') . '_' . ($c['id'] ?? md5($iso . $abbr)),
                'kind'        => 'event',
                'sport'       => 'f1',
                'competition' => 'F1',
                'utcDate'     => $iso,
                'status'      => $status,
                'home'        => null,
                'away'        => null,
                'title'       => $gpName,
                'subtitle'    => $label,
                'channelHint' => 'DAZN F1',
            ];
        }
    }
    return ['ok' => true, 'reason' => '', 'items' => $items];
}

function fetchEspnTennis(string $tour, int $nowTs, int $maxTs): array
{
    $code = strtoupper($tour);
    $url = "https://site.api.espn.com/apis/site/v2/sports/tennis/{$tour}/scoreboard";
    $res = httpGetEspnScoreboard($url, $nowTs, $maxTs);
    if (!$res['ok']) return ['ok' => false, 'reason' => $res['error'], 'items' => []];

    $items = [];
    foreach (($res['data']['events'] ?? []) as $ev) {
        $tournament = trim((string) ($ev['name'] ?? "Torneo $code"));
        $comps = [];
        if (!empty($ev['groupings']) && is_array($ev['groupings'])) {
            foreach ($ev['groupings'] as $g) {
                $gName = (string) ($g['grouping']['displayName'] ?? '');
                $gSlug = (string) ($g['grouping']['slug'] ?? '');
                $gLabel = trim($gName . ' ' . $gSlug);
                // Priorizar individuales y evitar mezclar cuadro masculino/femenino en torneos combinados
                if (stripos($gLabel, 'double') !== false) continue;
                if ($code === 'ATP' && preg_match('/\bwomen\b|womens/i', $gLabel)) continue;
                if ($code === 'WTA' && !preg_match('/\bwomen\b|womens/i', $gLabel) && preg_match('/\bmen\b|mens/i', $gLabel)) continue;
                foreach (($g['competitions'] ?? []) as $c) {
                    $comps[] = $c;
                }
            }
        } elseif (!empty($ev['competitions']) && is_array($ev['competitions'])) {
            $comps = $ev['competitions'];
        }
        $addedForEvent = 0;
        foreach ($comps as $c) {
            if ($addedForEvent >= 24) break;
            $status = mapEspnStatus((string) ($c['status']['type']['name'] ?? 'STATUS_SCHEDULED'));
            if ($status === 'FINISHED') continue;
            $iso = normalizeUtcIso((string) ($c['date'] ?? ''));
            if ($iso === '' || !isWithinWindow($iso, $nowTs - 14400, $maxTs)) continue;
            $p0 = $c['competitors'][0]['athlete'] ?? [];
            $p1 = $c['competitors'][1]['athlete'] ?? [];
            $n0 = trim((string) ($p0['displayName'] ?? $p0['shortName'] ?? ''));
            $n1 = trim((string) ($p1['displayName'] ?? $p1['shortName'] ?? ''));
            if ($n0 === '' || $n1 === '' || strtoupper($n0) === 'TBD' || strtoupper($n1) === 'TBD') continue;
            if (!teamMatchesFilter($n0, TENNIS_PLAYERS) && !teamMatchesFilter($n1, TENNIS_PLAYERS)) continue;
            $items[] = [
                'id'          => "ten_{$code}_" . ($c['id'] ?? md5($iso . $n0 . $n1)),
                'kind'        => 'match',
                'sport'       => 'tennis',
                'competition' => $code,
                'utcDate'     => $iso,
                'status'      => $status,
                'home'        => ['id' => $p0['id'] ?? null, 'name' => $n0, 'tla' => strtoupper(substr($n0, 0, 3)), 'crest' => $p0['flag']['href'] ?? null],
                'away'        => ['id' => $p1['id'] ?? null, 'name' => $n1, 'tla' => strtoupper(substr($n1, 0, 3)), 'crest' => $p1['flag']['href'] ?? null],
                'title'       => null,
                'subtitle'    => $tournament,
                'channelHint' => $code === 'ATP' ? 'Movistar Plus+ / Tennis TV' : 'DAZN / WTA TV',
            ];
            $addedForEvent++;
        }
    }
    return ['ok' => true, 'reason' => '', 'items' => $items];
}

function fetchLaLigaTeams(string $token, string $apiUrl): array
{
    if ($token === '' || str_starts_with($token, 'TU_TOKEN')) {
        return [];
    }
    $base = rtrim((string) preg_replace('#/matches/?$#', '', $apiUrl), '/');
    $res = httpGetJson($base . '/competitions/PD/teams', ['X-Auth-Token: ' . $token], 12);
    if (!$res['ok'] || !is_array($res['data']['teams'] ?? null)) return [];
    $teams = [];
    foreach ($res['data']['teams'] as $t) {
        $name = trim((string) ($t['shortName'] ?? $t['name'] ?? ''));
        if ($name === '') continue;
        $teams[] = [
            'id'    => $t['id'] ?? null,
            'name'  => $name,
            'tla'   => $t['tla'] ?? null,
            'crest' => $t['crest'] ?? null,
        ];
    }
    usort($teams, fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));
    return $teams;
}

/**
 * Construye diccionario `clubs` (normName -> {name, tla, crest}) para que clubes
 * populares (Boca, River, Bayern, PSG, Arsenal, Inter, Milan...) tengan escudo
 * incluso cuando no juegan en la ventana de esta semana.
 */
function fetchClubCrests(string $token, string $apiUrl, array $seedClubs = []): array
{
    $clubs = $seedClubs;
    $add = static function (string $name, ?string $tla, ?string $crest) use (&$clubs): void {
        $cleanName = trim($name);
        $cleanCrest = trim((string) $crest);
        if ($cleanName === '' || $cleanCrest === '') return;
        $k = normClubKey($cleanName);
        if ($k === '') return;
        $clubs[$k] = [
            'name'  => $cleanName,
            'tla'   => $tla !== null && trim($tla) !== '' ? strtoupper(trim($tla)) : strtoupper(substr($k, 0, 3)),
            'crest' => $cleanCrest,
        ];
    };

    // 1) football-data.org (respeta límite 10 req/min con pausa breve; ignora fallos parciales)
    if ($token !== '' && !str_starts_with($token, 'TU_TOKEN')) {
        $base = rtrim((string) preg_replace('#/matches/?$#', '', $apiUrl), '/');
        foreach (array_keys(FD_COMPETITIONS) as $code) {
            $res = httpGetJson($base . "/competitions/{$code}/teams", ['X-Auth-Token: ' . $token], 10);
            if ($res['ok'] && is_array($res['data']['teams'] ?? null)) {
                foreach ($res['data']['teams'] as $t) {
                    $add((string) ($t['shortName'] ?? $t['name'] ?? ''), $t['tla'] ?? null, $t['crest'] ?? null);
                }
            }
            if ($res['code'] === 429) break; // proteger cuota gratuita
            usleep(250000);
        }
    }

    // 2) ESPN Argentina (Boca Juniors, River Plate)
    $argRes = httpGetJson('https://site.api.espn.com/apis/site/v2/sports/soccer/arg.1/teams?limit=50', [], 10);
    if ($argRes['ok']) {
        $teamList = $argRes['data']['sports'][0]['leagues'][0]['teams'] ?? [];
        foreach ($teamList as $wrap) {
            $t = $wrap['team'] ?? [];
            $logo = $t['logos'][0]['href'] ?? null;
            $add((string) ($t['shortDisplayName'] ?? $t['displayName'] ?? ''), $t['abbreviation'] ?? null, is_string($logo) ? $logo : null);
        }
    }

    ksort($clubs);
    return $clubs;
}

function fetchBoxing(int $nowTs, int $maxTs): array
{
    $res = httpGetJson('https://www.thesportsdb.com/api/v1/json/123/eventsnextleague.php?id=4445', [], 10);
    if (!$res['ok']) return ['ok' => false, 'reason' => $res['error'], 'items' => []];
    $events = $res['data']['events'] ?? [];
    if (!is_array($events)) return ['ok' => true, 'reason' => '', 'items' => []];

    $items = [];
    foreach ($events as $ev) {
        if (!is_array($ev)) continue;
        $rawTs = trim((string) ($ev['strTimestamp'] ?? ''));
        if ($rawTs === '') {
            $d = trim((string) ($ev['dateEvent'] ?? ''));
            $t = trim((string) ($ev['strTime'] ?? '22:00:00'));
            if ($d === '') continue;
            $rawTs = $d . 'T' . $t;
        }
        if (!preg_match('/(Z|[+-]\d\d:\d\d)$/', $rawTs)) $rawTs .= 'Z';
        $iso = normalizeUtcIso($rawTs);
        if ($iso === '' || !isWithinWindow($iso, $nowTs - 18000, $maxTs)) continue;

        $title = trim((string) ($ev['strEvent'] ?? 'Velada de Boxeo'));
        $placeParts = array_filter([
            trim((string) ($ev['strVenue'] ?? '')),
            trim((string) ($ev['strCity'] ?? '')),
            trim((string) ($ev['strCountry'] ?? '')),
        ]);
        $items[] = [
            'id'          => 'box_' . ($ev['idEvent'] ?? md5($iso . $title)),
            'kind'        => 'event',
            'sport'       => 'boxing',
            'competition' => 'BOX',
            'utcDate'     => $iso,
            'status'      => 'SCHEDULED',
            'home'        => null,
            'away'        => null,
            'title'       => $title,
            'subtitle'    => $placeParts !== [] ? implode(', ', $placeParts) : 'Boxeo',
            'channelHint' => 'DAZN / ESPN',
        ];
    }
    return ['ok' => true, 'reason' => '', 'items' => array_slice($items, 0, 12)];
}

function fetchMotoGp(int $nowTs, int $maxTs): array
{
    $seasonsRes = httpGetJson('https://api.motogp.pulselive.com/motogp/v1/results/seasons', [], 10);
    if (!$seasonsRes['ok']) return ['ok' => false, 'reason' => $seasonsRes['error'], 'items' => []];
    $current = null;
    foreach ($seasonsRes['data'] as $s) {
        if (!empty($s['current'])) { $current = $s; break; }
    }
    if (!is_array($current) || empty($current['id'])) {
        return ['ok' => true, 'reason' => 'no_current_season', 'items' => []];
    }
    $evUrl = 'https://api.motogp.pulselive.com/motogp/v1/results/events?seasonUuid=' . rawurlencode((string) $current['id']) . '&isFinished=false';
    $evRes = httpGetJson($evUrl, [], 10);
    if (!$evRes['ok']) return ['ok' => false, 'reason' => $evRes['error'], 'items' => []];

    $items = [];
    foreach ($evRes['data'] as $ev) {
        if (!empty($ev['test'])) continue; // omitir tests de pretemporada
        $startRaw = (string) ($ev['date_start'] ?? '');
        if ($startRaw === '') continue;
        $iso = normalizeUtcIso(str_contains($startRaw, 'T') ? $startRaw : $startRaw . 'T12:00:00Z');
        if ($iso === '' || !isWithinWindow($iso, $nowTs - 86400, $maxTs)) continue;
        $circuit = trim((string) ($ev['circuit']['name'] ?? ''));
        $items[] = [
            'id'          => 'mgp_' . ($ev['id'] ?? md5($iso)),
            'kind'        => 'event',
            'sport'       => 'motogp',
            'competition' => 'MOTOGP',
            'utcDate'     => $iso,
            'status'      => 'SCHEDULED',
            'home'        => null,
            'away'        => null,
            'title'       => trim((string) ($ev['name'] ?? 'Gran Premio MotoGP')),
            'subtitle'    => $circuit !== '' ? $circuit : 'Fin de semana GP',
            'channelHint' => 'DAZN MotoGP',
        ];
    }
    return ['ok' => true, 'reason' => '', 'items' => $items];
}

// =========================================================================
$config = loadConfig();

if (!$isCli) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') finish(405, 'Solo GET');
    $given    = $_SERVER['HTTP_X_CRON_TOKEN'] ?? $_GET['token'] ?? '';
    $expected = (string) ($config['cron_token'] ?? '');
    if (strlen($expected) < 32 || str_starts_with($expected, 'CAMBIA') || !is_string($given) || !hash_equals($expected, $given)) {
        finish(403, 'Prohibido');
    }
}
if (!function_exists('curl_init')) {
    finish(500, 'PHP sin extensión cURL');
}

$output   = $config['output'] ?? ($isCli ? __DIR__ . '/public/partidos.json' : __DIR__ . '/partidos.json');
$stateDir = $config['state_dir'] ?? (is_dir(dirname(__DIR__) . '/private') ? dirname(__DIR__) . '/private' : __DIR__);
if ($isCli) {
    foreach ($argv as $arg) {
        if (str_starts_with($arg, '--out='))   $output   = substr($arg, 6);
        if (str_starts_with($arg, '--state=')) $stateDir = substr($arg, 8);
    }
}
foreach ([dirname($output), $stateDir] as $dir) {
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) finish(500, 'No se pudo crear un directorio');
}

$lock = fopen($stateDir . '/sync.lock', 'c');
if (!$lock) finish(500, 'No se pudo abrir el candado');
if (!flock($lock, LOCK_EX | LOCK_NB)) finish(200, 'Omitido: ya hay una sincronización en curso');

$force     = $isCli && in_array('--force', $argv, true);
$stateFile = $stateDir . '/state.json';
$state     = is_file($stateFile) ? (json_decode((string) file_get_contents($stateFile), true) ?: []) : [];
$wait      = ($state['lastAttempt'] ?? 0) + COOLDOWN - time();
if (!$force && $wait > 0) {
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

$nowTs = time();
$footballMaxTs = $nowTs + DAYS_AHEAD_FOOTBALL * 86400;
$eventsMaxTs   = $nowTs + DAYS_AHEAD_EVENTS * 86400;
$boxingMaxTs   = $nowTs + DAYS_AHEAD_BOXING * 86400;

$allItems     = [];
$sources      = [];
$staleSources = [];
$okCount      = 0;
$lastGood     = is_array($state['lastGoodBySource'] ?? null) ? $state['lastGoodBySource'] : [];

$collect = static function (string $key, array $res) use (&$allItems, &$sources, &$staleSources, &$okCount, &$lastGood): void {
    if ($res['ok']) {
        $okCount++;
        $sources[$key] = 'ok';
        $lastGood[$key] = $res['items'];
        array_push($allItems, ...$res['items']);
    } elseif (!empty($lastGood[$key]) && is_array($lastGood[$key])) {
        // Conserva último dato válido si la fuente cae temporalmente
        $sources[$key] = 'stale: ' . $res['reason'];
        $staleSources[] = $key;
        array_push($allItems, ...$lastGood[$key]);
    } else {
        $sources[$key] = $res['reason'];
    }
};

$fdToken = (string) ($config['api_token'] ?? '');
$fdUrl   = (string) ($config['api_url'] ?? 'https://api.football-data.org/v4/matches');
$collect('football-data', fetchFootballData($fdToken, $fdUrl, $nowTs, $footballMaxTs));

$prevOutput = is_file($output) ? json_decode((string) file_get_contents($output), true) : null;
$laligaTeams = fetchLaLigaTeams($fdToken, $fdUrl);
if ($laligaTeams === [] && is_array($prevOutput['laligaTeams'] ?? null)) {
    $laligaTeams = $prevOutput['laligaTeams'];
}

// Caché semanal del diccionario de escudos `clubs` (solo refresca si está vacío o supera 7 días)
$clubs = is_array($state['clubs'] ?? null) ? $state['clubs'] : (is_array($prevOutput['clubs'] ?? null) ? $prevOutput['clubs'] : []);
$clubsAge = $nowTs - (int) ($state['clubsUpdatedAt'] ?? 0);
if ($clubs === [] || $clubsAge >= CLUBS_CACHE_TTL) {
    $freshClubs = fetchClubCrests($fdToken, $fdUrl, $clubs);
    if (count($freshClubs) >= count($clubs) && count($freshClubs) > 0) {
        $clubs = $freshClubs;
        $state['clubs'] = $clubs;
        $state['clubsUpdatedAt'] = $nowTs;
    }
}

foreach (ESPN_SOCCER_LEAGUES as $slug => $meta) {
    $collect($meta['code'], fetchEspnSoccer($slug, $meta, $nowTs, $footballMaxTs));
}

$collect('UFC', fetchEspnUfc($nowTs, $eventsMaxTs));
$collect('BOX', fetchBoxing($nowTs, $boxingMaxTs));
$collect('F1', fetchEspnF1($nowTs, $eventsMaxTs));
$collect('ATP', fetchEspnTennis('atp', $nowTs, $footballMaxTs));
$collect('MOTOGP', fetchMotoGp($nowTs, $eventsMaxTs));

$state['lastGoodBySource'] = $lastGood;

if ($okCount === 0 && $allItems === []) {
    done(502, 'Ninguna fuente respondió', ['sources' => $sources]);
}

// Ordenar cronológicamente y deduplicar por id
$byId = [];
foreach ($allItems as $item) {
    $byId[$item['id']] = $item;
}
$matches = array_values($byId);
usort($matches, fn(array $a, array $b): int => [$a['utcDate'], $a['id']] <=> [$b['utcDate'], $b['id']]);

// Enriquecer `clubs` con cualquier escudo nuevo que traigan los partidos de hoy
foreach ($matches as $m) {
    if (($m['sport'] ?? '') !== 'football') continue;
    foreach ([$m['home'] ?? null, $m['away'] ?? null] as $t) {
        if (!is_array($t)) continue;
        $cname = trim((string) ($t['name'] ?? ''));
        $crest = trim((string) ($t['crest'] ?? ''));
        if ($cname === '' || $crest === '') continue;
        $ck = normClubKey($cname);
        if ($ck !== '' && empty($clubs[$ck]['crest'])) {
            $clubs[$ck] = [
                'name'  => $cname,
                'tla'   => !empty($t['tla']) ? strtoupper((string) $t['tla']) : strtoupper(substr($ck, 0, 3)),
                'crest' => $crest,
            ];
        }
    }
}
ksort($clubs);

// Publicar partidos.json SOLO si cambia el hash de contenido (sin updatedAt ni sources)
// para mantener estable el ETag en GitHub Pages; salud del cron en status.json aparte.
$contentPayload = json_encode([
    'laligaTeams' => $laligaTeams,
    'clubs'       => $clubs,
    'matches'     => $matches,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$contentHash = hash('sha256', $contentPayload);
$prevHash    = (string) ($prevOutput['hash'] ?? $state['lastContentHash'] ?? '');
$changed     = !is_file($output) || $contentHash !== $prevHash;

if ($changed) {
    writeAtomic($output, json_encode([
        'schema'      => 2,
        'hash'        => $contentHash,
        'updatedAt'   => gmdate('Y-m-d\TH:i:s\Z'),
        'source'      => 'multi',
        'sources'     => $sources,
        'laligaTeams' => $laligaTeams,
        'clubs'       => $clubs,
        'matches'     => $matches,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    $state['lastContentHash'] = $contentHash;
}

$statusPath = dirname($output) . '/status.json';
writeAtomic($statusPath, json_encode([
    'updatedAt'    => gmdate('Y-m-d\TH:i:s\Z'),
    'changed'      => $changed,
    'hash'         => $contentHash,
    'matches'      => count($matches),
    'clubs'        => count($clubs),
    'sources'      => $sources,
    'staleSources' => $staleSources,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

done(200, $changed ? 'Guardado' : 'Sin cambios', ['matches' => count($matches), 'clubs' => count($clubs), 'stale' => $staleSources, 'sources' => $sources]);
