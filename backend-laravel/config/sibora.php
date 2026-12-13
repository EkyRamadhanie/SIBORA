<?php

return [
    'admin_fee_percent' => (float) env('SIBORA_ADMIN_FEE_PERCENT', 5),
    'payment_deadline_minutes' => (int) env('SIBORA_PAYMENT_DEADLINE_MINUTES', 15),
    'max_payment_method_switches' => (int) env('SIBORA_MAX_PAYMENT_METHOD_SWITCHES', 3),
    'roles' => ['pelanggan', 'pengelola', 'admin'],
    'transaction_statuses' => ['menunggu_pembayaran', 'dp', 'lunas', 'batal', 'kedaluwarsa'],
];
