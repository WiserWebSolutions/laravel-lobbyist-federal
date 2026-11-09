<?php

return [
    'api_key' => env('GOVINFO_API_KEY', env('CONGRESS_API_KEY', env('DATA_GOV_API_KEY'))),
    'timeout' => 45,
    'cache_ttl' => 1800,
    'requests_per_hour' => 4000,
    'user_agent' => 'LaravelLobbyistGovinfo/1.0 (public legislative data client)',
];
