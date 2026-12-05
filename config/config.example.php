<?php
/**
 * THE LOVE SHACK — LUXURY BEACHFRONT SANCTUARY (ARUBA)
 * Database & Environment Configuration Template
 * 
 * Instructions:
 * 1. Copy this file to 'config.php' in the same directory (or configure config/database.php).
 * 2. Update with your MySQL host, database name, username, and password.
 * 3. Never commit production passwords or sensitive credentials to GitHub.
 */

return [
    'db' => [
        'host'     => 'localhost',
        'port'     => 3306,
        'dbname'   => 'love_shack',
        'username' => 'root',
        'password' => '',
        'charset'  => 'utf8mb4',
    ],
    'app' => [
        'env'      => 'development', // 'development' or 'production'
        'base_url' => 'http://localhost:8000', // Local base URL or production domain
        'site_name'=> 'The Love Shack Aruba',
        ],
    'google_oauth' => [
        'GOOGLE_CLIENT_ID'     => 'YOUR_GOOGLE_CLIENT_ID.apps.googleusercontent.com',
        'GOOGLE_CLIENT_SECRET' => 'YOUR_GOOGLE_CLIENT_SECRET',
        'GOOGLE_REDIRECT_URI'  => 'http://localhost:8000/admin/oauth-callback.php',
    ],
];
