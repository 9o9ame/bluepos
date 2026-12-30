<?php

return [
    // URL-path credentials require HTTPS and ingress/access-log redaction.
    // Explicit operator opt-in after verifying both; disabled out of the box.
    'cloud_push_enabled' => (bool) env('ATTENDANCE_CLOUD_PUSH_ENABLED', false),
];
