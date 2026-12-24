<?php

return [
    'default' => env('QUEUE_CONNECTION', 'redis'),
    'connections' => [
        'sync' => ['driver' => 'sync'],
        'redis' => [
            'driver' => 'redis',
            'connection' => env('REDIS_QUEUE_CONNECTION', 'queue'),
            'queue' => env('REDIS_QUEUE', 'default'),
            // Au-delà, la file croit la tâche morte et en lance une SECONDE copie. Doit donc dépasser le plus long délai permis : 1 800 s
            // (`LaunchZoneScrapingJob` : l'INSEE peut faire attendre plus de dix minutes). Contrepartie : une tâche dont le processus est
            // tué repart après 31 minutes. Garde : `TimeoutsDesJobsSousRetryAfterTest`.
            'retry_after' => 1860,
            'block_for' => null,
            'after_commit' => true,
        ],
        'database' => [
            'driver' => 'database', 'connection' => env('DB_QUEUE_CONNECTION'), 'table' => env('DB_QUEUE_TABLE', 'jobs'),
            'queue' => env('DB_QUEUE', 'default'), 'retry_after' => env('DB_QUEUE_RETRY_AFTER', 90), 'after_commit' => true,
        ],
    ],
    'batching' => ['database' => env('DB_CONNECTION', 'pgsql'), 'table' => 'job_batches'],
    'failed' => ['driver' => env('QUEUE_FAILED_DRIVER', 'database-uuids'), 'database' => env('DB_CONNECTION', 'pgsql'), 'table' => 'failed_jobs'],
];
