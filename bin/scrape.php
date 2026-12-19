#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only
";
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/src/Config.php';
require_once $root . '/src/Logger.php';
require_once $root . '/src/Guard.php';
require_once $root . '/src/HttpClient.php';
require_once $root . '/src/FeedParser.php';
require_once $root . '/src/CsvStore.php';
require_once $root . '/src/Scraper.php';

$opts = [
    'force' => false,
    'sport' => null,
    'dry_run' => false,
    'max_details' => null,
    'fetch_details' => null,
];
$configPath = is_file($root . '/config.php') ? ($root . '/config.php') : null;
$jsonOut = false;

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--force') {
        $opts['force'] = true;
    } elseif ($arg === '--dry-run') {
        $opts['dry_run'] = true;
    } elseif ($arg === '--no-details') {
        $opts['fetch_details'] = false;
    } elseif ($arg === '--json') {
        $jsonOut = true;
    } elseif (str_starts_with($arg, '--sport=')) {
        $opts['sport'] = substr($arg, 8);
    } elseif (str_starts_with($arg, '--max-details=')) {
        $opts['max_details'] = (int)substr($arg, 14);
    } elseif (str_starts_with($arg, '--config=')) {
        $configPath = substr($arg, 9);
    } elseif ($arg === '--help' || $arg === '-h') {
        echo "Usage: php bin/scrape.php [--force] [--sport=football] [--max-details=180] [--no-details] [--dry-run] [--config=path] [--json]
";
        exit(0);
    }
}

$config = LivesportScraper\Config::load($configPath);
$scraper = new LivesportScraper\Scraper($config, null, !$jsonOut);
$result = $scraper->run($opts);

if ($jsonOut) {
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "
";
}

exit(($result['ok'] ?? false) || ($result['status'] ?? '') === 'rate_limited' ? 0 : 1);
