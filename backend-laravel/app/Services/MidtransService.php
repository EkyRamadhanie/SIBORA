<?php

namespace App\Services;

use Midtrans\Config;
use Midtrans\Snap;
use RuntimeException;

class MidtransService
{
    public function configure(): void
    {
        $serverKey = (string) config('services.midtrans.server_key');

        if ($serverKey === '') {
            throw new RuntimeException(
                'Midtrans Server Key belum dikonfigurasi.'
            );
        }

        Config::$serverKey = $serverKey;
        Config::$isProduction = (bool) config(
            'services.midtrans.is_production',
            false
        );

        Config::$isSanitized = true;
        Config::$is3ds = true;

        Config::$serverKey = $serverKey;

        Config::$clientKey = (string) config(
            'services.midtrans.client_key'
        );

        Config::$isProduction = (bool) config(
            'services.midtrans.is_production',
            false
        );

        Config::$isSanitized = true;
        Config::$is3ds = true;
    }

    public function createSnapToken(array $params): string
    {
        $this->configure();

        return Snap::getSnapToken($params);
    }
}
