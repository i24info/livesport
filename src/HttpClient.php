<?php
declare(strict_types=1);

namespace LivesportScraper;

interface HttpTransportInterface
{
    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string, error: ?string}
     */
    public function get(string $url, array $headers = [], int $timeoutSec = 20, int $connectTimeoutSec = 10): array;
}

final class NativeHttpTransport implements HttpTransportInterface
{
    public function get(string $url, array $headers = [], int $timeoutSec = 20, int $connectTimeoutSec = 10): array
    {
        if (function_exists('curl_init')) {
            return $this->getCurl($url, $headers, $timeoutSec, $connectTimeoutSec);
        }
        return $this->getStream($url, $headers, $timeoutSec);
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string, error: ?string}
     */
    private function getCurl(string $url, array $headers, int $timeoutSec, int $connectTimeoutSec): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return ['status' => 0, 'body' => '', 'error' => 'curl_init_failed'];
        }
        $hdrLines = [];
        foreach ($headers as $k => $v) {
            $hdrLines[] = $k . ': ' . $v;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 4,
            CURLOPT_TIMEOUT => $timeoutSec,
            CURLOPT_CONNECTTIMEOUT => $connectTimeoutSec,
            CURLOPT_ENCODING => '',
            CURLOPT_HTTPHEADER => $hdrLines,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = $body === false ? curl_error($ch) : null;
        curl_close($ch);
        return [
            'status' => $status,
            'body' => is_string($body) ? $body : '',
            'error' => $err !== '' ? $err : null,
        ];
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string, error: ?string}
     */
    private function getStream(string $url, array $headers, int $timeoutSec): array
    {
        $hdrLines = [];
        foreach ($headers as $k => $v) {
            $hdrLines[] = $k . ': ' . $v;
        }
        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => implode("
", $hdrLines),
                'timeout' => $timeoutSec,
                'ignore_errors' => true,
                'follow_location' => 1,
                'max_redirects' => 4,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);
        $errMsg = null;
        set_error_handler(static function (int $severity, string $msg) use (&$errMsg): bool {
            $errMsg = $msg;
            return true;
        });
        $body = file_get_contents($url, false, $ctx);
        restore_error_handler();

        $status = 0;
        if (isset($http_response_header) && is_array($http_response_header)) {
            foreach ($http_response_header as $line) {
                if (preg_match('/^HTTP\/\S+\s+(\d{3})/i', $line, $m)) {
                    $status = (int)$m[1];
                }
            }
        }
        if ($body === false) {
            return ['status' => $status, 'body' => '', 'error' => $errMsg ?? 'stream_failed'];
        }
        return ['status' => $status, 'body' => $body, 'error' => null];
    }
}

final class HttpClient
{
    private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    private HttpTransportInterface $transport;
    /** @var list<string> */
    private array $feedHosts;
    private string $feedSign;
    private string $zenrowsApiKey;
    private string $zenrowsEndpoint;
    private int $timeoutSec;
    private int $connectTimeoutSec;
    private int $delayMinMs;
    private int $delayMaxMs;
    private bool $requestMade = false;

    public int $directRequests = 0;
    public int $directFailures = 0;
    public int $zenrowsRequests = 0;
    public int $zenrowsFailures = 0;
    public int $mobiRequests = 0;
    public bool $directBlocked = false;

    /** @param array<string, mixed> $config */
    public function __construct(array $config, ?HttpTransportInterface $transport = null)
    {
        $this->transport = $transport ?? new NativeHttpTransport();
        $hosts = $config['feed_hosts'] ?? ['https://500.flashscore.ninja', 'https://global.flashscore.ninja'];
        $this->feedHosts = array_values(array_map(static fn($h): string => rtrim((string)$h, '/'), is_array($hosts) ? $hosts : []));
        $this->feedSign = (string)($config['feed_sign'] ?? 'SW9D1eZo');
        $this->zenrowsApiKey = trim((string)($config['zenrows_api_key'] ?? ''));
        $this->zenrowsEndpoint = (string)($config['zenrows_endpoint'] ?? 'https://api.zenrows.com/v1/');
        $this->timeoutSec = (int)($config['http_timeout_sec'] ?? 20);
        $this->connectTimeoutSec = (int)($config['http_connect_timeout_sec'] ?? 10);
        $this->delayMinMs = max(0, (int)($config['delay_min_ms'] ?? 220));
        $this->delayMaxMs = max($this->delayMinMs, (int)($config['delay_max_ms'] ?? 520));
    }

    public function hasZenrows(): bool
    {
        return $this->zenrowsApiKey !== '';
    }

    /**
     * Fetch a Livesport/Flashscore x/feed/ endpoint.
     * Primary: direct session across configured hosts.
     * Fallback: ZenRows proxy (only if direct session cannot retrieve data).
     *
     * @return array{ok: bool, body: string, source: string, status: int, error: ?string}
     */
    public function fetchFeed(string $feedName, bool $allowEmpty200 = false): array
    {
        $headers = [
            'User-Agent' => self::USER_AGENT,
            'Accept' => '*/*',
            'Accept-Language' => 'en-US,en;q=0.9',
            'x-fsign' => $this->feedSign,
            'Origin' => 'https://www.livesport.com',
            'Referer' => 'https://www.livesport.com/',
        ];

        $lastErr = null;
        $lastStatus = 0;

        // 1) Primary direct session (skip if already confirmed hard-blocked on list feed and ZenRows is available)
        if (!$this->directBlocked || !$this->hasZenrows()) {
            foreach ($this->feedHosts as $host) {
                $this->politePause();
                $url = $host . '/2/x/feed/' . ltrim($feedName, '/');
                $this->directRequests++;
                $res = $this->transport->get($url, $headers, $this->timeoutSec, $this->connectTimeoutSec);
                $lastStatus = $res['status'];
                $lastErr = $res['error'];

                if ($res['status'] === 200 && ($allowEmpty200 || trim($res['body']) !== '')) {
                    return [
                        'ok' => true,
                        'body' => $res['body'],
                        'source' => 'direct',
                        'status' => 200,
                        'error' => null,
                    ];
                }
                $this->directFailures++;
                if (in_array($res['status'], [403, 429], true)) {
                    $this->directBlocked = true;
                }
            }
        }

        // 2) Fallback via ZenRows proxy (only when primary direct session failed)
        if ($this->hasZenrows() && isset($this->feedHosts[0])) {
            $this->politePause();
            $targetUrl = $this->feedHosts[0] . '/2/x/feed/' . ltrim($feedName, '/');
            $zrUrl = $this->buildZenrowsUrl($targetUrl, true);
            $this->zenrowsRequests++;
            $res = $this->transport->get($zrUrl, [
                'User-Agent' => self::USER_AGENT,
                'x-fsign' => $this->feedSign,
            ], max(30, $this->timeoutSec), $this->connectTimeoutSec);
            $lastStatus = $res['status'];
            $lastErr = $res['error'];

            if ($res['status'] === 200 && ($allowEmpty200 || trim($res['body']) !== '')) {
                return [
                    'ok' => true,
                    'body' => $res['body'],
                    'source' => 'zenrows',
                    'status' => 200,
                    'error' => null,
                ];
            }
            $this->zenrowsFailures++;
        }

        return [
            'ok' => false,
            'body' => '',
            'source' => 'none',
            'status' => $lastStatus,
            'error' => $lastErr ?? ('http_' . $lastStatus),
        ];
    }

    /**
     * Fetch a lightweight flashscore.mobi HTML page (direct first, ZenRows fallback if needed).
     *
     * @return array{ok: bool, body: string, source: string, status: int, error: ?string}
     */
    public function fetchMobi(string $url): array
    {
        $headers = [
            'User-Agent' => self::USER_AGENT,
            'Accept' => 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.8',
            'Accept-Language' => 'en-US,en;q=0.9',
        ];

        $this->politePause();
        $this->mobiRequests++;
        $this->directRequests++;
        $res = $this->transport->get($url, $headers, $this->timeoutSec, $this->connectTimeoutSec);
        if ($res['status'] === 200 && stripos($res['body'], 'flashscore') !== false) {
            return [
                'ok' => true,
                'body' => $res['body'],
                'source' => 'mobi',
                'status' => 200,
                'error' => null,
            ];
        }
        $this->directFailures++;

        if ($this->hasZenrows()) {
            $this->politePause();
            $this->zenrowsRequests++;
            $zrUrl = $this->buildZenrowsUrl($url, false);
            $zrRes = $this->transport->get($zrUrl, ['User-Agent' => self::USER_AGENT], max(30, $this->timeoutSec), $this->connectTimeoutSec);
            if ($zrRes['status'] === 200 && stripos($zrRes['body'], 'flashscore') !== false) {
                return [
                    'ok' => true,
                    'body' => $zrRes['body'],
                    'source' => 'zenrows_mobi',
                    'status' => 200,
                    'error' => null,
                ];
            }
            $this->zenrowsFailures++;
            return [
                'ok' => false,
                'body' => '',
                'source' => 'none',
                'status' => $zrRes['status'],
                'error' => $zrRes['error'] ?? ('http_' . $zrRes['status']),
            ];
        }

        return [
            'ok' => false,
            'body' => '',
            'source' => 'none',
            'status' => $res['status'],
            'error' => $res['error'] ?? ('http_' . $res['status']),
        ];
    }

    public function buildZenrowsUrl(string $targetUrl, bool $customHeaders): string
    {
        $params = [
            'apikey' => $this->zenrowsApiKey,
            'url' => $targetUrl,
        ];
        if ($customHeaders) {
            $params['custom_headers'] = 'true';
        }
        $sep = str_contains($this->zenrowsEndpoint, '?') ? '&' : '?';
        return $this->zenrowsEndpoint . $sep . http_build_query($params);
    }

    private function politePause(): void
    {
        if (!$this->requestMade) {
            $this->requestMade = true;
            return;
        }
        if ($this->delayMaxMs <= 0) {
            return;
        }
        $ms = $this->delayMinMs === $this->delayMaxMs
            ? $this->delayMinMs
            : random_int($this->delayMinMs, $this->delayMaxMs);
        if ($ms > 0) {
            usleep($ms * 1000);
        }
    }
}
