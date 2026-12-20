<?php
declare(strict_types=1);

namespace LivesportScraper;

use DateTimeImmutable;
use DateTimeZone;

final class FeedParser
{
    private const REC_SEP = '~';
    private const FIELD_SEP = '¬'; // ¬
    private const KV_SEP = '÷';    // ÷

    /** @var array<string, string> */
    private const STATUS_MAP = [
        '3'  => 'finished',
        '4'  => 'postponed',
        '5'  => 'cancelled',
        '6'  => 'abandoned',
        '7'  => 'interrupted',
        '8'  => 'retired',
        '9'  => 'walkover',
        '10' => 'after_ot',
        '11' => 'after_penalties',
        '36' => 'retired',
        '54' => 'awarded',
    ];

    /** @var list<string> */
    private const EXCLUDED_AC = ['4', '5', '6', '7'];

    /**
     * Parse raw x/feed/ payload into list of key-value associative records.
     *
     * @return list<array<string, string>>
     */
    public static function parseRecords(string $raw): array
    {
        $records = [];
        if ($raw === '') {
            return $records;
        }
        foreach (explode(self::REC_SEP, $raw) as $rec) {
            if ($rec === '') {
                continue;
            }
            $row = [];
            foreach (explode(self::FIELD_SEP, $rec) as $kv) {
                $pos = strpos($kv, self::KV_SEP);
                if ($pos === false) {
                    continue;
                }
                $k = substr($kv, 0, $pos);
                $v = substr($kv, $pos + strlen(self::KV_SEP));
                if ($k !== '') {
                    $row[$k] = $v;
                }
            }
            if ($row !== []) {
                $records[] = $row;
            }
        }
        return $records;
    }

    /**
     * Parse a daily sport list feed (f_<sport>_<day>_0_en_1) into normalized finished match rows.
     *
     * @return list<array<string, string>>
     */
    public static function parseDailyFeed(
        string $raw,
        string $sportSlug,
        string $source = 'direct',
        string $displayTz = 'Europe/Kyiv',
        ?int $nowTs = null
    ): array {
        $records = self::parseRecords($raw);
        $now = $nowTs ?? time();
        $scrapedUtc = gmdate('Y-m-d H:i:s', $now);
        $kyivTz = new DateTimeZone($displayTz);
        $utcTz = new DateTimeZone('UTC');

        $currentLeague = [];
        $matches = [];

        foreach ($records as $rec) {
            if (isset($rec['ZA'])) {
                $currentLeague = $rec;
            }
            if (!isset($rec['AA']) || $rec['AA'] === '') {
                continue;
            }
            // AB === '3' means finished / completed
            if (($rec['AB'] ?? '') !== '3') {
                continue;
            }
            $ac = (string)($rec['AC'] ?? '3');
            if (in_array($ac, self::EXCLUDED_AC, true)) {
                continue;
            }

            $homeScore = trim((string)($rec['AG'] ?? ''));
            $awayScore = trim((string)($rec['AH'] ?? ''));
            // Skip if no score AND not walkover/retired/awarded
            if ($homeScore === '' && $awayScore === '' && !in_array($ac, ['8', '9', '36', '54'], true)) {
                continue;
            }

            $startTs = isset($rec['AD']) && ctype_digit($rec['AD']) ? (int)$rec['AD'] : 0;
            $finishTs = isset($rec['AO']) && ctype_digit($rec['AO']) ? (int)$rec['AO'] : 0;
            if ($startTs <= 0) {
                continue;
            }

            $startDt = (new DateTimeImmutable('@' . $startTs))->setTimezone($utcTz);
            $startUtc = $startDt->format('Y-m-d H:i:s');
            $startKyiv = $startDt->setTimezone($kyivTz)->format('Y-m-d H:i:s');
            $finishUtc = $finishTs > 0 ? gmdate('Y-m-d H:i:s', $finishTs) : '';

            $tournamentFull = trim((string)($currentLeague['ZA'] ?? ''));
            $country = trim((string)($currentLeague['ZY'] ?? ''));
            $tournament = $tournamentFull;
            if (str_contains($tournamentFull, ':')) {
                [$prefix, $rest] = explode(':', $tournamentFull, 2);
                if ($country === '') {
                    $country = trim($prefix);
                }
                $tournament = trim($rest);
            }

            $periods = self::extractListPeriods($rec, $sportSlug);
            $winner = self::computeWinner($homeScore, $awayScore);

            $matches[] = [
                'match_id'        => trim($rec['AA']),
                'sport'           => $sportSlug,
                'start_utc'       => $startUtc,
                'start_kyiv'      => $startKyiv,
                'finish_utc'      => $finishUtc,
                'scraped_utc'     => $scrapedUtc,
                'country'         => $country,
                'tournament'      => $tournament,
                'round'           => trim((string)($rec['ER'] ?? '')),
                'home_team'       => trim((string)($rec['AE'] ?? '')),
                'away_team'       => trim((string)($rec['AF'] ?? '')),
                'status'          => self::STATUS_MAP[$ac] ?? 'finished',
                'status_code'     => $ac,
                'home_score'      => $homeScore,
                'away_score'      => $awayScore,
                'reg_home_score'  => trim((string)($rec['AT'] ?? '')),
                'reg_away_score'  => trim((string)($rec['AU'] ?? '')),
                'winner'          => $winner,
                'score_periods'   => $periods,
                'venue'           => '',
                'match_note'      => '',
                'details_fetched' => '0',
                'source'          => $source,
                'stats_json'      => '{}',
            ];
        }

        return $matches;
    }

    /**
     * Parse dc_1_<match_id> metadata feed.
     *
     * @return array{tabs: list<string>, finish_utc: string, match_note: string, has_stats: bool}
     */
    public static function parseDcFeed(string $raw): array
    {
        $recs = self::parseRecords($raw);
        $tabs = [];
        $finishUtc = '';
        $note = '';
        foreach ($recs as $r) {
            if (isset($r['DX']) && $r['DX'] !== '') {
                $tabs = array_values(array_filter(array_map('trim', explode(',', $r['DX']))));
            }
            if (isset($r['DD']) && ctype_digit($r['DD']) && (int)$r['DD'] > 0) {
                $finishUtc = gmdate('Y-m-d H:i:s', (int)$r['DD']);
            }
            if (isset($r['DM']) && trim($r['DM']) !== '') {
                $note = trim($r['DM']);
            }
        }
        return [
            'tabs' => $tabs,
            'finish_utc' => $finishUtc,
            'match_note' => $note,
            'has_stats' => in_array('ST', $tabs, true),
        ];
    }

    /**
     * Parse df_st_1_<match_id> statistics feed into structured nested array:
     * [period => [stat_name => [home_val, away_val]]]
     *
     * @return array<string, array<string, array{0: string, 1: string}>>
     */
    public static function parseStatsFeed(string $raw): array
    {
        $recs = self::parseRecords($raw);
        $stats = [];
        $currentPeriod = 'Match';
        foreach ($recs as $r) {
            if (isset($r['SE']) && trim($r['SE']) !== '') {
                $currentPeriod = trim($r['SE']);
            }
            if (isset($r['SG']) && trim($r['SG']) !== '') {
                $name = trim($r['SG']);
                $home = trim((string)($r['SH'] ?? ''));
                $away = trim((string)($r['SI'] ?? ''));
                if ($home !== '' || $away !== '') {
                    $stats[$currentPeriod][$name] = [$home, $away];
                }
            }
        }
        return $stats;
    }

    /**
     * Parse df_sui_1_<match_id> summary feed: period breakdown, venue/city/attendance, referees, incidents count.
     *
     * @return array{score_periods: string, venue: string, referees: list<string>, incidents_count: int}
     */
    public static function parseSummaryFeed(string $raw): array
    {
        $periods = [];
        $venue = '';
        $town = '';
        $att = '';
        $referees = [];
        $incidents = 0;

        foreach (explode(self::REC_SEP, $raw) as $rec) {
            if ($rec === '') {
                continue;
            }
            $fields = explode(self::FIELD_SEP, $rec);
            $kvMap = [];
            $mitPairs = [];
            $lastMit = null;

            foreach ($fields as $f) {
                $pos = strpos($f, self::KV_SEP);
                if ($pos === false) {
                    continue;
                }
                $k = substr($f, 0, $pos);
                $v = substr($f, $pos + strlen(self::KV_SEP));
                $kvMap[$k] = $v;

                if ($k === 'MIT') {
                    $lastMit = $v;
                } elseif ($k === 'MIV' && $lastMit !== null) {
                    $mitPairs[] = [$lastMit, trim($v)];
                    $lastMit = null;
                }
            }

            if (isset($kvMap['AC'], $kvMap['IG'], $kvMap['IH']) && trim($kvMap['AC']) !== '') {
                $label = trim($kvMap['AC']);
                $periods[] = $label . ':' . trim($kvMap['IG']) . '-' . trim($kvMap['IH']);
            }
            if (isset($kvMap['III']) && $kvMap['III'] !== '') {
                $incidents++;
            }
            foreach ($mitPairs as [$code, $val]) {
                if ($val === '') {
                    continue;
                }
                if ($code === 'VEN') {
                    $venue = $val;
                } elseif ($code === 'TWN') {
                    $town = $val;
                } elseif ($code === 'ATT') {
                    $att = $val;
                } elseif ($code === 'REF') {
                    $referees[] = $val;
                }
            }
        }

        $venueParts = [];
        if ($venue !== '') {
            $venueParts[] = $venue;
        }
        if ($town !== '' && ($venue === '' || stripos($venue, $town) === false)) {
            $venueParts[] = $town;
        }
        $venueStr = implode(', ', $venueParts);
        if ($att !== '') {
            $venueStr = ($venueStr !== '' ? $venueStr . ' ' : '') . '(Att: ' . $att . ')';
        }

        return [
            'score_periods' => implode(';', $periods),
            'venue' => $venueStr,
            'referees' => array_values(array_unique($referees)),
            'incidents_count' => $incidents,
        ];
    }

    /**
     * Fallback parser for lightweight https://www.flashscore.mobi/ finished matches page (?d=0&s=3 or ?d=-1&s=3).
     *
     * @return list<array<string, string>>
     */
    public static function parseMobiListHtml(
        string $html,
        string $sportSlug,
        string $dateUtcYmd,
        string $source = 'mobi',
        string $displayTz = 'Europe/Kyiv',
        ?int $nowTs = null
    ): array {
        $matches = [];
        if ($html === '') {
            return $matches;
        }
        $now = $nowTs ?? time();
        $scrapedUtc = gmdate('Y-m-d H:i:s', $now);
        $kyivTz = new DateTimeZone($displayTz);
        $utcTz = new DateTimeZone('UTC');

        // Split by league headers <h4>...</h4>
        $chunks = preg_split('/<h4[^>]*>(.*?)<\/h4>/is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (!is_array($chunks)) {
            return $matches;
        }

        for ($i = 1; $i < count($chunks); $i += 2) {
            $leagueRaw = trim(html_entity_decode(strip_tags($chunks[$i]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $block = $chunks[$i + 1] ?? '';

            $country = '';
            $tournament = $leagueRaw;
            if (str_contains($leagueRaw, ':')) {
                [$c, $t] = explode(':', $leagueRaw, 2);
                $country = trim($c);
                $tournament = trim($t);
            }

            // Typical mobi line: <span>HH:MM</span> Home - Away <a href="/match/ID/?s=3" class="fin">2:1</a>
            if (!preg_match_all('/<span[^>]*>([^<]*)<\/span>\s*([^<]+?)\s*<a[^>]+href="\/match\/([A-Za-z0-9]+)\/[^"]*"[^>]*class="[^"]*fin[^"]*"[^>]*>(.*?)<\/a>/is', $block, $m, PREG_SET_ORDER)) {
                continue;
            }
            foreach ($m as $row) {
                $timeStr = trim(strip_tags($row[1]));
                $teamsRaw = trim(html_entity_decode($row[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $matchId = trim($row[3]);
                $scoreRaw = trim(html_entity_decode(strip_tags($row[4]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

                $teams = preg_split('/\s+-\s+/', $teamsRaw, 2);
                if (!is_array($teams) || count($teams) < 2) {
                    continue;
                }
                $homeTeam = trim($teams[0]);
                $awayTeam = trim($teams[1]);

                $homeScore = '';
                $awayScore = '';
                if (preg_match('/(\d+)\s*[:\-]\s*(\d+)/', $scoreRaw, $sm)) {
                    $homeScore = $sm[1];
                    $awayScore = $sm[2];
                }

                $hhmm = preg_match('/^\d{2}:\d{2}$/', $timeStr) ? $timeStr : '12:00';
                $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $dateUtcYmd . ' ' . $hhmm . ':00', $utcTz);
                if ($dt === false) {
                    $dt = (new DateTimeImmutable('@' . $now))->setTimezone($utcTz);
                }

                $matches[] = [
                    'match_id'        => $matchId,
                    'sport'           => $sportSlug,
                    'start_utc'       => $dt->format('Y-m-d H:i:s'),
                    'start_kyiv'      => $dt->setTimezone($kyivTz)->format('Y-m-d H:i:s'),
                    'finish_utc'      => '',
                    'scraped_utc'     => $scrapedUtc,
                    'country'         => $country,
                    'tournament'      => $tournament,
                    'round'           => '',
                    'home_team'       => $homeTeam,
                    'away_team'       => $awayTeam,
                    'status'          => 'finished',
                    'status_code'     => '3',
                    'home_score'      => $homeScore,
                    'away_score'      => $awayScore,
                    'reg_home_score'  => $homeScore,
                    'reg_away_score'  => $awayScore,
                    'winner'          => self::computeWinner($homeScore, $awayScore),
                    'score_periods'   => '',
                    'venue'           => '',
                    'match_note'      => '',
                    'details_fetched' => '0',
                    'source'          => $source,
                    'stats_json'      => '{}',
                ];
            }
        }

        return $matches;
    }

    /** @param array<string, string> $rec */
    /** Validate the exact regulation periods; do not infer quarters from the final. */
    public static function completeBasketballQuarters(array $row): bool
    {
        $quarters=[];
        foreach (explode(';',(string)($row['score_periods']??'')) as $part) {
            if (!preg_match('/^(?:Q([1-4])|([1-4])(?:st|nd|rd|th) Quarter):([0-9]{1,3})-([0-9]{1,3})$/iD',trim($part),$m)) continue;
            $q=(int)($m[1]!==''?$m[1]:$m[2]);$p=[(int)$m[3],(int)$m[4]];
            if (isset($quarters[$q])&&$quarters[$q]!==$p) return false;
            $quarters[$q]=$p;
        }
        if (count($quarters)!==4) return false;
        $reg=[];
        foreach (['home','away'] as $side) {
            $v=(string)($row['reg_'.$side.'_score']??'');
            if ($v===''&&($row['status']??'')==='finished') $v=(string)($row[$side.'_score']??'');
            if (!ctype_digit($v)) return false;
            $reg[]=(int)$v;
        }
        return [array_sum(array_column($quarters,0)),array_sum(array_column($quarters,1))]===$reg;
    }

    /** Metadata alone does not mean the provider supplied a match statistic. */
    public static function hasStructuredStats(array $row, bool $periodOnly = false): bool
    {
        $s=json_decode((string)($row['stats_json']??''),true);
        if (!is_array($s)) return false;
        foreach ($s as $period=>$stats) {
            if ($period==='_meta'||($periodOnly&&in_array(strtolower(trim((string)$period)),['match','all','full match','full time'],true))||!is_array($stats)) continue;
            foreach ($stats as $pair) if (self::completeStatPair($pair)) return true;
        }
        return false;
    }

    public static function completeStatPair(mixed $p): bool
    {
        if (!is_array($p)||!array_is_list($p)||count($p)!==2) return false;
        foreach ($p as $value) {
            if (!is_scalar($value)||in_array(strtolower(trim((string)$value)),['','-','–','—','n/a','null'],true)) return false;
        }
        return true;
    }

    public static function hasFootballCorners(array $row): bool
    {
        $s=json_decode((string)($row['stats_json']??''),true);
        $p=$s['Match']['Corner kicks']??null;
        return is_array($p)&&array_is_list($p)&&count($p)===2
            && preg_match('/^\d{1,2}$/D',(string)$p[0])===1&&preg_match('/^\d{1,2}$/D',(string)$p[1])===1
            && (int)$p[0]+(int)$p[1]<=40;
    }

    /** Keep period numbering fixed and replace partial splits only with better evidence. */
    public static function preferPeriodBreakdown(array $row, string $proposal): string
    {
        $current=trim((string)($row['score_periods']??''));
        if (trim($proposal)==='') return $current;
        $candidate=array_replace($row,['score_periods'=>$proposal]);
        if (self::completePeriodBreakdown($row)) return $current;
        if (self::completePeriodBreakdown($candidate)) return $proposal;
        $oldPairs=self::regulationPeriodPairs($row);
        $newPairs=self::regulationPeriodPairs($candidate);
        if ($current==='') return $proposal;
        if (count($newPairs)<=count($oldPairs)) return $current;
        foreach ($oldPairs as $index=>$score)
            if (($newPairs[$index]??null)!==$score) return $current;
        return $proposal;
    }

    public static function completePeriodBreakdown(array $row): bool
    {
        $sport=$row['sport']??'';
        if ($sport==='basketball') return self::completeBasketballQuarters($row);
        $p=self::regulationPeriodPairs($row);
        $target=[];
        foreach (['home','away'] as $side) {
            $v=(string)($row['reg_'.$side.'_score']??'');
            if ($v===''&&($row['status']??'')==='finished') $v=(string)($row[$side.'_score']??'');
            if (!ctype_digit($v)) return false;
            $target[]=(int)$v;
        }
        if (in_array($sport,['tennis','volleyball'],true)) {
            $len=array_sum($target);
            if ($len<1||$len>5||array_keys($p)!==range(1,$len)) return false;
            $wins=[0,0];
            foreach ($p as [$h,$a]) {
                if ($h===$a) return false;
                ++$wins[$h>$a?0:1];
            }
            return $wins===$target;
        }
        $expected=match ($sport) {'football','handball'=>2,'ice_hockey'=>3,default=>0};
        return $expected>0&&array_keys($p)===range(1,$expected)
            && [array_sum(array_column($p,0)),array_sum(array_column($p,1))]===$target;
    }

    private static function regulationPeriodPairs(array $row): array
    {
        $kind=match($row['sport']??'') {'football','handball'=>['H','Half',2],
            'ice_hockey'=>['P','Period',3], 'basketball'=>['Q','Quarter',4],
            'tennis','volleyball'=>['S','Set',5], default=>null};
        if ($kind===null) return [];
        [$prefix,$word,$max]=$kind;
        $re='/^(?:'.$prefix.'([1-5])|([1-5])(?:st|nd|rd|th) '.$word.'|'.$word.' ([1-5])):(\d{1,3})-(\d{1,3})$/iD';
        $pairs=[];
        foreach (explode(';',(string)($row['score_periods']??'')) as $part) {
            if (!preg_match($re,trim($part),$m)) continue;
            $index=(int)($m[1]?:($m[2]?:$m[3]));$pair=[(int)$m[4],(int)$m[5]];
            if ($index>$max||isset($pairs[$index])&&$pairs[$index]!==$pair) return [];
            $pairs[$index]=$pair;
        }
        ksort($pairs);
        return $pairs;
    }

    private static function extractListPeriods(array $rec, string $sportSlug): string
    {
        $pairs = [
            ['BA', 'BB'],
            ['BC', 'BD'],
            ['BE', 'BF'],
            ['BG', 'BH'],
            ['BI', 'BJ'],
            ['BK', 'BL'],
        ];
        $prefix = match ($sportSlug) {
            'basketball' => 'Q',
            'tennis', 'volleyball' => 'S',
            'ice_hockey' => 'P',
            default => 'H',
        };
        $out = [];
        $idx = 1;
        foreach ($pairs as $slot => [$hk, $ak]) {
            if ($sportSlug === 'basketball') $idx = $slot + 1;
            if (isset($rec[$hk], $rec[$ak]) && $rec[$hk] !== '' && $rec[$ak] !== '') {
                $label = ($sportSlug === 'basketball' && $idx === 5) ? 'OT' : ($prefix . $idx);
                $out[] = $label . ':' . trim($rec[$hk]) . '-' . trim($rec[$ak]);
                $idx++;
            }
        }
        return implode(';', $out);
    }

    public static function computeWinner(string $homeScore, string $awayScore): string
    {
        if (!is_numeric($homeScore) || !is_numeric($awayScore)) {
            return '';
        }
        $h = (float)$homeScore;
        $a = (float)$awayScore;
        if ($h > $a) {
            return 'home';
        }
        if ($a > $h) {
            return 'away';
        }
        return 'draw';
    }
}
