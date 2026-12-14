<?php

return [
    'max_items' => (int) env('ORDER_MAX_ITEMS', 100),
    'hold_ttl_seconds' => (int) env('ORDER_HOLD_TTL_SECONDS', 180),
    'hold_heartbeat_seconds' => (int) env('ORDER_HOLD_HEARTBEAT_SECONDS', 45),
];
