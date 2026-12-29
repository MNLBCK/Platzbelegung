<?php

declare(strict_types=1);

define('PLATZBELEGUNG_WEB', true);
require_once __DIR__ . '/src/platzbelegung/parse_matchplan.php';

const DATA_DIR = __DIR__ . '/data';
const LATEST_SNAPSHOT = DATA_DIR . '/latest.json';
const CONFIG_FILE = __DIR__ . '/config.yaml';
const VERSION_FILE = __DIR__ . '/VERSION';
const BUILD_META_FILE = __DIR__ . '/BUILD_META.json';
const USAGE_STATS_FILE = DATA_DIR . '/club_parse_stats.json';
const SHARED_CONFIGS_FILE = DATA_DIR . '/shared_configs.json';
const STATS_PASSWORD_FILE = __DIR__ . '/.stats_password';
const APP_REPOSITORY_URL = 'https://github.com/MNLBCK/Platzbelegung';
const APP_RELEASES_URL = APP_REPOSITORY_URL . '/releases/tag/';

function isHeadRequest(): bool
{
    return (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD');
}

function jsonResponse($data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    if (isHeadRequest()) {
        return;
    }
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function loadLatestSnapshot(): ?array
{
    if (!is_file(LATEST_SNAPSHOT)) return null;
    $raw = file_get_contents(LATEST_SNAPSHOT);
    if ($raw === false) return null;
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

function pythonCommand(): string
{
    $python = __DIR__ . '/.venv/bin/python';
    return is_executable($python) ? escapeshellarg($python) : 'python3';
}

function loadConfig(): ?array
{
    if (!is_file(CONFIG_FILE) || !function_exists('shell_exec')) return null;
    $cmd = pythonCommand() . ' -c ' . escapeshellarg('import yaml, json, sys; print(json.dumps(yaml.safe_load(open(sys.argv[1], encoding="utf-8")), default=str))') . ' ' . escapeshellarg(CONFIG_FILE);
    $out = shell_exec($cmd);
    if ($out === null) return null;
    $parsed = json_decode($out, true);
    return is_array($parsed) ? $parsed : null;
}

function loadAppVersion(): string
{
    if (!is_file(VERSION_FILE)) {
        return 'dev';
    }
    $raw = trim((string)file_get_contents(VERSION_FILE));
    return $raw !== '' ? $raw : 'dev';
}

function formatFileMTime(?string $path): ?string
{
    if (!$path || !is_file($path)) {
        return null;
    }
    $mtime = filemtime($path);
    if ($mtime === false) {
        return null;
    }
    return gmdate(DATE_ATOM, $mtime);
}

function loadBuildMeta(): array
{
    if (!is_file(BUILD_META_FILE)) {
        return [];
    }
    $raw = file_get_contents(BUILD_META_FILE);
    if ($raw === false) {
        return [];
    }
    $parsed = json_decode($raw, true);
    return is_array($parsed) ? $parsed : [];
}

function runGitCommand(array $args): string
{
    if (!function_exists('shell_exec')) return '';
    $cmd = 'git -C ' . escapeshellarg(__DIR__);
    foreach ($args as $arg) {
        $cmd .= ' ' . escapeshellarg((string)$arg);
    }
    $cmd .= ' 2>/dev/null';
    $out = shell_exec($cmd);
    return trim((string)$out);
}

function loadGitVersionMeta(string $preferredReleaseVersion): array
{
    $gitDir = runGitCommand(['rev-parse', '--git-dir']);
    if ($gitDir === '') {
        return [];
    }

    $branch = runGitCommand(['rev-parse', '--abbrev-ref', 'HEAD']);
    $releaseVersion = $preferredReleaseVersion;

    if ($releaseVersion !== '') {
        $tagExists = runGitCommand(['rev-parse', '-q', '--verify', 'refs/tags/' . $releaseVersion]);
        if ($tagExists === '') {
            $releaseVersion = '';
        }
    }

    if ($releaseVersion === '') {
        $releaseVersion = runGitCommand(['describe', '--tags', '--abbrev=0', '--match', 'v*']);
    }

    if ($releaseVersion === '') {
        return [
            'branch' => $branch,
        ];
    }

    $commitsSinceRelease = (int)(runGitCommand(['rev-list', '--count', $releaseVersion . '..HEAD']) ?: '0');
    $diffFilesRaw = runGitCommand(['diff', '--name-only', $releaseVersion . '..HEAD']);
    $changedFilesSinceRelease = $diffFilesRaw === ''
        ? 0
        : count(array_filter(array_map('trim', explode("\n", $diffFilesRaw)), static fn($line) => $line !== ''));

    $displayVersion = $releaseVersion;
    if ($commitsSinceRelease > 0 || $changedFilesSinceRelease > 0) {
        $displayVersion = sprintf(
            '%s+%dc+%df',
            $releaseVersion,
            $commitsSinceRelease,
            $changedFilesSinceRelease
        );
    }

    return [
        'branch' => $branch,
        'releaseVersion' => $releaseVersion,
        'displayVersion' => $displayVersion,
        'commitsSinceRelease' => $commitsSinceRelease,
        'changedFilesSinceRelease' => $changedFilesSinceRelease,
    ];
}

function loadAppMeta(): array
{
    $baseVersion = loadAppVersion();
    $buildMeta = loadBuildMeta();
    $snapshot = loadLatestSnapshot();
    $snapshotGeneratedAt = is_array($snapshot) ? ($snapshot['generated_at'] ?? null) : null;

    $releaseVersion = trim((string)($buildMeta['releaseVersion'] ?? $baseVersion));
    if ($releaseVersion === '') {
        $releaseVersion = $baseVersion;
    }

    $gitMeta = loadGitVersionMeta($releaseVersion);
    if (!empty($gitMeta['releaseVersion'])) {
        $releaseVersion = trim((string)$gitMeta['releaseVersion']);
    }

    $displayVersion = trim((string)($gitMeta['displayVersion'] ?? $buildMeta['displayVersion'] ?? $baseVersion));
    if ($displayVersion === '') {
        $displayVersion = $baseVersion;
    }

    $repositoryUrl = trim((string)($buildMeta['repositoryUrl'] ?? APP_REPOSITORY_URL));
    if ($repositoryUrl === '') {
        $repositoryUrl = APP_REPOSITORY_URL;
    }

    $releaseUrl = trim((string)($buildMeta['releaseUrl'] ?? ''));
    if ($releaseUrl === '') {
        $releaseUrl = $releaseVersion === 'dev' ? $repositoryUrl : APP_RELEASES_URL . rawurlencode($releaseVersion);
    }

    $deployedAt = trim((string)($buildMeta['deployedAt'] ?? ''));
    if ($deployedAt === '') {
        $deployedAt = formatFileMTime(BUILD_META_FILE) ?? formatFileMTime(VERSION_FILE) ?? formatFileMTime(LATEST_SNAPSHOT) ?? '';
    }

    return [
        'version' => $displayVersion,
        'baseVersion' => $baseVersion,
        'releaseVersion' => $releaseVersion,
        'repositoryUrl' => $repositoryUrl,
        'releaseUrl' => $releaseUrl,
        'deployedAt' => $deployedAt !== '' ? $deployedAt : null,
        'snapshotGeneratedAt' => is_string($snapshotGeneratedAt) && $snapshotGeneratedAt !== '' ? $snapshotGeneratedAt : null,
        'branch' => trim((string)($gitMeta['branch'] ?? $buildMeta['branch'] ?? '')),
        'commitsSinceRelease' => (int)($gitMeta['commitsSinceRelease'] ?? $buildMeta['commitsSinceRelease'] ?? 0),
        'changedFilesSinceRelease' => (int)($gitMeta['changedFilesSinceRelease'] ?? $buildMeta['changedFilesSinceRelease'] ?? 0),
    ];
}

function extractPostalCode(?string $location): string
{
    $location = normalizeText($location);
    if ($location === '') {
        return '';
    }
    if (preg_match('/\b(\d{5})\b/', $location, $m)) {
        return $m[1];
    }
    return '';
}

function loadStatsPassword(): string
{
    $envPassword = trim((string)getenv('PLATZBELEGUNG_STATS_PASSWORD'));
    if ($envPassword !== '') {
        return $envPassword;
    }
    if (!is_file(STATS_PASSWORD_FILE)) {
        return '';
    }
    $raw = trim((string)file_get_contents(STATS_PASSWORD_FILE));
    return $raw;
}

function ensureStatsPasswordAuthorized(string $providedPassword): ?array
{
    $expectedPassword = loadStatsPassword();
    if ($expectedPassword === '') {
        return ['error' => 'Stats-Passwort ist nicht konfiguriert.', 'status' => 503];
    }
    if (!hash_equals($expectedPassword, $providedPassword)) {
        return ['error' => 'Unauthorized', 'status' => 401];
    }
    return null;
}

function lockStore(string $file)
{
    if (!is_dir(DATA_DIR) && !@mkdir(DATA_DIR, 0775, true) && !is_dir(DATA_DIR)) return false;
    $lock = @fopen($file . '.lock', 'c');
    return $lock && flock($lock, LOCK_EX) ? $lock : false;
}

function readStore(string $file, string $key): array
{
    if (!is_file($file)) return ['updatedAt' => null, $key => []];
    $store = json_decode((string)file_get_contents($file), true);
    if (!is_array($store[$key] ?? null)) {
        throw new RuntimeException('Ungültige Datendatei: ' . basename($file));
    }
    return $store;
}

function writeStore(string $file, array $store): bool
{
    $store['updatedAt'] = gmdate(DATE_ATOM);
    $json = json_encode($store, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) return false;
    $tmp = tempnam(dirname($file), '.store-');
    if ($tmp === false) return false;
    if (file_put_contents($tmp, $json) === strlen($json) && rename($tmp, $file)) return true;
    @unlink($tmp);
    return false;
}

function sanitizeSharedConfigId(string $value): string
{
    $value = strtoupper(trim($value));
    $value = preg_replace('/[^A-Z0-9]/', '', $value) ?? '';
    return substr($value, 0, 12);
}

function generateSharedConfigId(array $existing): string
{
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    for ($attempt = 0; $attempt < 20; $attempt += 1) {
        $id = '';
        for ($i = 0; $i < 6; $i += 1) {
            $id .= $chars[random_int(0, strlen($chars) - 1)];
        }
        if (!isset($existing[$id])) {
            return $id;
        }
    }
    return strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
}

function normalizeSharedClub(array $club): array
{
    $id = $club['id'];
    $entry = ['id' => $id];
    foreach (['name', 'location'] as $field) {
        $value = normalizeText($club[$field] ?? '');
        if ($value !== '') $entry[$field] = $value;
    }
    $logo = toAbsoluteUrl(trim($club['logoUrl'] ?? $club['logo'] ?? ''));
    $entry['logoUrl'] = str_starts_with($logo, FUSSBALL_DE_BASE . '/')
        ? $logo : FUSSBALL_DE_BASE . '/export.media/-/action/getLogo/format/7/id/' . rawurlencode($id);
    return $entry;
}

function listSharedConfigsForAdmin(): array
{
    $store = readStore(SHARED_CONFIGS_FILE, 'configs');
    $rows = [];
    foreach (($store['configs'] ?? []) as $id => $config) {
        if (!is_array($config)) continue;
        $rows[] = [
            'id' => sanitizeSharedConfigId((string)$id),
            'club' => is_array($config['club'] ?? null) ? $config['club'] : (object)[],
            'additionalClubs' => is_array($config['additionalClubs'] ?? null) ? array_values($config['additionalClubs']) : [],
            'updatedAt' => $config['updatedAt'] ?? null,
            'createdAt' => $config['createdAt'] ?? null,
            'hits' => (int)($config['hits'] ?? 0),
            'lastAccessedAt' => $config['lastAccessedAt'] ?? null,
        ];
    }
    usort($rows, static function (array $a, array $b): int {
        return strcmp((string)($b['updatedAt'] ?? ''), (string)($a['updatedAt'] ?? ''));
    });
    return $rows;
}

function recordClubParse(string $clubId, string $clubName = '', string $clubLogoUrl = '', string $clubLocation = ''): void
{
    $clubId = trim($clubId);
    if ($clubId === '') {
        return;
    }

    $lock = lockStore(USAGE_STATS_FILE);
    if (!$lock) return;
    try {
        $stats = readStore(USAGE_STATS_FILE, 'clubs');
    } catch (RuntimeException $e) {
        error_log($e->getMessage());
        return;
    }
    $clubs = $stats['clubs'] ?? [];
    $entry = is_array($clubs[$clubId] ?? null) ? $clubs[$clubId] : [];

    $existingLocation = normalizeText((string)($entry['location'] ?? ''));
    $resolvedLocation = normalizeText($clubLocation);
    if ($resolvedLocation === '' && $existingLocation !== '') {
        $resolvedLocation = $existingLocation;
    }

    $entry['id'] = $clubId;
    $entry['name'] = $clubName !== '' ? $clubName : (string)($entry['name'] ?? '');
    $entry['logoUrl'] = $clubLogoUrl !== '' ? $clubLogoUrl : (string)($entry['logoUrl'] ?? '');
    $entry['location'] = $resolvedLocation;
    $entry['postalCode'] = extractPostalCode($resolvedLocation);
    $entry['parses'] = ((int)($entry['parses'] ?? 0)) + 1;
    $entry['lastParsedAt'] = gmdate(DATE_ATOM);

    $clubs[$clubId] = $entry;
    $stats['clubs'] = $clubs;
    if (!writeStore(USAGE_STATS_FILE, $stats)) error_log('Statistik konnte nicht gespeichert werden.');
}

function loadTrainingAdminStats(): array
{
    $pendingDir = DATA_DIR . '/requests/pending';
    $pendingRequests = 0;
    if (is_dir($pendingDir)) {
        $files = glob($pendingDir . '/*.json');
        $pendingRequests = is_array($files) ? count($files) : 0;
    }

    $snapshot = loadLatestSnapshot();
    $parsedSessions = 0;
    if (is_array($snapshot)) {
        $sessions = $snapshot['training_sessions'] ?? [];
        if (is_array($sessions)) {
            $parsedSessions = count($sessions);
        }
    }

    return [
        'pendingRequests' => $pendingRequests,
        'parsedSessions' => $parsedSessions,
    ];
}

function loadTrainingCountsByClub(): array
{
    $counts = [];
    $add = function(string $clubName, string $field) use (&$counts): void {
        $name = normalizeText($clubName);
        if ($name === '') return;
        if (!isset($counts[$name])) {
            $counts[$name] = ['requested' => 0, 'parsed' => 0];
        }
        $counts[$name][$field] = (int)($counts[$name][$field] ?? 0) + 1;
    };

    $pendingDir = DATA_DIR . '/requests/pending';
    if (is_dir($pendingDir)) {
        $files = glob($pendingDir . '/*.json');
        if (is_array($files)) {
            foreach ($files as $file) {
                $raw = file_get_contents($file);
                if ($raw === false) continue;
                $entry = json_decode($raw, true);
                if (!is_array($entry)) continue;
                $add((string)($entry['body']['club_name'] ?? $entry['club_name'] ?? ''), 'requested');
            }
        }
    }

    $snapshot = loadLatestSnapshot();
    if (is_array($snapshot)) {
        $sessions = $snapshot['training_sessions'] ?? [];
        if (is_array($sessions)) {
            foreach ($sessions as $session) {
                if (!is_array($session)) continue;
                $clubName = (string)($session['club_name'] ?? $session['clubName'] ?? '');
                $add($clubName, 'parsed');
            }
        }
    }

    return $counts;
}

function buildStatsResponse(array $stats): array
{
    $trainingByClub = loadTrainingCountsByClub();
    $clubs = [];
    foreach (($stats['clubs'] ?? []) as $club) {
        if (!is_array($club)) {
            continue;
        }
        $clubName = normalizeText((string)($club['name'] ?? ''));
        $trainingCounts = $trainingByClub[$clubName] ?? ['requested' => 0, 'parsed' => 0];
        $clubs[] = [
            'id' => (string)($club['id'] ?? ''),
            'name' => (string)($club['name'] ?? ''),
            'logoUrl' => (string)($club['logoUrl'] ?? ''),
            'postalCode' => (string)($club['postalCode'] ?? ''),
            'location' => (string)($club['location'] ?? ''),
            'parses' => (int)($club['parses'] ?? 0),
            'trainingRequested' => (int)($trainingCounts['requested'] ?? 0),
            'trainingParsed' => (int)($trainingCounts['parsed'] ?? 0),
            'lastParsedAt' => $club['lastParsedAt'] ?? null,
        ];
    }
    usort($clubs, function(array $a, array $b): int {
        $cmp = ($b['parses'] ?? 0) <=> ($a['parses'] ?? 0);
        if ($cmp !== 0) {
            return $cmp;
        }
        return strcmp((string)($a['name'] ?? ''), (string)($b['name'] ?? ''));
    });

    $totalParses = 0;
    foreach ($clubs as $club) {
        $totalParses += (int)($club['parses'] ?? 0);
    }

    return [
        'updatedAt' => $stats['updatedAt'] ?? null,
        'totalClubs' => count($clubs),
        'totalParses' => $totalParses,
        'clubs' => $clubs,
        'training' => loadTrainingAdminStats(),
    ];
}

function saveConfig(array $config): bool
{
    if (!function_exists('exec')) return false;
    $json = json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) return false;
    $python = <<<'PY'
import json, os, sys, tempfile, yaml
path = sys.argv[2]
with tempfile.NamedTemporaryFile('w', dir=os.path.dirname(path), encoding='utf-8', delete=False) as f:
    yaml.safe_dump(json.loads(sys.argv[1]), f, allow_unicode=True, sort_keys=False)
os.chmod(f.name, os.stat(path).st_mode)
os.replace(f.name, path)
PY;
    $cmd = pythonCommand() . ' -c ' . escapeshellarg($python) . ' ' . escapeshellarg($json) . ' ' . escapeshellarg(CONFIG_FILE);
    exec($cmd, $dummy, $exitCode);
    return $exitCode === 0;
}

function getJsonBody(): array
{
    $raw = file_get_contents('php://input', false, null, 0, 65537);
    if (strlen((string)$raw) > 65536) {
        jsonResponse(['error' => 'Anfrage zu groß.'], 413);
        exit;
    }
    $data = json_decode((string)$raw, true);
    if (!is_array($data)) {
        jsonResponse(['error' => 'Ungültige JSON-Anfrage.'], 400);
        exit;
    }
    return $data;
}

// HTTP-Routing nur im Web-Context ausführen; CLI-Skripte (z.B. parse_matchplan.php)
// können backend.php sicher per require einbinden, ohne dass Routing ausgelöst wird.
// Dazu muss die einbindende Datei PLATZBELEGUNG_CLI_PARSE vor dem require definieren.
if (defined('PLATZBELEGUNG_CLI_PARSE')) {
    return;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$requestUri = (string)($_SERVER['REQUEST_URI'] ?? '/');
$uri = parse_url($requestUri, PHP_URL_PATH) ?: '/';
parse_str(parse_url($requestUri, PHP_URL_QUERY) ?: '', $query);

foreach ($query as $field => $value) {
    if (is_array($value) && ($field !== 'venueId' || array_filter($value, 'is_array'))) {
        jsonResponse(['error' => 'Ungültiger Parameter.'], 400);
        return;
    }
}

set_exception_handler(static function (Throwable $e): void {
    error_log($e->getMessage());
    jsonResponse(['error' => 'Daten konnten nicht verarbeitet werden.'], 500);
});

$editConfig = $method === 'PUT' && in_array($uri, ['/api/config/club', '/api/config/venues'], true);
if ($editConfig || str_starts_with($uri, '/api/admin/')) {
    header('Cache-Control: no-store');
    $authError = ensureStatsPasswordAuthorized(rawurldecode($_SERVER['HTTP_X_ADMIN_PASSWORD'] ?? ''));
    if ($authError !== null) {
        jsonResponse(['error' => $authError['error']], $authError['status']);
        return;
    }
}

// Die Sperre gilt vom Lesen bis zum atomaren Austausch der Datei.
if ($editConfig || in_array($uri, ['/api/shared-config', '/api/admin/shared-config', '/api/requests/submit'], true)) {
    $file = match ($uri) {
        '/api/requests/submit' => DATA_DIR . '/requests',
        '/api/shared-config', '/api/admin/shared-config' => SHARED_CONFIGS_FILE,
        default => DATA_DIR . '/config',
    };
    $lock = lockStore($file);
    if (!$lock) {
        jsonResponse(['error' => 'Speicher nicht verfügbar.'], 503);
        return;
    }
}

if ($editConfig) {
    $config = loadConfig();
    if (!$config) {
        jsonResponse(['error' => 'config.yaml konnte nicht gelesen werden.'], 500);
        return;
    }
}

if ($method === 'POST' && $uri === '/api/requests/submit') {
    // Öffentlicher Endpoint: nur Anfragen speichern. Keine automatische Verarbeitung.

    // Feldlängen begrenzen, um Disk-Fill-Angriffe zu verhindern
    $maxUrlLen  = 2048;
    $maxTextLen = 4096;
    $maxNameLen = 200;

    $body = getJsonBody();
    foreach (['source_url', 'text', 'club_name', 'team', 'age_class', 'competition', 'submitter'] as $field) {
        if (isset($body[$field]) && !is_string($body[$field])) {
            jsonResponse(['error' => 'Ungültiges Eingabefeld.'], 400);
            return;
        }
    }
    $source    = mb_substr(trim((string)($body['source_url'] ?? '')), 0, $maxUrlLen);
    $text      = mb_substr(trim((string)($body['text'] ?? '')), 0, $maxTextLen);
    $club      = mb_substr(trim((string)($body['club_name'] ?? '')), 0, $maxNameLen);
    $team      = mb_substr(trim((string)($body['team'] ?? '')), 0, $maxNameLen);
    $ageClass  = mb_substr(trim((string)($body['age_class'] ?? '')), 0, $maxNameLen);
    $competition = mb_substr(trim((string)($body['competition'] ?? '')), 0, $maxNameLen);
    $submitter = mb_substr(trim((string)($body['submitter'] ?? '')), 0, $maxNameLen) ?: ($_SERVER['REMOTE_ADDR'] ?? 'web');

    if ($source === '' && $text === '') { jsonResponse(['error' => 'Link oder Text erforderlich.'], 400); return; }
    if (str_starts_with($source, '/')) $source = toAbsoluteUrl($source);
    if ($source !== '' && (!preg_match('~^https?://~i', $source) || !parse_url($source, PHP_URL_HOST) || preg_match('/\s/', $source))) {
        jsonResponse(['error' => 'Ungültige Quelladresse.'], 400);
        return;
    }

    // Einfaches IP-basiertes Rate-Limiting: max. 5 Anfragen pro IP pro 10 Minuten
    $clientIp = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $rateDir  = DATA_DIR . '/requests/ratelimit';
    if (!is_dir($rateDir) && !mkdir($rateDir, 0775, true) && !is_dir($rateDir)) {
        jsonResponse(['error' => 'Could not create ratelimit directory'], 500); return;
    }
    $rateFile = $rateDir . '/' . md5($clientIp) . '.json';
    $rateWindow = 600; // 10 Minuten in Sekunden
    $rateLimit  = 5;
    $now = time();
    $rateData = [];
    if (file_exists($rateFile)) {
        $rateData = json_decode((string)file_get_contents($rateFile), true) ?: [];
    }
    // Einträge außerhalb des Fensters entfernen
    $rateData = array_values(array_filter($rateData, fn($ts) => ($now - $ts) < $rateWindow));
    if (count($rateData) >= $rateLimit) {
        jsonResponse(['error' => 'Zu viele Anfragen. Bitte später erneut versuchen.'], 429); return;
    }
    $rateData[] = $now;
    if (file_put_contents($rateFile, json_encode($rateData), LOCK_EX) === false) {
        jsonResponse(['error' => 'Anfrage konnte nicht verarbeitet werden.'], 500);
        return;
    }

    $id = 'req-' . gmdate('Ymd\THis') . '-' . bin2hex(random_bytes(6));
    $dir = DATA_DIR . '/requests/pending';
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        jsonResponse(['error' => 'Could not create requests directory'], 500); return;
    }

    $payload = [
        'id' => $id,
        'submitted_at' => gmdate(DATE_ATOM),
        'submitter' => $submitter,
        'body' => [
            'source_url'  => $source,
            'text'        => $text,
            'club_name'   => $club,
            'team'        => $team,
            'age_class'   => $ageClass,
            'competition' => $competition,
        ],
    ];

    $fn = $dir . '/' . $id . '.json';
    $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) { jsonResponse(['error' => 'Encoding error'], 500); return; }
    if (file_put_contents($fn . '.tmp', $json, LOCK_EX) !== strlen($json) || !rename($fn . '.tmp', $fn)) {
        @unlink($fn . '.tmp');
        jsonResponse(['error' => 'Anfrage konnte nicht gespeichert werden.'], 500);
        return;
    }

    jsonResponse(['ok' => true, 'id' => $id, 'path' => str_replace(__DIR__ . '/', '', $fn)]);
    return;
}

if (($method === 'GET' || $method === 'HEAD') && str_starts_with($uri, '/api/')) {
    if ($uri === '/api/snapshot') {
        $snapshot = loadLatestSnapshot();
        if (!$snapshot) jsonResponse(['error' => 'Kein Snapshot vorhanden. Bitte zuerst "platzbelegung scrape" ausführen.'], 404);
        else jsonResponse($snapshot);
        return;
    }

    if ($uri === '/api/meta') {
        jsonResponse(loadAppMeta());
        return;
    }

    if ($uri === '/api/games') {
        $venueIds = $query['venueId'] ?? null;
        if (!$venueIds) { jsonResponse(['error' => 'venueId parameter required'], 400); return; }
        if (!is_array($venueIds)) $venueIds = [$venueIds];
        foreach ($venueIds as $id) {
            if (!preg_match('/^[A-Za-z0-9_-]+$/', (string)$id)) { jsonResponse(['error' => 'Invalid venue ID format'], 400); return; }
        }
        $snapshot = loadLatestSnapshot();
        if (!$snapshot) { jsonResponse(['error' => 'Kein Snapshot vorhanden. Bitte zuerst "platzbelegung scrape" ausführen.'], 404); return; }
        $games = $snapshot['games'] ?? [];
        $filtered = array_values(array_filter($games, fn($g) => in_array($g['venueId'] ?? '', $venueIds, true)));
        jsonResponse($filtered);
        return;
    }

    if ($uri === '/api/search' || $uri === '/api/search/clubs') {
        $q = trim((string)($query['q'] ?? ''));
        if (mb_strlen($q) < 2) { jsonResponse(['error' => 'Suchbegriff zu kurz (min. 2 Zeichen)'], 400); return; }
        try {
            if ($uri === '/api/search') {
                $url = FUSSBALL_DE_BASE . '/suche/-/suche/' . rawurlencode($q) . '/typ/sportstaette';
                $html = httpGet($url);
                $xp = createXPathFromHtml($html);
                $nodes = $xp->query('//*[contains(@class,"search-result-item") or contains(@class,"result-item")]');
                $venues = [];
                foreach ($nodes as $item) {
                    $href = $xp->evaluate('string(.//a[1]/@href)', $item);
                    $name = normalizeText($xp->evaluate('string(.//a[1])', $item));
                    if ($name === '') $name = normalizeText($xp->evaluate('string(.//*[contains(@class,"title")][1])', $item));
                    $location = normalizeText($xp->evaluate('string(.//*[contains(@class,"location") or contains(@class,"subtitle")][1])', $item));
                    if (preg_match('#/id/([^/]+)#', $href, $m) && $name !== '') {
                        $venues[] = ['id' => $m[1], 'name' => $name, 'location' => $location, 'url' => str_starts_with($href, 'http') ? $href : FUSSBALL_DE_BASE . $href];
                    }
                }
                jsonResponse($venues);
            } else {
                $url = FUSSBALL_DE_BASE . '/suche/-/text/' . rawurlencode($q) . '/restriction/CLUB_AND_TEAM#!/';
                $html = httpGet($url);
                $xp = createXPathFromHtml($html);
                $nodes = $xp->query('//*[@id="club-search-results"]//*[@id="clublist"]//li');
                $clubs = [];
                foreach ($nodes as $item) {
                    $href = $xp->evaluate('string(.//a[contains(@class,"image-wrapper")][1]/@href)', $item);
                    $name = normalizeText($xp->evaluate('string(.//a[contains(@class,"image-wrapper")][1]//*[contains(@class,"name")][1])', $item));
                    $location = normalizeText($xp->evaluate('string(.//a[contains(@class,"image-wrapper")][1]//*[contains(@class,"sub")][1])', $item));
                    $logo = toAbsoluteUrl($xp->evaluate('string(.//a[contains(@class,"image-wrapper")][1]//img[1]/@src)', $item));
                    if (preg_match('~/id/([^/?#]+)~', $href, $m) && $name !== '') {
                        $clubs[] = ['id' => $m[1], 'name' => $name, 'location' => $location, 'logoUrl' => $logo, 'url' => str_starts_with($href, 'http') ? $href : FUSSBALL_DE_BASE . $href];
                    }
                }
                jsonResponse($clubs);
            }
        } catch (Throwable $e) {
            jsonResponse(['error' => 'Fehler bei der Suche'], 502);
        }
        return;
    }

    if ($uri === '/api/club-matchplan') {
        $id = trim((string)($query['id'] ?? ''));
        $dateFrom = (string)($query['dateFrom'] ?? '');
        $dateTo = (string)($query['dateTo'] ?? '');
        $matchType = isset($query['matchType']) ? (int)$query['matchType'] : 1;
        $max = isset($query['max']) ? max(1, (int)$query['max']) : null;
        $clubName = trim((string)($query['clubName'] ?? ''));
        $clubLogoUrl = trim((string)($query['clubLogoUrl'] ?? ''));
        $clubLocation = trim((string)($query['clubLocation'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $id)) { jsonResponse(['error' => 'Gültige Vereins-ID erforderlich.'], 400); return; }
        if (!validMatchplanRange($dateFrom, $dateTo)) { jsonResponse(['error' => 'Ungültiger Zeitraum (YYYY-MM-DD).'], 400); return; }
        try {
            $games = fetchClubMatchplan($id, $dateFrom, $dateTo, $max, $matchType);
            if (!isHeadRequest()) recordClubParse($id, $clubName, $clubLogoUrl, $clubLocation);
            jsonResponse($games);
        } catch (Throwable $e) {
            jsonResponse(['error' => 'Fehler beim Laden des Vereinsspielplans'], 502);
        }
        return;
    }

    if ($uri === '/api/admin/club-parse-stats') {
        jsonResponse(buildStatsResponse(readStore(USAGE_STATS_FILE, 'clubs')));
        return;
    }

    if ($uri === '/api/admin/config') {
        $config = loadConfig();
        if ($config === null) {
            jsonResponse(['error' => 'config.yaml nicht gefunden.'], 404);
            return;
        }
        jsonResponse($config);
        return;
    }

    if ($uri === '/api/admin/dashboard') {
        $config = loadConfig();
        jsonResponse([
            'stats' => buildStatsResponse(readStore(USAGE_STATS_FILE, 'clubs')),
            'config' => $config === null ? null : $config,
            'configAvailable' => $config !== null,
            'sharedConfigs' => listSharedConfigsForAdmin(),
        ]);
        return;
    }

    if ($uri === '/api/admin/shared-configs') {
        jsonResponse(['configs' => listSharedConfigsForAdmin()]);
        return;
    }

    if ($uri === '/api/shared-config') {
        $id = sanitizeSharedConfigId((string)($query['id'] ?? ''));
        if ($id === '') {
            jsonResponse(['error' => 'Konfigurations-ID erforderlich.'], 400);
            return;
        }
        $store = readStore(SHARED_CONFIGS_FILE, 'configs');
        $config = $store['configs'][$id] ?? null;
        if (!is_array($config)) {
            jsonResponse(['error' => 'Konfiguration nicht gefunden.'], 404);
            return;
        }
        if (!isHeadRequest()) {
            $config['hits'] = ((int)($config['hits'] ?? 0)) + 1;
            $config['lastAccessedAt'] = gmdate(DATE_ATOM);
            $store['configs'][$id] = $config;
            if (!writeStore(SHARED_CONFIGS_FILE, $store)) error_log('Zugriff konnte nicht gezählt werden.');
        }
        jsonResponse([
            'id' => $id,
            'club' => is_array($config['club'] ?? null) ? $config['club'] : (object)[],
            'additionalClubs' => is_array($config['additionalClubs'] ?? null) ? array_values($config['additionalClubs']) : [],
            'updatedAt' => $config['updatedAt'] ?? null,
        ]);
        return;
    }

    if ($uri === '/api/demo') {
        $today = new DateTimeImmutable('today', new DateTimeZone('Europe/Berlin'));
        $entries = [
            [0,10,0,'SV Demo 1','FC Test A','Kreisliga','platz1','Sportplatz 1'],
            [0,12,0,'VfB Demo 2','TSV Test B','Kreispokal','platz1','Sportplatz 1'],
            [1,15,0,'SC Demo 3','FC Test C','A-Junioren','platz1','Sportplatz 1'],
            [2,11,0,'FC Demo 4','SV Test D','Kreisliga','platz2','Sportplatz 2'],
        ];
        $games = array_map(function(array $g) use ($today) {
            [$off,$h,$m,$home,$guest,$comp,$vid,$vname] = $g;
            $d = $today->modify("+$off day")->setTime($h,$m);
            return [
                'venueId'=>$vid,'venueName'=>$vname,'date'=>$d->format('d.m.Y'),'time'=>$d->format('H:i'),
                'homeTeam'=>$home,'guestTeam'=>$guest,'competition'=>$comp,'startDate'=>$d->format(DATE_ATOM),
            ];
        }, $entries);
        jsonResponse($games);
        return;
    }

    if ($uri === '/api/config') {
        $config = loadConfig();
        if (!$config) { jsonResponse(['error' => 'config.yaml nicht gefunden.'], 404); return; }
        jsonResponse(['club'=>$config['club'] ?? (object)[], 'season'=>$config['season'] ?? '', 'venues'=>$config['venues'] ?? []]);
        return;
    }

    jsonResponse(['error' => 'Not found'], 404);
    return;
}

if ($method === 'PUT' && $uri === '/api/config/club') {
    $body = getJsonBody();
    if (!is_string($body['id'] ?? null) || !is_string($body['name'] ?? '')) {
        jsonResponse(['error' => 'Ungültige Vereinsdaten.'], 400);
        return;
    }
    $id = trim($body['id']);
    $name = trim($body['name'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $id)) { jsonResponse(['error' => 'Gültige Vereins-ID erforderlich.'], 400); return; }
    $config['club'] = ['id' => $id];
    if ($name !== '') $config['club']['name'] = $name;
    if (!saveConfig($config)) { jsonResponse(['error' => 'Konfiguration konnte nicht gespeichert werden.'], 500); return; }
    jsonResponse(['ok' => true, 'club' => $config['club']]);
    return;
}

if ($method === 'PUT' && $uri === '/api/config/venues') {
    $body = getJsonBody();
    $venues = $body['venues'] ?? null;
    if (!is_array($venues) || !array_is_list($venues)) {
        jsonResponse(['error' => 'Spielstätten als Liste angeben.'], 400);
        return;
    }
    $config['venues'] = [];
    foreach ($venues as $venue) {
        $entry = [];
        if (is_array($venue)) {
            foreach (['id', 'name'] as $key) {
                if (!isset($venue[$key])) continue;
                if (!is_string($venue[$key])) {
                    jsonResponse(['error' => 'Ungültige Spielstätte.'], 400);
                    return;
                }
                if (trim($venue[$key]) !== '') $entry[$key] = trim($venue[$key]);
            }
            foreach (['aliases', 'name_patterns'] as $key) {
                $values = $venue[$key] ?? [];
                if (!is_array($values) || !array_is_list($values) || array_filter($values, fn($v) => !is_string($v) || trim($v) === '')) {
                    jsonResponse(['error' => "Ungültige Liste für $key."], 400);
                    return;
                }
                if ($values) $entry[$key] = $values;
            }
        }
        if (!$entry) {
            jsonResponse(['error' => 'Leere oder ungültige Spielstätte.'], 400);
            return;
        }
        $config['venues'][] = $entry;
    }
    if (!saveConfig($config)) { jsonResponse(['error' => 'Konfiguration konnte nicht gespeichert werden.'], 500); return; }
    jsonResponse(['ok' => true, 'venues' => $config['venues']]);
    return;
}

if ($method === 'POST' && $uri === '/api/shared-config') {
    $body = getJsonBody();
    $extra = $body['additionalClubs'] ?? [];
    if (!is_array($extra) || !array_is_list($extra) || !is_string($body['id'] ?? '')) {
        jsonResponse(['error' => 'Ungültige Konfiguration.'], 400);
        return;
    }
    foreach ([$body['club'] ?? null, ...$extra] as $club) {
        if (!is_array($club) || !is_string($club['id'] ?? null) || !preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $club['id'])) {
            jsonResponse(['error' => 'Ungültige Vereins-ID.'], 400);
            return;
        }
        foreach (['name', 'location', 'logoUrl', 'logo'] as $key) {
            if (isset($club[$key]) && !is_string($club[$key])) {
                jsonResponse(['error' => 'Ungültige Vereinsdaten.'], 400);
                return;
            }
        }
    }
    $payload = [
        'club' => normalizeSharedClub($body['club']),
        'additionalClubs' => array_map('normalizeSharedClub', $extra),
    ];
    $store = readStore(SHARED_CONFIGS_FILE, 'configs');
    $configs = $store['configs'];
    $id = sanitizeSharedConfigId((string)($body['id'] ?? ''));
    if ($id === '') {
        $id = generateSharedConfigId($configs);
    }
    $now = gmdate(DATE_ATOM);
    if (isset($configs[$id])) {
        jsonResponse(['error' => 'Diese ID ist vergeben. Für eine neue Konfiguration das ID-Feld leeren.'], 409);
        return;
    }
    $configs[$id] = $payload + [
        'createdAt' => $now,
        'updatedAt' => $now,
        'hits' => 0,
        'lastAccessedAt' => null,
    ];
    $store['configs'] = $configs;
    if (!writeStore(SHARED_CONFIGS_FILE, $store)) {
        jsonResponse(['error' => 'Konfiguration konnte nicht gespeichert werden.'], 500);
        return;
    }
    jsonResponse(['ok' => true, 'id' => $id, 'config' => $configs[$id]]);
    return;
}

if ($method === 'PATCH' && $uri === '/api/admin/shared-config') {
    $id = sanitizeSharedConfigId((string)($query['id'] ?? ''));
    if ($id === '') {
        jsonResponse(['error' => 'Konfigurations-ID erforderlich.'], 400);
        return;
    }
    $body = getJsonBody();
    $newId = sanitizeSharedConfigId((string)($body['newId'] ?? ''));
    if ($newId === '') {
        jsonResponse(['error' => 'Neue Konfigurations-ID erforderlich.'], 400);
        return;
    }
    $store = readStore(SHARED_CONFIGS_FILE, 'configs');
    $config = $store['configs'][$id] ?? null;
    if (!is_array($config)) {
        jsonResponse(['error' => 'Konfiguration nicht gefunden.'], 404);
        return;
    }
    if ($newId !== $id && isset($store['configs'][$newId])) {
        jsonResponse(['error' => 'Konfigurations-ID bereits vorhanden.'], 409);
        return;
    }
    $config['updatedAt'] = gmdate(DATE_ATOM);
    unset($store['configs'][$id]);
    $store['configs'][$newId] = $config;
    if (!writeStore(SHARED_CONFIGS_FILE, $store)) {
        jsonResponse(['error' => 'Konfiguration konnte nicht umbenannt werden.'], 500);
        return;
    }
    jsonResponse(['ok' => true, 'id' => $newId]);
    return;
}

if ($method === 'DELETE' && $uri === '/api/admin/shared-config') {
    $id = sanitizeSharedConfigId((string)($query['id'] ?? ''));
    if ($id === '') {
        jsonResponse(['error' => 'Konfigurations-ID erforderlich.'], 400);
        return;
    }
    $store = readStore(SHARED_CONFIGS_FILE, 'configs');
    if (!isset($store['configs'][$id])) {
        jsonResponse(['error' => 'Konfiguration nicht gefunden.'], 404);
        return;
    }
    unset($store['configs'][$id]);
    if (!writeStore(SHARED_CONFIGS_FILE, $store)) {
        jsonResponse(['error' => 'Konfiguration konnte nicht gelöscht werden.'], 500);
        return;
    }
    jsonResponse(['ok' => true]);
    return;
}

if (($method === 'GET' || $method === 'HEAD') && ($uri === '/' || !str_starts_with($uri, '/api/'))) {
    $file = $uri === '/' ? '/index.html' : $uri;
    if ($uri === '/admin') {
        $file = '/admin.html';
    }
    $path = realpath(__DIR__ . '/public' . $file);
    $public = realpath(__DIR__ . '/public');
    if ($path && $public && str_starts_with($path, $public . DIRECTORY_SEPARATOR) && is_file($path)) {
        $ext = pathinfo($path, PATHINFO_EXTENSION);
        $mime = [
            'html'=>'text/html; charset=utf-8',
            'css'=>'text/css; charset=utf-8',
            'js'=>'application/javascript; charset=utf-8',
            'png'=>'image/png',
            'jpg'=>'image/jpeg',
            'jpeg'=>'image/jpeg',
            'svg'=>'image/svg+xml',
            'json'=>'application/json; charset=utf-8',
        ][$ext] ?? 'application/octet-stream';
        header('Content-Type: ' . $mime);
        if (!isHeadRequest()) {
            readfile($path);
        }
        return;
    }
}

jsonResponse(['error' => 'Not found'], 404);
