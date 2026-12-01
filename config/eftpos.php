<?php

return [
    // JSON map of provider slug => webhook HMAC secret. Example:
    // EFTPOS_WEBHOOK_SECRETS='{"example-acquirer":"replace-with-a-long-random-secret"}'
    'webhook_secrets' => json_decode((string) env('EFTPOS_WEBHOOK_SECRETS', '{}'), true) ?: [],
];
