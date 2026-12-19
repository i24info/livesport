<?php
declare(strict_types=1);

namespace LivesportScraper;

final class Logger
{
    private string $logPath;
    private int $maxBytes;
    private bool $echoStdout;

    public function __construct(string $logPath, int $maxBytes = 2097152, bool $echoStdout = false)
    {
        $this->logPath = $logPath;
        $this->maxBytes = max(65536, $maxBytes);
        $this->echoStdout = $echoStdout;
    }

    public function info(string $message, array $context = []): void
    {
        $this->write('INFO', $message, $context);
    }

    public function warn(string $message, array $context = []): void
    {
        $this->write('WARN', $message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->write('ERROR', $message, $context);
    }

    private function write(string $level, string $message, array $context): void
    {
        $dir = dirname($this->logPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $this->rotateIfNeeded();

        $ts = gmdate('Y-m-d H:i:s') . ' UTC';
        $ctx = '';
        if ($context !== []) {
            $encoded = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (is_string($encoded)) {
                $ctx = ' ' . $encoded;
            }
        }
        $line = sprintf("[%s] [%s] %s%s
", $ts, $level, $message, $ctx);
        @file_put_contents($this->logPath, $line, FILE_APPEND | LOCK_EX);
        if ($this->echoStdout) {
            echo $line;
        }
    }

    private function rotateIfNeeded(): void
    {
        if (!is_file($this->logPath)) {
            return;
        }
        clearstatcache(true, $this->logPath);
        $size = @filesize($this->logPath);
        if (!is_int($size) || $size < $this->maxBytes) {
            return;
        }
        $prev = $this->logPath . '.1';
        @unlink($prev);
        @rename($this->logPath, $prev);
    }
}
