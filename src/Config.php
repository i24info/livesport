<?php
declare(strict_types=1);

namespace LivesportScraper;

final class Config
{
    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'output_dir' => dirname(__DIR__) . '/data',
            'archive_dir_name' => 'Arhiv',
            'window_hours' => 24,
            'min_interval_sec' => 3300,
            'max_runtime_sec' => 180,
            'max_details_per_run' => 180,
            'fetch_details' => true,
            'delay_min_ms' => 220,
            'delay_max_ms' => 520,
            'http_timeout_sec' => 20,
            'http_connect_timeout_sec' => 10,
            'feed_hosts' => [
                'https://500.flashscore.ninja',
                'https://global.flashscore.ninja',
            ],
            'feed_sign' => 'SW9D1eZo',
            'mobi_base_url' => 'https://www.flashscore.mobi',
            'enable_mobi_fallback' => true,
            'zenrows_api_key' => '',
            'zenrows_endpoint' => 'https://api.zenrows.com/v1/',
            'log_max_bytes' => 2 * 1024 * 1024,
            'display_timezone' => 'Europe/Kyiv',
            'sports' => [
                'football'   => ['id' => 1,  'label' => 'Футбол',    'mobi_path' => '/'],
                'tennis'     => ['id' => 2,  'label' => 'Теніс',     'mobi_path' => '/tennis/'],
                'basketball' => ['id' => 3,  'label' => 'Баскетбол', 'mobi_path' => '/basketball/'],
                'ice_hockey' => ['id' => 4,  'label' => 'Хокей',     'mobi_path' => '/hockey/'],
                'handball'   => ['id' => 7,  'label' => 'Гандбол',   'mobi_path' => '/handball/'],
                'volleyball' => ['id' => 12, 'label' => 'Волейбол',  'mobi_path' => '/volleyball/'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public static function load(?string $configFile = null, array $overrides = []): array
    {
        $cfg = self::defaults();

        if ($configFile !== null && $configFile !== '' && is_file($configFile) && is_readable($configFile)) {
            $loaded = require $configFile;
            if (is_array($loaded)) {
                $cfg = array_replace($cfg, $loaded);
            }
        }

        $envOut = getenv('LIVESPORT_OUTPUT_DIR');
        if (is_string($envOut) && $envOut !== '') {
            $cfg['output_dir'] = $envOut;
        }
        $envZr = getenv('ZENROWS_API_KEY');
        if (is_string($envZr) && $envZr !== '') {
            $cfg['zenrows_api_key'] = $envZr;
        }

        if ($overrides !== []) {
            $cfg = array_replace($cfg, $overrides);
        }

        $cfg['output_dir'] = rtrim((string)$cfg['output_dir'], '/\\');
        $cfg['archive_dir'] = $cfg['output_dir'] . '/' . trim((string)$cfg['archive_dir_name'], '/\\');
        return $cfg;
    }
}
