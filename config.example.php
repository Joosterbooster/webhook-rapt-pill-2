<?php
// Copy to config.php and set the signing secret from the RAPT Data Stream settings.
// Alternatively set the RAPT_SIGNING_SECRET environment variable.
return [
    'signing_secret' => 'replace-with-your-rapt-signing-secret',

    // Brewfather Custom Stream URL (Settings → Power-ups → Custom Stream).
    // Alternatively set the BREWFATHER_STREAM_URL environment variable.
    'brewfather_stream_url' => 'https://log.brewfather.net/stream?id=replace-with-your-logging-id',

    // Optional: when set, brewfather.php over HTTP requires ?token=<value>.
    // Alternatively set the CRON_TOKEN environment variable.
    'cron_token' => '',
];
