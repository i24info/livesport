<?php
declare(strict_types=1);

namespace LivesportScraper;

final class Guard
{
    private string $lockPath;
    private string $stampPath;
    private int $minIntervalSec;
    /** @var resource|null */
    private $lockHandle = null;

    public function __construct(string $outputDir, int $minIntervalSec = 3300)
    {
        $this->lockPath = rtrim($outputDir, '/\\') . '/.run.lock';
        $this->stampPath = rtrim($outputDir, '/\\') . '/.last_run';
        $this->minIntervalSec = max(0, $minIntervalSec);
    }

    public function acquireLock(): bool
    {
        $dir = dirname($this->lockPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $fh = @fopen($this->lockPath, 'c+');
        if ($fh === false) {
            return false;
        }
        if (!@flock($fh, LOCK_EX | LOCK_NB)) {
            @fclose($fh);
            return false;
        }
        @ftruncate($fh, 0);
        @fwrite($fh, (string)getmypid() . ' ' . gmdate('c') . "
");
        @fflush($fh);
        $this->lockHandle = $fh;
        return true;
    }

    public function releaseLock(): void
    {
        if (is_resource($this->lockHandle)) {
            @flock($this->lockHandle, LOCK_UN);
            @fclose($this->lockHandle);
        }
        $this->lockHandle = null;
    }

    public function lastRunTimestamp(): ?int
    {
        if (!is_file($this->stampPath)) {
            return null;
        }
        $raw = trim((string)@file_get_contents($this->stampPath));
        if ($raw === '' || !ctype_digit($raw)) {
            return null;
        }
        return (int)$raw;
    }

    /**
     * @return array{allowed: bool, last_run_ts: ?int, next_allowed_ts: int, wait_sec: int}
     */
    public function checkCadence(?int $nowTs = null): array
    {
        $now = $nowTs ?? time();
        $last = $this->lastRunTimestamp();
        if ($last === null || $this->minIntervalSec <= 0) {
            return [
                'allowed' => true,
                'last_run_ts' => $last,
                'next_allowed_ts' => $now,
                'wait_sec' => 0,
            ];
        }
        $next = $last + $this->minIntervalSec;
        $wait = max(0, $next - $now);
        return [
            'allowed' => $wait === 0,
            'last_run_ts' => $last,
            'next_allowed_ts' => $next,
            'wait_sec' => $wait,
        ];
    }

    public function recordRun(?int $nowTs = null): void
    {
        $now = $nowTs ?? time();
        $dir = dirname($this->stampPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $tmp = $this->stampPath . '.tmp.' . getmypid();
        @file_put_contents($tmp, (string)$now . "
", LOCK_EX);
        @rename($tmp, $this->stampPath);
    }
}
