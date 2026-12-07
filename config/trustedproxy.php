<?php

// The reverse proxy whose X-Forwarded-* headers are believed (staging: the Caddy container's fixed
// address). Empty = none. Never '*': anyone could then choose the IP address written to the log.
return [
    'proxies' => env('TRUSTED_PROXIES') ?: null,
];
