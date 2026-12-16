<?php

return [
    'business_timezone' => env('REPORT_BUSINESS_TIMEZONE', env('INVOICE_DISPLAY_TIMEZONE', 'Asia/Jakarta')),
    'max_range_days' => (int) env('REPORT_MAX_RANGE_DAYS', 366),
];
