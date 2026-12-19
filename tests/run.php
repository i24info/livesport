<?php
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/src/Config.php';
require_once $root . '/src/Logger.php';
require_once $root . '/src/Guard.php';
require_once $root . '/src/HttpClient.php';
require_once $root . '/src/FeedParser.php';
require_once $root . '/src/CsvStore.php';
require_once $root . '/src/Scraper.php';

use LivesportScraper\Config;
use LivesportScraper\CsvStore;
use LivesportScraper\FeedParser;
use LivesportScraper\Guard;
use LivesportScraper\HttpTransportInterface;
use LivesportScraper\Scraper;

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $msg): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
    } else {
        $failed++;
        fwrite(STDERR, "FAIL: {$msg}
");
    }
}

function assertEq(mixed $expected, mixed $actual, string $msg): void
{
    global $passed, $failed;
    if ($expected === $actual) {
        $passed++;
    } else {
        $failed++;
        fwrite(STDERR, "FAIL: {$msg}
  expected: " . var_export($expected, true) . "
  actual:   " . var_export($actual, true) . "
");
    }
}

function rmrf(string $dir): void
{
    if (!is_dir($dir)) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}

final class MockTransport implements HttpTransportInterface
{
    /** @var callable(string, array<string, string>): array{status: int, body: string, error: ?string} */
    private $handler;
    /** @var list<string> */
    public array $urls = [];

    /** @param callable(string, array<string, string>): array{status: int, body: string, error: ?string} $handler */
    public function __construct(callable $handler)
    {
        $this->handler = $handler;
    }

    public function get(string $url, array $headers = [], int $timeoutSec = 20, int $connectTimeoutSec = 10): array
    {
        $this->urls[] = $url;
        return ($this->handler)($url, $headers);
    }
}

// 1) FeedParser: daily list feed (finished, postponed excluded, periods, winner)
$nowTs = strtotime('2026-12-19 10:00:00 UTC');
$matchTs1 = $nowTs - 3600;     // 1h ago (inside 24h)
$matchTsOld = $nowTs - 100000; // ~27.7h ago (outside 24h)

$rawFeed = "ZA÷SPAIN: LaLiga¬ZY÷Spain¬~AA÷mFin001¬AD÷{$matchTs1}¬AO÷" . ($matchTs1 + 6000) . "¬AE÷Real Madrid¬AF÷Sevilla¬AG÷2¬AH÷1¬AT÷2¬AU÷1¬AB÷3¬AC÷3¬BA÷1¬BB÷0¬BC÷1¬BD÷1¬ER÷Round 17¬~"
    . "AA÷mPost02¬AD÷{$matchTs1}¬AE÷Team A¬AF÷Team B¬AB÷3¬AC÷4¬~" // postponed: excluded
    . "AA÷mLive03¬AD÷{$matchTs1}¬AE÷Live A¬AF÷Live B¬AG÷1¬AH÷0¬AB÷2¬AC÷12¬~" // live: excluded
    . "AA÷mOt0004¬AD÷{$matchTs1}¬AE÷Barca¬AF÷Valencia¬AG÷3¬AH÷2¬AT÷2¬AU÷2¬AB÷3¬AC÷10¬~";

$parsed = FeedParser::parseDailyFeed($rawFeed, 'football', 'direct', 'Europe/Kyiv', $nowTs);
assertEq(2, count($parsed), 'parseDailyFeed keeps finished & AOT, excludes postponed & live');
assertEq('mFin001', $parsed[0]['match_id'], 'match_id parsed');
assertEq('Spain', $parsed[0]['country'], 'country parsed');
assertEq('LaLiga', $parsed[0]['tournament'], 'tournament parsed');
assertEq('Round 17', $parsed[0]['round'], 'round parsed');
assertEq('home', $parsed[0]['winner'], 'winner home');
assertEq('H1:1-0;H2:1-1', $parsed[0]['score_periods'], 'list periods parsed');
assertEq('after_ot', $parsed[1]['status'], 'AC=10 mapped to after_ot');

// 2) FeedParser: dc_1, df_st_1, df_sui_1
$dc = FeedParser::parseDcFeed("DA÷3¬DD÷" . ($matchTs1 + 6300) . "¬DM÷After Extra Time¬DX÷ST,LI,OD,HH¬~");
assertTrue($dc['has_stats'], 'dc detects ST tab');
assertEq('After Extra Time', $dc['match_note'], 'dc parses DM note');

$st = FeedParser::parseStatsFeed("SE÷Match¬~SG÷Expected goals (xG)¬SH÷1.85¬SI÷0.74¬~SG÷Ball possession¬SH÷61%¬SI÷39%¬~SE÷1st Half¬~SG÷Shots on target¬SH÷4¬SI÷1¬~");
assertEq(['1.85', '0.74'], $st['Match']['Expected goals (xG)'], 'stats parses xG');
assertEq(['4', '1'], $st['1st Half']['Shots on target'], 'stats parses 1st Half');

$sui = FeedParser::parseSummaryFeed("AC÷1st Half¬IG÷1¬IH÷0¬~III÷evt1¬IK÷Goal¬~AC÷2nd Half¬IG÷1¬IH÷1¬~MIT÷VEN¬MIV÷Santiago Bernabeu¬MIT÷TWN¬MIV÷Madrid¬MIT÷ATT¬MIV÷75 000¬MIT÷REF¬MIV÷Gil Manzano¬~");
assertEq('1st Half:1-0;2nd Half:1-1', $sui['score_periods'], 'sui parses periods');
assertEq('Santiago Bernabeu, Madrid (Att: 75 000)', $sui['venue'], 'sui parses venue+city+attendance');
assertEq(['Gil Manzano'], $sui['referees'], 'sui parses referee');
assertEq(1, $sui['incidents_count'], 'sui counts incidents');

// 3) FeedParser: flashscore.mobi HTML fallback
$mobiHtml = '<h4>ENGLAND: Premier League</h4><span>15:00</span> Arsenal - Chelsea <a href="/match/mobi001/?s=3" class="fin">2:1</a><br/>';
$mobiRows = FeedParser::parseMobiListHtml($mobiHtml, 'football', '2026-12-19', 'mobi', 'Europe/Kyiv', $nowTs);
assertEq(1, count($mobiRows), 'mobi HTML parses finished match');
assertEq('mobi001', $mobiRows[0]['match_id'], 'mobi match_id');
assertEq('Arsenal', $mobiRows[0]['home_team'], 'mobi home team');
assertEq('Chelsea', $mobiRows[0]['away_team'], 'mobi away team');
assertEq('2', $mobiRows[0]['home_score'], 'mobi home score');
assertEq('1', $mobiRows[0]['away_score'], 'mobi away score');

// 4) CsvStore: merge, dedup, preserve details, 24h rolling window & Arhiv rotation
$tmpDir = sys_get_temp_dir() . '/livesport_test_' . bin2hex(random_bytes(4));
$store = new CsvStore($tmpDir, $tmpDir . '/Arhiv');

$oldRow = $parsed[0];
$oldRow['match_id'] = 'mOld999';
$oldRow['start_utc'] = gmdate('Y-m-d H:i:s', $matchTsOld);
$oldRow['finish_utc'] = gmdate('Y-m-d H:i:s', $matchTsOld + 5400);
$oldRow['details_fetched'] = '1';
$oldRow['stats_json'] = '{"Match":{"Total shots":["10","5"]}}';

$enrichedExisting = $parsed[0];
$enrichedExisting['details_fetched'] = '1';
$enrichedExisting['venue'] = 'Bernabeu';
$enrichedExisting['stats_json'] = '{"Match":{"Ball possession":["60%","40%"]}}';

$store->writeAtomic($store->activePath('football'), [
    'mOld999' => $oldRow,
    'mFin001' => $enrichedExisting,
]);

// Incoming has mFin001 without details + mOt0004 new
$existing = $store->readById($store->activePath('football'));
$res = $store->mergeAndRotate('football', $existing, $parsed, 24, $nowTs);
assertEq(2, $res['active_count'], 'active CSV keeps 2 matches inside 24h');
assertEq(1, $res['archived_count'], 'expired match moved to Arhiv');

$afterActive = $store->readById($store->activePath('football'));
assertEq('1', $afterActive['mFin001']['details_fetched'], 'existing details preserved on re-merge');
assertEq('Bernabeu', $afterActive['mFin001']['venue'], 'existing venue preserved on re-merge');
assertTrue(!isset($afterActive['mOld999']), 'old match removed from active CSV');

$ymOld = gmdate('Y-m', $matchTsOld + 5400);
$archRows = $store->readById($store->archivePath('football', $ymOld));
assertTrue(isset($archRows['mOld999']), 'old match exists in Arhiv/football_YYYY-MM.csv');

// 5) Guard: hourly cadence enforcement
$guard = new Guard($tmpDir, 3300);
$guard->recordRun($nowTs - 600); // 10 min ago
$cad = $guard->checkCadence($nowTs);
assertTrue(!$cad['allowed'], 'guard blocks run within 55 min');
assertEq(2700, $cad['wait_sec'], 'guard computes exact remaining wait_sec');

// 6) Scraper full run with MockTransport: ZenRows fallback on 403 + status.json + 6 CSVs
$tmpDir2 = sys_get_temp_dir() . '/livesport_test_run_' . bin2hex(random_bytes(4));
$transport = new MockTransport(static function (string $url, array $headers) use ($rawFeed, $matchTs1): array {
    // Simulate direct host blocked with 403, ZenRows succeeds with 200
    if (str_starts_with($url, 'https://500.flashscore.ninja') || str_starts_with($url, 'https://global.flashscore.ninja')) {
        return ['status' => 403, 'body' => 'Blocked', 'error' => null];
    }
    if (str_starts_with($url, 'https://api.zenrows.com/v1/')) {
        if (str_contains($url, 'dc_1_')) {
            return ['status' => 200, 'body' => "DA÷3¬DD÷" . ($matchTs1 + 6300) . "¬DX÷ST¬~", 'error' => null];
        }
        if (str_contains($url, 'df_st_1_')) {
            return ['status' => 200, 'body' => "SE÷Match¬~SG÷Ball possession¬SH÷55%¬SI÷45%¬~", 'error' => null];
        }
        if (str_contains($url, 'df_sui_1_')) {
            return ['status' => 200, 'body' => "AC÷1st Half¬IG÷1¬IH÷0¬~MIT÷VEN¬MIV÷Arena Test¬~", 'error' => null];
        }
        return ['status' => 200, 'body' => $rawFeed, 'error' => null];
    }
    return ['status' => 404, 'body' => '', 'error' => null];
});

$cfg = Config::load(null, [
    'output_dir' => $tmpDir2,
    'delay_min_ms' => 0,
    'delay_max_ms' => 0,
    'zenrows_api_key' => 'test_dummy_key_12345',
    'max_details_per_run' => 10,
]);
$scraper = new Scraper($cfg, $transport, false);
$runRes = $scraper->run(['force' => true, 'now_ts' => $nowTs]);

assertTrue($runRes['ok'] === true, 'full scraper run ok via ZenRows fallback');
assertTrue($runRes['zenrows_used'] === true, 'zenrows_used is true after direct 403');
assertEq(6, count($runRes['sports']), 'all 6 sports reported');
foreach (['football', 'tennis', 'basketball', 'ice_hockey', 'handball', 'volleyball'] as $sp) {
    assertTrue(is_file($tmpDir2 . '/' . $sp . '.csv'), "CSV created for {$sp}");
}
assertTrue(is_file($tmpDir2 . '/status.json'), 'status.json created');
assertTrue(is_file($tmpDir2 . '/scraper.log'), 'scraper.log created');

// Second immediate run without --force must be rate_limited
$runRes2 = $scraper->run(['force' => false, 'now_ts' => $nowTs + 60]);
assertEq('rate_limited', $runRes2['status'], 'second run within 1h is rate_limited');

rmrf($tmpDir);
rmrf($tmpDir2);

echo "Tests finished: {$passed} passed, {$failed} failed.
";
exit($failed === 0 ? 0 : 1);
