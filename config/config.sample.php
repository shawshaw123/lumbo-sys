<?php
/**
 * Copy this file to config/config.php and fill in the real values.
 * config/config.php is excluded from Git (see .gitignore).
 */
return [
    'app' => [
        'env'      => 'development',      // 'development' shows error details in JSON; 'production' hides them
        'timezone' => 'Asia/Manila',
    ],

    'db' => [
        'host'     => '127.0.0.1',
        'port'     => 3306,
        'name'     => 'bidis',
        'user'     => 'root',
        'password' => '',
    ],

    // Separate database used only by tests/run.php. It is dropped and rebuilt on every test run.
    'test_db' => [
        'name' => 'bidis_test',
    ],

    'session' => [
        'name'        => 'LUMBOSESS',
        'idle_limit'  => 20 * 60,          // NFR-08: end the session after 20 minutes of inactivity
        'secure'      => false,            // set true when served over HTTPS
    ],

    'paths' => [
        // All of these sit outside public/, so Apache never serves them directly (NFR-09).
        'uploads'   => __DIR__ . '/../storage/uploads',
        'backups'   => __DIR__ . '/../storage/backups',
        'logs'      => __DIR__ . '/../storage/logs',
        'templates' => __DIR__ . '/../templates',
        'mysqldump' => 'C:/xampp/mysql/bin/mysqldump.exe',
        'mysql'     => 'C:/xampp/mysql/bin/mysql.exe',
    ],

    // Printed on every generated document. Update when officials change.
    'barangay' => [
        'name'            => 'Lumbo',
        'city'            => 'Valencia City',
        'province'        => 'Bukidnon',
        'punong_barangay' => 'HON. ________________',   // signs the documents
        'secretary'       => '________________',        // prepared-by line
    ],

    'backups' => [
        'keep_daily' => 30,                // tools/backup.php keeps this many daily backups
    ],

    'uploads' => [
        'max_bytes' => 5 * 1024 * 1024,    // 5 MB per file
    ],
];
