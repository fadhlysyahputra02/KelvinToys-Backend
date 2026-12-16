<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Idempotency Recovery Window (Days)
    |--------------------------------------------------------------------------
    | Records in idempotency_keys, stock_receipts, and stock_operations are not
    | automatically pruned, but recovery lookup treats records older than this
    | window as expired so clients never blindly retry stale operations.
    */
    'recovery_window_days' => max(1, (int) env('IDEMPOTENCY_RECOVERY_WINDOW_DAYS', 30)),
];
