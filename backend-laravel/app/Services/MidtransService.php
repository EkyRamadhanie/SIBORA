<?php

namespace App\Services;

use Midtrans\Config;
use Midtrans\Snap;
use Midtrans\Transaction;
use RuntimeException;
use Illuminate\Support\Facades\Http;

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

    public function getTransactionStatus(string $orderId): object
    {
        $this->configure();

        return (object) Transaction::status($orderId);
    }

    public function expireTransaction(string $orderId): object
    {
        $this->configure();

        return (object) Transaction::expire($orderId);
    }

    public function cancelTransaction(string $orderId): string
    {
        $this->configure();

        return (string) Transaction::cancel($orderId);
    }

    /**
     * Membatalkan Snap Session sebelum pelanggan memilih metode pembayaran.
     */
    public function cancelSnapSession(string $snapToken): array
    {
        $this->configure();

        $serverKey = (string) config('services.midtrans.server_key');

        $baseUrl = (bool) config('services.midtrans.is_production', false)
            ? 'https://app.midtrans.com'
            : 'https://app.sandbox.midtrans.com';

        $url = $baseUrl
            . '/snap/v1/transactions/'
            . rawurlencode($snapToken)
            . '/cancel';

        $response = Http::withBasicAuth($serverKey, '')
            ->acceptJson()
            ->timeout(10)
            ->connectTimeout(5)
            ->post($url);

        $body = $response->json() ?? [];

        $messages = $body['error_messages'] ?? [];

        $message = is_array($messages)
            ? implode(' ', array_map('strval', $messages))
            : (string) $messages;

        if ($response->successful()) {
            return [
                'status' => 'cancelled',
                'response' => $body,
            ];
        }

        $normalized = strtolower($message);

        if (str_contains($normalized, 'token already canceled')) {
            return [
                'status' => 'already_cancelled',
                'response' => $body,
            ];
        }

        if (str_contains($normalized, 'transaction is on progress')) {
            return [
                'status' => 'in_progress',
                'response' => $body,
            ];
        }

        if (str_contains($normalized, 'token not found')) {
            return [
                'status' => 'not_found',
                'response' => $body,
            ];
        }

        throw new RuntimeException(
            'Gagal membatalkan Snap session di Midtrans: '
                . ($message !== '' ? $message : $response->body()),
            $response->status()
        );
    }
}
