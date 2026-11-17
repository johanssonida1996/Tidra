<?php
// Kopiera till config.php och fyll i. config.php ska ALDRIG läggas i git (finns i .gitignore).
return [
    // 'mysql' på one.com, 'sqlite' för lokal utveckling
    'driver' => 'mysql',

    // MySQL/MariaDB (one.com): host är oftast 'localhost'
    'host' => 'localhost',
    'database' => 'ce5uoeekn_tidla',
    'username' => 'ce5uoeekn_tidla',
    'password' => 'BYT-MOT-DATABASENS-LÖSENORD',

    // Lokal utveckling
    'sqlite_path' => __DIR__ . '/data/tidla.sqlite',

    // Om satt måste den som skapar första kontot ange den här koden. Skyddar mot att någon
    // utomstående hinner före dig när sidan läggs upp. Lämna tom ('') för att stänga av.
    'setup_code' => '',
];
