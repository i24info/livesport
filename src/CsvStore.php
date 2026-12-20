<?php
declare(strict_types=1);

namespace LivesportScraper;

final class CsvStore
{
    /** @var list<string> */
    public const COLUMNS = [
        'match_id',
        'sport',
        'start_utc',
        'start_kyiv',
        'finish_utc',
        'scraped_utc',
        'country',
        'tournament',
        'round',
        'home_team',
        'away_team',
        'status',
        'status_code',
        'home_score',
        'away_score',
        'reg_home_score',
        'reg_away_score',
        'winner',
        'score_periods',
        'venue',
        'match_note',
        'details_fetched',
        'source',
        'stats_json',
    ];

    private string $outputDir;
    private string $archiveDir;

    public function __construct(string $outputDir, string $archiveDir)
    {
        $this->outputDir = rtrim($outputDir, '/\\');
        $this->archiveDir = rtrim($archiveDir, '/\\');
    }

    public function activePath(string $sportSlug): string
    {
        return $this->outputDir . '/' . $sportSlug . '.csv';
    }

    public function archivePath(string $sportSlug, string $ym): string
    {
        return $this->archiveDir . '/' . $sportSlug . '_' . $ym . '.csv';
    }

    /**
     * Read CSV into associative map keyed by match_id.
     *
     * @return array<string, array<string, string>>
     */
    public function readById(string $filePath): array
    {
        $rows = [];
        if (!is_file($filePath) || !is_readable($filePath)) {
            return $rows;
        }
        $fh = @fopen($filePath, 'rb');
        if ($fh === false) {
            return $rows;
        }
        $header = fgetcsv($fh, 0, ',', '"', '');
        if (!is_array($header) || $header === []) {
            fclose($fh);
            return $rows;
        }
        // Strip UTF-8 BOM if present
        $header[0] = ltrim((string)$header[0], "ï»¿");

        while (($line = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            if ($line === [null] || $line === []) {
                continue;
            }
            $assoc = [];
            foreach ($header as $idx => $col) {
                $assoc[$col] = isset($line[$idx]) ? (string)$line[$idx] : '';
            }
            $id = trim($assoc['match_id'] ?? '');
            if ($id === '') {
                continue;
            }
            $normalized = [];
            foreach (self::COLUMNS as $col) {
                $normalized[$col] = $assoc[$col] ?? '';
            }
            $rows[$id] = $normalized;
        }
        fclose($fh);
        return $rows;
    }

    /**
     * Atomically write rows (sorted newest start_utc first) to CSV with standard header.
     *
     * @param array<string, array<string, string>> $rowsById
     */
    public function writeAtomic(string $filePath, array $rowsById): void
    {
        $dir = dirname($filePath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $list = array_values($rowsById);
        usort($list, static function (array $a, array $b): int {
            $cmp = strcmp((string)($b['start_utc'] ?? ''), (string)($a['start_utc'] ?? ''));
            if ($cmp !== 0) {
                return $cmp;
            }
            return strcmp((string)($a['match_id'] ?? ''), (string)($b['match_id'] ?? ''));
        });

        $tmp = $filePath . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));
        $fh = @fopen($tmp, 'wb');
        if ($fh === false) {
            throw new \RuntimeException('Cannot open temp CSV file for writing: ' . $tmp);
        }
        fputcsv($fh, self::COLUMNS, ',', '"', '');
        foreach ($list as $row) {
            $ordered = [];
            foreach (self::COLUMNS as $col) {
                $ordered[] = (string)($row[$col] ?? '');
            }
            fputcsv($fh, $ordered, ',', '"', '');
        }
        fflush($fh);
        fclose($fh);

        if (!@rename($tmp, $filePath)) {
            @unlink($tmp);
            throw new \RuntimeException('Cannot atomically rename CSV file: ' . $filePath);
        }
        @chmod($filePath, 0644);
    }

    /**
     * Merge newly scraped rows with existing active rows, keep rows within [now - windowHours, now]
     * in <sport>.csv, and move expired rows (> windowHours old) into Arhiv/<sport>_YYYY-MM.csv.
     *
     * @param array<string, array<string, string>> $existingActive
     * @param list<array<string, string>> $incoming
     * @return array{active_count: int, added_count: int, updated_count: int, archived_count: int, with_stats_count: int, archive_files_touched: list<string>}
     */
    public function mergeAndRotate(
        string $sportSlug,
        array $existingActive,
        array $incoming,
        int $windowHours = 24,
        ?int $nowTs = null
    ): array {
        $now = $nowTs ?? time();
        $cutoffTs = $now - ($windowHours * 3600);

        $merged = $existingActive;
        $added = 0;
        $updated = 0;

        foreach ($incoming as $row) {
            $id = $row['match_id'] ?? '';
            if ($id === '') {
                continue;
            }
            if (!isset($merged[$id])) {
                $merged[$id] = $row;
                $added++;
            } else {
                // Preserve already-fetched details if incoming row didn't re-fetch them
                $prev = $merged[$id];
                $incomingHasDetails = ($row['details_fetched'] ?? '0') === '1';
                $row = self::preserveMarketFields($row,$prev);
                if (self::sameSnapshot($row,$prev) && ($prev['details_fetched'] ?? '0') === '1' && !$incomingHasDetails) {
                    $row['details_fetched'] = '1';
                    if (($row['stats_json'] ?? '{}') === '{}' && ($prev['stats_json'] ?? '{}') !== '{}') {
                        $row['stats_json'] = $prev['stats_json'];
                    }
                    if (($row['venue'] ?? '') === '' && ($prev['venue'] ?? '') !== '') {
                        $row['venue'] = $prev['venue'];
                    }
                    if (($row['match_note'] ?? '') === '' && ($prev['match_note'] ?? '') !== '') {
                        $row['match_note'] = $prev['match_note'];
                    }
                    if (($row['score_periods'] ?? '') === '' && ($prev['score_periods'] ?? '') !== '') {
                        $row['score_periods'] = $prev['score_periods'];
                    }
                    if (($row['finish_utc'] ?? '') === '' && ($prev['finish_utc'] ?? '') !== '') {
                        $row['finish_utc'] = $prev['finish_utc'];
                    }
                }
                $merged[$id] = $row;
                $updated++;
            }
        }

        $active = [];
        /** @var array<string, array<string, array<string, string>>> $toArchiveByMonth */
        $toArchiveByMonth = [];

        foreach ($merged as $id => $row) {
            $refTs = self::rowTimestamp($row);
            if ($refTs > 0 && $refTs < $cutoffTs) {
                $ym = gmdate('Y-m', $refTs);
                $toArchiveByMonth[$ym][$id] = $row;
            } else {
                $active[$id] = $row;
            }
        }

        // Write expired rows into Arhiv/<sport>_YYYY-MM.csv first (so data is never lost on crash)
        $archivedCount = 0;
        $archiveFilesTouched = [];
        foreach ($toArchiveByMonth as $ym => $expiredRows) {
            $archPath = $this->archivePath($sportSlug, $ym);
            $existingArch = $this->readById($archPath);
            foreach ($expiredRows as $id => $row) {
                if (!isset($existingArch[$id]) || (($existingArch[$id]['details_fetched'] ?? '0') !== '1' && ($row['details_fetched'] ?? '0') === '1')) {
                    $existingArch[$id] = $row;
                } else {
                    $existingArch[$id] = self::preserveMarketFields($existingArch[$id],$row);
                }
                $archivedCount++;
            }
            $this->writeAtomic($archPath, $existingArch);
            $archiveFilesTouched[] = basename($archPath);
        }

        // Always update the active CSV atomically (even if 0 matches, header is present and mtime updates)
        $this->writeAtomic($this->activePath($sportSlug), $active);

        $withStats = 0;
        $coverage=['finished'=>0,'with_stats'=>0,'with_period_stats'=>0,'with_period_scores'=>0,'corners'=>0,'quarters'=>0];
        foreach ($active as $row) {
            if (in_array($row['status']??'',['finished','after_ot','after_penalties'],true)) {
                $coverage['finished']++;
                if (FeedParser::hasStructuredStats($row)) $coverage['with_stats']++;
                if (FeedParser::hasStructuredStats($row,true)) $coverage['with_period_stats']++;
                if (FeedParser::completePeriodBreakdown($row)) $coverage['with_period_scores']++;
                if ($sportSlug==='football'&&FeedParser::hasFootballCorners($row)) $coverage['corners']++;
                if ($sportSlug==='basketball'&&FeedParser::completeBasketballQuarters($row)) $coverage['quarters']++;
            }
            $sj = trim((string)($row['stats_json'] ?? ''));
            if ($sj !== '' && $sj !== '{}' && $sj !== '[]') {
                $withStats++;
            }
        }

        return [
            'active_count' => count($active),
            'added_count' => $added,
            'updated_count' => $updated,
            'archived_count' => $archivedCount,
            'with_stats_count' => $withStats,
            'market_coverage' => $coverage,
            'archive_files_touched' => $archiveFilesTouched,
        ];
    }

    /** @param array<string, string> $row */
    /** Preserve only compatible market fields for the same final and ordered fixture. */
    private static function preserveMarketFields(array $row, array $prev): array
    {
        if (!self::sameSnapshot($row,$prev)) return $row;
        $row['score_periods']=FeedParser::preferPeriodBreakdown($row,(string)($prev['score_periods']??''));
        if (($row['sport']??'')==='football' && !FeedParser::hasFootballCorners($row) && FeedParser::hasFootballCorners($prev)) {
            $old=json_decode((string)$prev['stats_json'],true);
            $cur=json_decode((string)($row['stats_json']??''),true);
            if (!is_array($cur)) $cur=[];
            if (!is_array($cur['Match']??null)) $cur['Match']=[];
            $cur['Match']['Corner kicks']=$old['Match']['Corner kicks'];
            $row['stats_json']=json_encode($cur,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            if (($prev['details_fetched']??'0')==='1') $row['details_fetched']='1';
        }
        if (in_array($row['status']??'',['finished','after_ot','after_penalties'],true)) {
            $earlier=json_decode((string)($prev['stats_json']??''),true);
            $current=json_decode((string)($row['stats_json']??''),true);
            if (!is_array($current)) $current=[];
            $changed=false;
            foreach (is_array($earlier)?$earlier:[] as $period=>$stats) {
                if ($period==='_meta'||!is_array($stats)) continue;
                foreach ($stats as $name=>$pair) {
                    if (!FeedParser::completeStatPair($pair)) continue;
                    $known=is_array($current[$period]??null)?($current[$period][$name]??null):null;
                    if (FeedParser::completeStatPair($known)) continue;
                    if (!is_array($current[$period]??null)) $current[$period]=[];
                    $current[$period][$name]=$pair;$changed=true;
                }
            }
            if ($changed) {
                $row['stats_json']=json_encode($current,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
                if (($prev['details_fetched']??'0')==='1') $row['details_fetched']='1';
            }
        }
        return $row;
    }

    private static function sameSnapshot(array $row, array $prev): bool
    {
        foreach (['match_id','sport','start_utc','home_team','away_team','status','home_score','away_score'] as $key) {
            $value=$row[$key]??null;
            if (!is_scalar($value)||trim((string)$value)===''||$value!==($prev[$key]??null)) return false;
        }
        foreach (['reg_home_score','reg_away_score'] as $key)
            if (($row[$key]??null)!==($prev[$key]??null)) return false;
        return true;
    }

    public static function rowTimestamp(array $row): int
    {
        $finish = trim((string)($row['finish_utc'] ?? ''));
        if ($finish !== '') {
            $ts = strtotime($finish . ' UTC');
            if ($ts !== false && $ts > 0) {
                return $ts;
            }
        }
        $start = trim((string)($row['start_utc'] ?? ''));
        if ($start !== '') {
            $ts = strtotime($start . ' UTC');
            if ($ts !== false && $ts > 0) {
                return $ts;
            }
        }
        return 0;
    }

    /**
     * Inspect Arhiv/ directory for status.json & admin monitoring.
     *
     * @return array{dir: string, file_count: int, total_rows: int, total_bytes: int, files: list<array{name: string, rows: int, bytes: int, mtime_utc: string}>}
     */
    public function inspectArchive(): array
    {
        $files = [];
        $totalRows = 0;
        $totalBytes = 0;

        if (is_dir($this->archiveDir)) {
            $items = @scandir($this->archiveDir);
            if (is_array($items)) {
                sort($items);
                foreach ($items as $name) {
                    if (!str_ends_with($name, '.csv')) {
                        continue;
                    }
                    $full = $this->archiveDir . '/' . $name;
                    if (!is_file($full)) {
                        continue;
                    }
                    $bytes = (int)(@filesize($full) ?: 0);
                    $mtime = (int)(@filemtime($full) ?: 0);
                    $rows = self::countCsvDataRows($full);
                    $totalRows += $rows;
                    $totalBytes += $bytes;
                    $files[] = [
                        'name' => $name,
                        'rows' => $rows,
                        'bytes' => $bytes,
                        'mtime_utc' => $mtime > 0 ? gmdate('Y-m-d H:i:s', $mtime) : '',
                    ];
                }
            }
        }

        return [
            'dir' => $this->archiveDir,
            'file_count' => count($files),
            'total_rows' => $totalRows,
            'total_bytes' => $totalBytes,
            'files' => $files,
        ];
    }

    public static function countCsvDataRows(string $filePath): int
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            return 0;
        }
        $fh = @fopen($filePath, 'rb');
        if ($fh === false) {
            return 0;
        }
        $header = fgetcsv($fh, 0, ',', '"', '');
        if (!is_array($header)) {
            fclose($fh);
            return 0;
        }
        $cnt = 0;
        while (($row = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            if ($row !== [null] && $row !== []) {
                $cnt++;
            }
        }
        fclose($fh);
        return $cnt;
    }
}
