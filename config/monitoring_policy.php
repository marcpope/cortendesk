<?php

return [
    // Inclusive usage alerts in Monitoring > Needs attention (no external delivery).
    // Integer percentages 1–100. Invalid or absent entries keep the existing 90%.
    // The independent low-free-space warning remains active below 10% free.
    'thresholds' => [
        'cpu' => env('CORTENDESK_HIGH_CPU'),
        'memory' => env('CORTENDESK_HIGH_MEMORY'),
        'disk' => env('CORTENDESK_HIGH_DISK'),
    ],

    // Example: CORTENDESK_MAINTENANCE_UTC="Sun 23:00-01:00,Wed 02:00-04:00"
    // Empty preserves unrestricted timing. Invalid nonempty schedules block dispatch.
    // Dispatch only: commands can expire waiting; already-running updates and their
    // reboots can finish outside the window. This does not grant command access.
    'maintenance_utc' => env('CORTENDESK_MAINTENANCE_UTC', ''),

    // Set true and specify at least one minimum (e.g. 1.2.3). Without a target,
    // version compliance is unknown. No release feed or update request is involved.
    'compliance' => env('CORTENDESK_FLEET_COMPLIANCE', false),
    'min_agent' => env('CORTENDESK_MIN_AGENT_VERSION'),
    'min_rustdesk' => env('CORTENDESK_MIN_RUSTDESK_VERSION'),
];
