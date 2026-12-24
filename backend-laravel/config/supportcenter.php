<?php
return [
    'access_secret' => env('SC_JWT_ACCESS_SECRET'),
    'refresh_secret' => env('SC_JWT_REFRESH_SECRET'),
    'access_ttl' => 900,
    'refresh_days' => 30,
    'report_timezone' => 'Asia/Karachi',
];
