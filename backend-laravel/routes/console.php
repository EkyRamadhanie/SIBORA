<?php

use App\Services\PaymentExpiryService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| SIBORA payment expiry commands and schedule
|--------------------------------------------------------------------------
|
| This command checks only transactions whose batas_bayar has passed.
| PaymentExpiryService verifies Midtrans before it marks a booking expired
| and releases its slot. An unknown/pending gateway status keeps the slot
| reserved and is retried on the next schedule run.
|
*/

Artisan::command(
    'sibora:expire-overdue-payments {--limit=100}',
    function (PaymentExpiryService $expiry): int {
        $limit = max(1, min((int) $this->option('limit'), 500));
        $stats = $expiry->processDueTransactions($limit);

        $this->info(sprintf(
            'SIBORA expiry check: checked=%d, expired=%d, paid=%d, still_pending=%d, errors=%d',
            $stats['checked'] ?? 0,
            $stats['expired'] ?? 0,
            $stats['paid'] ?? 0,
            $stats['still_pending'] ?? 0,
            $stats['errors'] ?? 0,
        ));

        return ($stats['errors'] ?? 0) > 0 ? self::FAILURE : self::SUCCESS;
    }
)->purpose('Memproses booking SIBORA yang melewati batas pembayaran dengan verifikasi gateway.');

Schedule::command('sibora:expire-overdue-payments --limit=100')
    ->everyMinute()
    ->withoutOverlapping();
