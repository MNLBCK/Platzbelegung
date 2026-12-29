<?php

declare(strict_types=1);

/**
 * Test für parse_matchplan.php CLI-Skript.
 *
 * Prüft:
 * - Fehlende Argumente → Exit-Code 1, Fehlermeldung auf stderr
 * - Ungültiges Datumsformat → Exit-Code 1
 * - Datumsgrenzen und Spielplan-HTML ohne externe Netzwerkzugriffe
 */

function fail(string $message): void
{
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
}

function assert_true(bool $cond, string $message): void
{
    if (!$cond) {
        fail($message);
    }
}

function run_parse_script(array $args): array
{
    $script = __DIR__ . '/../../parse_matchplan.php';
    $cmd = array_merge(['php', $script], $args);
    $result = proc_open(
        implode(' ', array_map('escapeshellarg', $cmd)),
        [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $pipes
    );
    if (!is_resource($result)) {
        fail('Could not start parse_matchplan.php');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($result);
    return ['stdout' => $stdout, 'stderr' => $stderr, 'exitCode' => $exitCode];
}

// Test 1: Keine Argumente → Exit-Code 1 und Fehlermeldung
$result = run_parse_script([]);
assert_true($result['exitCode'] === 1, 'Expected exit code 1 when no args');
assert_true(str_contains($result['stderr'], '--id'), 'Expected --id in error message');

// Test 2: Nur --id → fehlende dateFrom/dateTo → Exit-Code 1
$result = run_parse_script(['--id=TESTCLUB']);
assert_true($result['exitCode'] === 1, 'Expected exit code 1 when dateFrom/dateTo missing');

// Test 3: Ungültiges Datumsformat → Exit-Code 1
$result = run_parse_script([
    '--id=TESTCLUB',
    '--date-from=01.01.2026',  // falsches Format
    '--date-to=31.12.2026',
]);
assert_true($result['exitCode'] === 1, 'Expected exit code 1 for invalid date format');
assert_true(str_contains($result['stderr'], 'YYYY-MM-DD'), 'Expected YYYY-MM-DD in error message');

$result = run_parse_script(['--id=TEST', '--date-from=2026-02-29', '--date-to=2026-03-01']);
assert_true($result['exitCode'] === 1 && str_contains($result['stderr'], 'YYYY-MM-DD'), 'Invalid leap day');

define('PLATZBELEGUNG_WEB', true);
require __DIR__ . '/../../src/platzbelegung/parse_matchplan.php';

assert_true(!validMatchplanRange('2026-03-01', '2026-02-28'), 'Reversed period');
assert_true(parseGermanDate('31.02.26', '12:00') === null, 'Invalid day');
assert_true(parseGermanDate('01.01.26', '12:00')->format('P') === '+01:00', 'Winter time');
$html = <<<'HTML'
<table class="table-striped"><tbody>
<tr class="row-competition"><td class="column-date">01.07.2026 14:30</td><td class="column-team">Liga</td></tr>
<tr><td class="column-club">Heim</td><td class="column-club">Gast</td></tr>
<tr class="row-venue"><td colspan="3">Platz 1</td></tr>
<tr><td class="column-club">Heim</td><td class="column-club">Gast</td><td class="column-score">Absetzung</td></tr>
<tr><td class="column-club">Heim</td><td class="column-club">Gast</td><td class="column-score">Ausfall</td></tr>
<tr><td class="column-club">Heim</td><td class="column-club">Gast</td><td class="column-score">15.07.2026 18:00</td></tr>
<tr><td class="column-club">Heim</td><td class="column-club">Spielfrei</td></tr>
</tbody></table>
HTML;
$games = parseClubMatchplanHtml($html);
assert_true(count($games) === 1, 'Expected one active match');
assert_true($games[0]['startDate'] === '2026-07-01T14:30:00+02:00', 'Summer time and four-digit year');
assert_true($games[0]['venueId'] === 'platz-1', 'Venue');
assert_true(parseClubMatchplanHtml('<table class="table-striped"></table>') === [], 'Empty schedule');
try {
    parseClubMatchplanHtml('<html>Wartung</html>');
    fail('Unexpected response must fail');
} catch (RuntimeException $e) {
    assert_true(str_contains($e->getMessage(), 'Spielplantabelle'), 'Invalid response');
}

function fixturePage(int $first, int $last, ?int $next): string
{
    $html = '<table class="table-striped"><tbody><tr class="row-headline"><td>Samstag, 04.07.26</td></tr>';
    for ($i = $first; $i <= $last; $i++) {
        $html .= '<tr class="row-competition"><td class="column-date">14:30</td></tr>'
            . '<tr><td class="column-club">Heim ' . $i . '</td><td class="column-club">Gast</td></tr>';
    }
    $html .= '</tbody>';
    if ($next !== null) {
        $html .= "<tfoot><tr class='load-more'><td><form data-ajax-defaults=\"{'max':200,'offset':$next}\"></form></td></tr></tfoot>";
    }
    return $html . '</table>';
}

$pages = fn(int $offset) => match ($offset) {
    0 => fixturePage(1, 200, 200),
    200 => fixturePage(200, 202, null),
};
$games = collectMatchplanPages($pages, null, 1);
assert_true(count($games) === 202 && $games[201]['homeTeam'] === 'Heim 202', 'Pagination and overlap');
assert_true($games[199]['date'] === '04.07.2026', 'Inherit date for repeated kickoffs');
assert_true(count(collectMatchplanPages($pages, 201, 1)) === 201, 'Explicit limit above 200');
try {
    collectMatchplanPages(fn($offset) => fixturePage(1, 1, 0), null, 1);
    fail('Stalled pagination must fail');
} catch (RuntimeException $e) {
    assert_true(str_contains($e->getMessage(), 'vollständig'), 'Incomplete response');
}

fwrite(STDOUT, "OK\n");
