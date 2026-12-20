<?php
declare(strict_types=1);

namespace LivesportScraper;

use DateTimeImmutable;
use DateTimeZone;

final class Scraper
{
    /** @var array<string, mixed> */
    private array $config;
    private HttpClient $http;
    private CsvStore $store;
    private Guard $guard;
    private Logger $logger;

    /** @param array<string, mixed> $config */
    public function __construct(
        array $config,
        ?HttpTransportInterface $transport = null,
        bool $echoLogs = false
    ) {
        $this->config = $config;
        $this->http = new HttpClient($config, $transport);
        $this->store = new CsvStore((string)$config['output_dir'], (string)$config['archive_dir']);
        $this->guard = new Guard((string)$config['output_dir'], (int)($config['min_interval_sec'] ?? 3300));
        $this->logger = new Logger(
            rtrim((string)$config['output_dir'], '/\\') . '/scraper.log',
            (int)($config['log_max_bytes'] ?? 2097152),
            $echoLogs
        );
    }

    /**
     * Run one scrape cycle across all configured sports (or a single sport if specified).
     *
     * @param array{force?: bool, sport?: ?string, dry_run?: bool, max_details?: ?int, fetch_details?: ?bool, now_ts?: ?int} $options
     * @return array<string, mixed>
     */
    public function run(array $options = []): array
    {
        $force = (bool)($options['force'] ?? false);
        $onlySport = isset($options['sport']) && is_string($options['sport']) && $options['sport'] !== '' ? $options['sport'] : null;
        $dryRun = (bool)($options['dry_run'] ?? false);
        $nowTs = isset($options['now_ts']) && is_int($options['now_ts']) ? $options['now_ts'] : time();
        $startedAt = microtime(true);
        $displayTz = (string)($this->config['display_timezone'] ?? 'Europe/Kyiv');
        $kyivTz = new DateTimeZone($displayTz);
        $utcTz = new DateTimeZone('UTC');

        $outputDir = (string)$this->config['output_dir'];
        $archiveDir = (string)$this->config['archive_dir'];
        if (!is_dir($outputDir)) {
            @mkdir($outputDir, 0755, true);
        }
        if (!is_dir($archiveDir)) {
            @mkdir($archiveDir, 0755, true);
        }

        if (!$this->guard->acquireLock()) {
            $this->logger->warn('Skip: another scraper process is already running');
            return [
                'ok' => false,
                'status' => 'locked',
                'message' => 'Інший процес імпорту вже виконується.',
            ];
        }

        try {
            $cadence = $this->guard->checkCadence($nowTs);
            if (!$force && !$cadence['allowed']) {
                $nextKyiv = (new DateTimeImmutable('@' . $cadence['next_allowed_ts']))->setTimezone($kyivTz)->format('Y-m-d H:i:s');
                $this->logger->info('Skip: hourly cadence guard active', [
                    'wait_sec' => $cadence['wait_sec'],
                    'next_allowed_kyiv' => $nextKyiv,
                ]);
                return [
                    'ok' => false,
                    'status' => 'rate_limited',
                    'wait_sec' => $cadence['wait_sec'],
                    'next_allowed_utc' => gmdate('Y-m-d H:i:s', $cadence['next_allowed_ts']),
                    'next_allowed_kyiv' => $nextKyiv,
                    'message' => 'Ліміт запуску: не частіше 1 разу на годину. Наступний дозволений запуск: ' . $nextKyiv . ' (Київ).',
                ];
            }

            $windowHours = max(1, (int)($this->config['window_hours'] ?? 24));
            $cutoffTs = $nowTs - ($windowHours * 3600);
            $maxRuntime = max(15, (int)($this->config['max_runtime_sec'] ?? 180));
            $fetchDetails = array_key_exists('fetch_details', $options) && $options['fetch_details'] !== null
                ? (bool)$options['fetch_details']
                : (bool)($this->config['fetch_details'] ?? true);
            $maxDetails = isset($options['max_details']) && is_int($options['max_details'])
                ? max(0, $options['max_details'])
                : (int)($this->config['max_details_per_run'] ?? 180);

            /** @var array<string, array<string, mixed>> $sportsCfg */
            $sportsCfg = is_array($this->config['sports'] ?? null) ? $this->config['sports'] : [];
            if ($onlySport !== null) {
                if (!isset($sportsCfg[$onlySport])) {
                    return [
                        'ok' => false,
                        'status' => 'error',
                        'message' => 'Unknown sport: ' . $onlySport,
                    ];
                }
                $sportsCfg = [$onlySport => $sportsCfg[$onlySport]];
            }

            $this->logger->info('Scrape started', [
                'sports' => array_keys($sportsCfg),
                'window_hours' => $windowHours,
                'force' => $force,
                'fetch_details' => $fetchDetails,
                'max_details' => $maxDetails,
            ]);

            $detailsFetchedThisRun = 0; $detailAttemptsThisRun = 0;
            $sportsReport = [];
            $errors = [];
            $sourcesUsed = [];
            $budgetExhausted = false;

            $remainingSports = count($sportsCfg);
            foreach ($sportsCfg as $slug => $meta) {
                $sportId = (int)($meta['id'] ?? 0);
                $label = (string)($meta['label'] ?? $slug);
                $mobiPath = (string)($meta['mobi_path'] ?? '/');
                $existingActive = $this->store->readById($this->store->activePath($slug));

                $incomingById = [];
                $sportSources = [];
                $sportErrors = [];

                // Fetch today (0) and yesterday (-1) UTC feeds to cover the full rolling 24h window
                foreach ([0, -1] as $dayOffset) {
                    $feedName = sprintf('f_%d_%d_0_en_1', $sportId, $dayOffset);
                    $res = $this->http->fetchFeed($feedName, false);
                    if ($res['ok']) {
                        $sportSources[$res['source']] = true;
                        $sourcesUsed[$res['source']] = true;
                        $parsed = FeedParser::parseDailyFeed($res['body'], $slug, $res['source'], $displayTz, $nowTs);
                        foreach ($parsed as $row) {
                            $refTs = CsvStore::rowTimestamp($row);
                            if ($refTs >= $cutoffTs && $refTs <= ($nowTs + 3600)) {
                                $incomingById[$row['match_id']] = $row;
                            }
                        }
                    } else {
                        $sportErrors[] = $feedName . ':' . ($res['error'] ?? 'failed');
                        // Fallback to flashscore.mobi lightweight HTML if enabled
                        if (!empty($this->config['enable_mobi_fallback'])) {
                            $mobiBase = rtrim((string)($this->config['mobi_base_url'] ?? 'https://www.flashscore.mobi'), '/');
                            $mobiUrl = $mobiBase . '/' . ltrim($mobiPath, '/');
                            $mobiUrl .= (str_contains($mobiUrl, '?') ? '&' : '?') . 'd=' . $dayOffset . '&s=3';
                            $mRes = $this->http->fetchMobi($mobiUrl);
                            if ($mRes['ok']) {
                                $sportSources[$mRes['source']] = true;
                                $sourcesUsed[$mRes['source']] = true;
                                $dateYmd = gmdate('Y-m-d', $nowTs + ($dayOffset * 86400));
                                $parsed = FeedParser::parseMobiListHtml($mRes['body'], $slug, $dateYmd, $mRes['source'], $displayTz, $nowTs);
                                foreach ($parsed as $row) {
                                    $refTs = CsvStore::rowTimestamp($row);
                                    if ($refTs >= $cutoffTs && $refTs <= ($nowTs + 3600)) {
                                        $incomingById[$row['match_id']] = $row;
                                    }
                                }
                            } else {
                                $sportErrors[] = 'mobi_d' . $dayOffset . ':' . ($mRes['error'] ?? 'failed');
                            }
                        }
                    }
                }

                // Enrich newly discovered matches (or ones without details yet) with dc_1 + df_st_1 + df_sui_1
                $detailsFetchedSport = 0; $detailAttemptsSport = 0;
                if ($fetchDetails && !$budgetExhausted) {
                    // Prioritize newest matches first
                    $idsToEnrich = [];
                    foreach ($incomingById as $id => $row) {
                        $prev = $existingActive[$id] ?? null;
                        if ($prev !== null && ($prev['details_fetched'] ?? '0') === '1') {
                            $needs = $slug==='football' && ($row['status']??'')==='finished' && !FeedParser::hasFootballCorners($prev)
                                || $slug==='basketball' && in_array($row['status']??'',['finished','after_ot'],true) && !FeedParser::completeBasketballQuarters($prev);
                            $unavailable=in_array($row['status']??'',['finished','after_ot','after_penalties'],true)
                                && (!FeedParser::hasStructuredStats($prev)||!FeedParser::hasStructuredStats($prev,true)||!FeedParser::completePeriodBreakdown($prev));
                            if (!$needs&&!$unavailable) continue;
                        }
                        $idsToEnrich[] = $id;
                    }
                    usort($idsToEnrich, static function (string $a, string $b) use ($incomingById, $existingActive): int {
                        $retry = (int)(($existingActive[$a]["details_fetched"]??"0")==="1") <=> (int)(($existingActive[$b]["details_fetched"]??"0")==="1");
                        if ($retry !== 0) return $retry;
                        return strcmp((string)($incomingById[$b]['start_utc'] ?? ''), (string)($incomingById[$a]['start_utc'] ?? ''));
                    });

                    $sportCap = $maxDetails > 0 ? max(1, (int)ceil(max(0, $maxDetails - $detailAttemptsThisRun) / max(1, $remainingSports))) : 0;
                    foreach ($idsToEnrich as $id) {
                        if ($detailAttemptsSport >= $sportCap) {
                            break;
                        }
                        if ($detailAttemptsThisRun >= $maxDetails || (microtime(true) - $startedAt) >= ($maxRuntime - 10)) {
                            $budgetExhausted = true;
                            break;
                        }
                        // A failed/empty detail response still uses part of the existing request budget.
                        $detailAttemptsSport++;
                        $detailAttemptsThisRun++;
                        $enriched = $this->enrichMatch($incomingById[$id]);
                        $incomingById[$id] = $enriched;
                        if (($enriched['details_fetched'] ?? '0') === '1') {
                            $detailsFetchedSport++;
                            $detailsFetchedThisRun++;
                            $sourcesUsed[$enriched['source']] = true;
                        }
                    }
                }

                $mergeStats = [
                    'active_count' => count($existingActive),
                    'added_count' => 0,
                    'updated_count' => 0,
                    'archived_count' => 0,
                    'with_stats_count' => 0,
                    'archive_files_touched' => [],
                ];

                if (!$dryRun) {
                    $mergeStats = $this->store->mergeAndRotate(
                        $slug,
                        $existingActive,
                        array_values($incomingById),
                        $windowHours,
                        $nowTs
                    );
                }

                $csvPath = $this->store->activePath($slug);
                clearstatcache(true, $csvPath);
                $csvBytes = is_file($csvPath) ? (int)(@filesize($csvPath) ?: 0) : 0;
                $csvMtime = is_file($csvPath) ? (int)(@filemtime($csvPath) ?: $nowTs) : $nowTs;

                if ($sportErrors !== []) {
                    $errors = array_merge($errors, array_map(static fn(string $e): string => $slug . ':' . $e, $sportErrors));
                }

                $sportsReport[$slug] = [
                    'slug' => $slug,
                    'label' => $label,
                    'sport_id' => $sportId,
                    'file' => basename($csvPath),
                    'rows' => $mergeStats['active_count'],
                    'added' => $mergeStats['added_count'],
                    'updated' => $mergeStats['updated_count'],
                    'archived' => $mergeStats['archived_count'],
                    'with_stats' => $mergeStats['with_stats_count'],
                    'details_fetched_run' => $detailsFetchedSport,
                    'detail_attempts_run' => $detailAttemptsSport,
                    'market_coverage' => $mergeStats['market_coverage'] ?? [],
                    'bytes' => $csvBytes,
                    'updated_utc' => gmdate('Y-m-d H:i:s', $csvMtime),
                    'updated_kyiv' => (new DateTimeImmutable('@' . $csvMtime))->setTimezone($kyivTz)->format('Y-m-d H:i:s'),
                    'sources' => array_keys($sportSources),
                    'errors' => $sportErrors,
                ];

                $remainingSports = max(1, $remainingSports - 1);
                $this->logger->info('Sport updated', [
                    'sport' => $slug,
                    'rows' => $mergeStats['active_count'],
                    'added' => $mergeStats['added_count'],
                    'archived' => $mergeStats['archived_count'],
                    'details' => $detailsFetchedSport,
                    'with_stats' => $mergeStats['with_stats_count'],
                    'errors' => count($sportErrors),
                ]);
            }

            $finishedTs = (isset($options['now_ts']) && is_int($options['now_ts'])) ? $nowTs : time();
            $durationSec = round(microtime(true) - $startedAt, 2);
            $archiveSummary = $this->store->inspectArchive();

            $overallStatus = 'ok';
            if ($errors !== []) {
                $anySuccess = false;
                foreach ($sportsReport as $sr) {
                    if ($sr['sources'] !== []) {
                        $anySuccess = true;
                        break;
                    }
                }
                $overallStatus = $anySuccess ? 'partial' : 'error';
            }

            if (!$dryRun) {
                $this->guard->recordRun($finishedTs);
            }
            $nextAllowedTs = $finishedTs + (int)($this->config['min_interval_sec'] ?? 3300);

            $statusPayload = [
                'ok' => $overallStatus !== 'error',
                'status' => $overallStatus,
                'started_utc' => gmdate('Y-m-d H:i:s', $nowTs),
                'started_kyiv' => (new DateTimeImmutable('@' . $nowTs))->setTimezone($kyivTz)->format('Y-m-d H:i:s'),
                'finished_utc' => gmdate('Y-m-d H:i:s', $finishedTs),
                'finished_kyiv' => (new DateTimeImmutable('@' . $finishedTs))->setTimezone($kyivTz)->format('Y-m-d H:i:s'),
                'duration_sec' => $durationSec,
                'window_hours' => $windowHours,
                'min_interval_sec' => (int)($this->config['min_interval_sec'] ?? 3300),
                'next_allowed_utc' => gmdate('Y-m-d H:i:s', $nextAllowedTs),
                'next_allowed_kyiv' => (new DateTimeImmutable('@' . $nextAllowedTs))->setTimezone($kyivTz)->format('Y-m-d H:i:s'),
                'sources_used' => array_keys($sourcesUsed),
                'zenrows_configured' => $this->http->hasZenrows(),
                'zenrows_used' => $this->http->zenrowsRequests > 0,
                'budget_reached' => $budgetExhausted,
                'requests' => [
                    'direct' => $this->http->directRequests,
                    'direct_failures' => $this->http->directFailures,
                    'zenrows' => $this->http->zenrowsRequests,
                    'zenrows_failures' => $this->http->zenrowsFailures,
                    'mobi' => $this->http->mobiRequests,
                    'details_enriched' => $detailsFetchedThisRun,
                ],
                'errors' => $errors,
                'sports' => $sportsReport,
                'archive' => $archiveSummary,
            ];

            if (!$dryRun) {
                $this->writeStatusJson($statusPayload);
            }

            $this->logger->info('Scrape finished', [
                'status' => $overallStatus,
                'duration_sec' => $durationSec,
                'direct_req' => $this->http->directRequests,
                'zenrows_req' => $this->http->zenrowsRequests,
                'details' => $detailsFetchedThisRun,
                'errors' => count($errors),
            ]);

            return $statusPayload;
        } finally {
            $this->guard->releaseLock();
        }
    }

    /**
     * Enrich a match row with dc_1 (metadata/tabs), df_st_1 (statistics), and df_sui_1 (periods/venue/referees).
     *
     * @param array<string, string> $row
     * @return array<string, string>
     */
    private function enrichMatch(array $row): array
    {
        $id = $row['match_id'];
        $dcRes = $this->http->fetchFeed('dc_1_' . $id, false);
        if (!$dcRes['ok']) {
            return $row;
        }

        $dc = FeedParser::parseDcFeed($dcRes['body']);
        if ($dc['finish_utc'] !== '') {
            $row['finish_utc'] = $dc['finish_utc'];
        }
        if ($dc['match_note'] !== '') {
            $row['match_note'] = $dc['match_note'];
        }
        if ($dcRes['source'] === 'zenrows') {
            $row['source'] = 'zenrows';
        }

        $statsData = [];
        if ($dc['has_stats']) {
            $stRes = $this->http->fetchFeed('df_st_1_' . $id, true);
            if ($stRes['ok'] && $stRes['body'] !== '') {
                $statsData = FeedParser::parseStatsFeed($stRes['body']);
            }
        }

        $suiRes = $this->http->fetchFeed('df_sui_1_' . $id, true);
        if ($suiRes['ok'] && $suiRes['body'] !== '') {
            $sui = FeedParser::parseSummaryFeed($suiRes['body']);
            if ($sui['score_periods'] !== '') {
                $row['score_periods']=FeedParser::preferPeriodBreakdown($row,$sui['score_periods']);
            }
            if ($sui['venue'] !== '') {
                $row['venue'] = $sui['venue'];
            }
            if ($sui['referees'] !== []) {
                $statsData['_meta']['referees'] = $sui['referees'];
            }
            if ($sui['incidents_count'] > 0) {
                $statsData['_meta']['incidents_count'] = $sui['incidents_count'];
            }
        }

        if ($statsData !== []) {
            $encoded = json_encode($statsData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (is_string($encoded)) {
                $row['stats_json'] = $encoded;
            }
        }
        $row['details_fetched'] = '1';
        return $row;
    }

    /** @param array<string, mixed> $payload */
    private function writeStatusJson(array $payload): void
    {
        $path = rtrim((string)$this->config['output_dir'], '/\\') . '/status.json';
        $tmp = $path . '.tmp.' . getmypid();
        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (is_string($json)) {
            @file_put_contents($tmp, $json . "
", LOCK_EX);
            @rename($tmp, $path);
            @chmod($path, 0644);
        }
    }
}
