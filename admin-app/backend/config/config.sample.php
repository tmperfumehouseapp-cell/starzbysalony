<?php
/**
 * Copy this file to config.php (same folder) and fill in the real values ON THE SERVER ONLY.
 * config.php holds passwords: it is listed in .gitignore and must never be uploaded to GitHub.
 */
return [
    'app' => [
        'name'       => 'TM Perfume House',
        'url'        => 'https://shopifyclone.fourpirates.space',
        'timezone'   => 'Asia/Kolkata',
        'debug'      => false,          // never true on the live site (shows error details to visitors)
        'noindex'    => true,           // true until launch: asks Google not to list the test site
        'health_key' => '',             // long random text; also the one-time setup key for the owner account
    ],
    // Admin login: a new phone / laptop must be approved by the owner (Settings > Devices). Leave true on the live site.
    'admin' => ['trusted_devices' => true],

    'db' => [
        'host'    => 'localhost',
        'port'    => 3306,
        'name'    => '',
        'user'    => '',
        'pass'    => '',
        'charset' => 'utf8mb4',
    ],
    'cache' => [
        'pages' => ['ttl' => 600],      // seconds a shop page is kept; 0 = off
    ],
    'cors' => [
        'origins' => [],                // keep EMPTY on the live site. Only for local testing, e.g. ['http://127.0.0.1:5500']
    ],
    'shopify' => [
        'shop'          => '',          // yourstore.myshopify.com
        'api_version'   => '',
        'access_token'  => '',          // or client_id + client_secret
        'client_id'     => '',
        'client_secret' => '',
    ],
];
