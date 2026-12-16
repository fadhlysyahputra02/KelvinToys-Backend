<?php

return [
    'store' => [
        'name' => env('STORE_NAME', 'Kelvin Toys'),
        'address' => env('STORE_ADDRESS'),
        'phone' => env('STORE_PHONE'),
    ],
    'display_timezone' => env('INVOICE_DISPLAY_TIMEZONE', 'Asia/Jakarta'),
];
