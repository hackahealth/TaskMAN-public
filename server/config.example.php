<?php
// Copy to config.php and fill in. config.php must NOT be web-accessible
// (keep it outside public/ — this layout already does that).
return [
    'db' => [
        'dsn'  => 'mysql:host=localhost;dbname=tapik_taskman;charset=utf8mb4',
        'user' => 'tapik_taskman',
        'pass' => 'CHANGE_ME',
    ],
    // Public address of this server (asked by install.php); used when a request carries no Host header.
    'public_url' => 'https://task.example.com',
    // Where uploaded audio/files are stored (outside public/).
    'storage_dir' => __DIR__ . '/storage/uploads', // the installer picks a folder outside the web root
    'max_upload_mb' => 100,

    // One-time setup key: /api/setup creates the first user only when this matches.
    // Set to '' after the first user is created.
    'setup_key' => 'CHANGE_ME_TO_A_LONG_RANDOM_STRING',

    // Server updates from GitHub releases (docs/UPDATES.md). Defaults: hackahealth/TaskMAN-public, api.github.com, on.
    // 'update_repo' => 'hackahealth/TaskMAN-public',
    // 'update_api' => 'https://api.github.com',
    // 'update_check' => false,
    // 'update_auto' => false, // never install by itself (otherwise the switch in Settings → Server update decides)

];
