<?php
declare(strict_types=1);

/**
 * Livesport CSV Scraper — шаблон конфігурації.
 * Скопіюйте у config.php (ігнорується git) або задайте змінні оточення.
 * Ніколи не додавайте реальні API-ключі в git!
 */
return [
    // Каталог для 6 актуальних CSV-файлів, status.json, scraper.log та підкаталогу Arhiv/
    'output_dir' => getenv('LIVESPORT_OUTPUT_DIR') ?: (__DIR__ . '/data'),

    // Назва підкаталогу архіву (відносно output_dir)
    'archive_dir_name' => 'Arhiv',

    // Вікно актуальних завершених матчів (у годинах)
    'window_hours' => 24,

    // Захист частоти запуску: не частіше 1 разу на годину (55 хв = 3300 с, запас під cron-дрейф)
    'min_interval_sec' => 3300,

    // Ліміт часу одного запуску (секунд) — безпечно для shared-хостингу
    'max_runtime_sec' => 180,

    // Максимум матчів, для яких підтягуються детальні фіди (dc + df_st + df_sui) за один запуск.
    // Решта нових матчів зберігаються з рахунком/періодами зі списку і дозбагачуються на наступному прогоні.
    'max_details_per_run' => 180,

    // Чи довантажувати повну статистику (df_st_1) та підсумок/арену (df_sui_1)
    'fetch_details' => true,

    // Політичні паузи між HTTP-запитами (мілісекунди, випадковий джитер у діапазоні)
    'delay_min_ms' => 220,
    'delay_max_ms' => 520,

    // HTTP-таймаути
    'http_timeout_sec' => 20,
    'http_connect_timeout_sec' => 10,

    // Основні хости прямого фіду livesport.com / flashscore
    'feed_hosts' => [
        'https://500.flashscore.ninja',
        'https://global.flashscore.ninja',
    ],
    'feed_sign' => 'SW9D1eZo',

    // Полегшена версія сайту як резервний фолбек, якщо прямий фід недоступний
    'mobi_base_url' => 'https://www.flashscore.mobi',
    'enable_mobi_fallback' => true,

    // Резервний проксі ZenRows (використовується ТІЛЬКИ якщо пряма сесія не змогла отримати дані)
    // Ключ краще передавати через змінну оточення ZENROWS_API_KEY
    'zenrows_api_key' => getenv('ZENROWS_API_KEY') ?: '',
    'zenrows_endpoint' => 'https://api.zenrows.com/v1/',

    // Максимальний розмір scraper.log перед ротацією (байт)
    'log_max_bytes' => 2 * 1024 * 1024,

    // Часова зона для відображення (внутрішні розрахунки завжди в UTC)
    'display_timezone' => 'Europe/Kyiv',

    // 6 активних спортивних дисциплін (порядок оновлення)
    'sports' => [
        'football' => [
            'id' => 1,
            'label' => 'Футбол',
            'mobi_path' => '/',
        ],
        'tennis' => [
            'id' => 2,
            'label' => 'Теніс',
            'mobi_path' => '/tennis/',
        ],
        'basketball' => [
            'id' => 3,
            'label' => 'Баскетбол',
            'mobi_path' => '/basketball/',
        ],
        'ice_hockey' => [
            'id' => 4,
            'label' => 'Хокей',
            'mobi_path' => '/hockey/',
        ],
        'handball' => [
            'id' => 7,
            'label' => 'Гандбол',
            'mobi_path' => '/handball/',
        ],
        'volleyball' => [
            'id' => 12,
            'label' => 'Волейбол',
            'mobi_path' => '/volleyball/',
        ],
    ],
];
