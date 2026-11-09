<?php

return [
    'api_key' => env('CONGRESS_API_KEY', env('DATA_GOV_API_KEY')),
    'api_url' => env('CONGRESS_API_URL', 'https://api.congress.gov/v3'),
    'timeout' => 45,
    'cache_ttl' => 1800,
    'requests_per_hour' => 4000,
    'user_agent' => 'LaravelLobbyistCongress/1.0 (public legislative data client)',
];
