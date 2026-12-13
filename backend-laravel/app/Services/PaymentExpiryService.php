<?php

namespace App\Services;

use App\Models\Pembayaran;
use App\Models\Transaksi;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Memproses transaksi yang melewati batas pembayaran.
 * Slot hanya dilepas setelah status gateway dipastikan terminal.
 */
class PaymentExpiryService
{
    private const ONLINE_METHODS = ['bca', 'bni', 'qris'];
    private const TERMINAL_GATEWAY_STATUSES = ['expire', 'cancel', 'deny', 'failure'];

    public function processDueTransactions(int $limit = 100): array
    {
        $ids = Transaksi::query()
            ->where('status', 'menunggu_pembayaran')
            ->whereNotNull('batas_bayar')
            ->where('batas_bayar', '<=', now())
            ->orderBy('batas_bayar')
            ->limit(max(1, min($limit, 500)))
            ->pluck('transaksi_id');

        $stats = ['checked' => 0, 'expired' => 0, 'paid' => 0, 'still_pending' => 0, 'errors' => 0];

        foreach ($ids as $id) {
            $stats['checked']++;
            try {
                $before = (string) Transaksi::whereKey($id)->value('status');
                $after = $this->processTransaction((int) $id);
                if ($after === 'kedaluwarsa' && $before !== 'kedaluwarsa') {
                    $stats['expired']++;
                } elseif ($after === 'lunas') {
                    $stats['paid']++;
                } elseif ($after === 'menunggu_pembayaran') {
                    $stats['still_pending']++;
                }
            } catch (Throwable $error) {
                $stats['errors']++;
                Log::error('Gagal memproses kedaluwarsa transaksi SIBORA.', [
                    'transaksi_id' => $id,
                    'error_class' => get_class($error),
                    'error_code' => $error->getCode(),
                    'error' => $error->getMessage(),
                ]);
            }
        }

        return $stats;
    }

    /** Mengembalikan status transaksi terbaru setelah pemeriksaan expiry. */
    public function processTransaction(int $transactionId): string
    {
        $transaction = Transaksi::with('pembayaran')->find($transactionId);
        if (!$transaction) {
            return 'not_found';
        }

        if ($transaction->status !== 'menunggu_pembayaran') {
            return (string) $transaction->status;
        }

        if (!$transaction->batas_bayar || $transaction->batas_bayar->isFuture()) {
            return (string) $transaction->status;
        }

        $pendingOnline = $transaction->pembayaran()
            ->where('status', 'menunggu')
            ->whereIn('metode', self::ONLINE_METHODS)
            ->whereNotNull('ref_gateway')
            ->orderBy('pembayaran_id')
            ->get();

        $hasUnresolvedOnline = false;

        foreach ($pendingOnline as $payment) {
            $gatewayStatus = $this->readGatewayStatus($payment);

            if ($gatewayStatus === null) {
                $hasUnresolvedOnline = true;
                continue;
            }

            if ($gatewayStatus === 'success') {
                $this->markPaymentSuccessful((int) $payment->pembayaran_id);
                return (string) (Transaksi::whereKey($transactionId)->value('status') ?? 'menunggu_pembayaran');
            }

            if ($gatewayStatus === 'pending') {
                try {
                    app(MidtransService::class)->expireTransaction((string) $payment->ref_gateway);
                } catch (Throwable $error) {
                    // Expire dapat mengembalikan error apabila transaksi berubah pada saat yang sama.
                    // Status harus dibaca ulang, tidak boleh langsung diasumsikan kedaluwarsa.
                    Log::notice('Permintaan expire Midtrans tidak memberikan respons sukses.', [
                        'transaksi_id' => $transactionId,
                        'pembayaran_id' => $payment->pembayaran_id,
                        'error_class' => get_class($error),
                        'error_code' => $error->getCode(),
                        'error' => $error->getMessage(),
                    ]);
                }

                $gatewayStatus = $this->readGatewayStatus($payment);
                if ($gatewayStatus === null || $gatewayStatus === 'pending') {
                    $hasUnresolvedOnline = true;
                    continue;
                }

                if ($gatewayStatus === 'success') {
                    $this->markPaymentSuccessful((int) $payment->pembayaran_id);
                    return (string) (Transaksi::whereKey($transactionId)->value('status') ?? 'menunggu_pembayaran');
                }
            }

            if (in_array($gatewayStatus, self::TERMINAL_GATEWAY_STATUSES, true)) {
                $this->markPaymentFailed((int) $payment->pembayaran_id);
                continue;
            }

            // Status yang tidak dikenal tidak boleh menyebabkan slot dilepas.
            $hasUnresolvedOnline = true;
        }

        if ($hasUnresolvedOnline) {
            return (string) (Transaksi::whereKey($transactionId)->value('status') ?? 'menunggu_pembayaran');
        }

        return $this->finalizeExpiredTransaction($transactionId);
    }

    /**
     * null berarti status tidak dapat diverifikasi. 'success', 'pending', atau
     * status terminal Midtrans dikembalikan setelah validasi identitas tagihan.
     */
    private function readGatewayStatus(Pembayaran $payment): ?string
    {
        try {
            $remote = app(MidtransService::class)->getTransactionStatus((string) $payment->ref_gateway);
        } catch (Throwable $error) {
            // 404 berarti Core API tidak pernah membuat transaksi (mis. Snap ditutup
            // sebelum pelanggan memilih channel). Setelah batas SIBORA lewat, aman dianggap terminal.
            if ((int) $error->getCode() === 404) {
                return 'expire';
            }

            Log::warning('Status pembayaran tidak dapat dibaca saat proses expiry.', [
                'transaksi_id' => $payment->transaksi_id,
                'pembayaran_id' => $payment->pembayaran_id,
                'order_id' => $payment->ref_gateway,
                'error_class' => get_class($error),
                'error_code' => $error->getCode(),
                'error' => $error->getMessage(),
            ]);
            return null;
        }

        $orderId = (string) ($remote->order_id ?? '');
        $grossAmount = (string) ($remote->gross_amount ?? '');

        if ($orderId !== (string) $payment->ref_gateway || $grossAmount === '') {
            Log::warning('Respons status Midtrans tidak cocok dengan pembayaran SIBORA.', [
                'transaksi_id' => $payment->transaksi_id,
                'pembayaran_id' => $payment->pembayaran_id,
            ]);
            return null;
        }

        if (abs((float) $grossAmount - (float) $payment->jumlah) > 0.01) {
            Log::warning('Nominal status Midtrans tidak cocok dengan pembayaran SIBORA.', [
                'transaksi_id' => $payment->transaksi_id,
                'pembayaran_id' => $payment->pembayaran_id,
            ]);
            return null;
        }

        if (isset($remote->currency) && strtoupper((string) $remote->currency) !== 'IDR') {
            return null;
        }

        $signature = (string) ($remote->signature_key ?? '');
        $secret = (string) config('services.midtrans.signature_secret');
        if ($signature !== '' && $secret !== '') {
            $expected = hash(
                'sha512',
                $orderId . (string) ($remote->status_code ?? '') . $grossAmount . $secret
            );
            if (!hash_equals($expected, strtolower($signature))) {
                Log::warning('Signature status Midtrans tidak valid saat proses expiry.', [
                    'transaksi_id' => $payment->transaksi_id,
                    'pembayaran_id' => $payment->pembayaran_id,
                ]);
                return null;
            }
        }

        $status = strtolower((string) ($remote->transaction_status ?? ''));
        $fraud = strtolower((string) ($remote->fraud_status ?? ''));

        if ($status === 'settlement' || ($status === 'capture' && in_array($fraud, ['', 'accept'], true))) {
            return 'success';
        }

        if ($status === 'pending' || ($status === 'capture' && $fraud !== 'deny')) {
            return 'pending';
        }

        return $status;
    }

    private function markPaymentSuccessful(int $paymentId): void
    {
        DB::transaction(function () use ($paymentId) {
            $paymentSnapshot = Pembayaran::findOrFail($paymentId);
            $transaction = Transaksi::whereKey($paymentSnapshot->transaksi_id)->lockForUpdate()->firstOrFail();
            $payment = Pembayaran::whereKey($paymentId)->lockForUpdate()->firstOrFail();

            if (in_array($transaction->status, ['batal', 'kedaluwarsa'], true)) {
                Log::critical('Pembayaran sukses diterima setelah transaksi lokal final; perlu rekonsiliasi manual.', [
                    'transaksi_id' => $transaction->transaksi_id,
                    'pembayaran_id' => $payment->pembayaran_id,
                    'order_id' => $payment->ref_gateway,
                ]);
                return;
            }

            if ($payment->status !== 'dikembalikan') {
                $payment->update([
                    'status' => 'berhasil',
                    'waktu_bayar' => $payment->waktu_bayar ?: now(),
                ]);
            }

            $paid = (float) $transaction->pembayaran()->where('status', 'berhasil')->sum('jumlah');
            $transaction->update(['status' => $paid >= (float) $transaction->total_bayar ? 'lunas' : 'dp']);
        });
    }

    private function markPaymentFailed(int $paymentId): void
    {
        DB::transaction(function () use ($paymentId) {
            // Gunakan urutan lock yang sama dengan webhook, konfirmasi CASH,
            // dan proses sinkronisasi: transaksi terlebih dahulu, lalu pembayaran.
            $snapshot = Pembayaran::findOrFail($paymentId);
            Transaksi::whereKey($snapshot->transaksi_id)->lockForUpdate()->firstOrFail();
            $payment = Pembayaran::whereKey($paymentId)->lockForUpdate()->firstOrFail();

            if ($payment->status === 'menunggu') {
                $payment->update(['status' => 'gagal', 'waktu_bayar' => null]);
            }
        }, 3);
    }

    private function finalizeExpiredTransaction(int $transactionId): string
    {
        return DB::transaction(function () use ($transactionId) {
            $transaction = Transaksi::whereKey($transactionId)->lockForUpdate()->firstOrFail();

            if ($transaction->status !== 'menunggu_pembayaran') {
                return (string) $transaction->status;
            }

            if (!$transaction->batas_bayar || $transaction->batas_bayar->isFuture()) {
                return (string) $transaction->status;
            }

            $payments = $transaction->pembayaran()->lockForUpdate()->get();
            $paid = (float) $payments->where('status', 'berhasil')->sum('jumlah');

            if ($paid >= (float) $transaction->total_bayar) {
                $transaction->update(['status' => 'lunas']);
                return 'lunas';
            }

            // Pembayaran sebagian tetap mengunci booking untuk ditangani petugas;
            // jangan melepas slot ketika masih ada dana yang sudah diterima.
            if ($paid > 0) {
                $transaction->update(['status' => 'dp']);
                return 'dp';
            }

            foreach ($payments->where('status', 'menunggu') as $pendingPayment) {
                $pendingPayment->update(['status' => 'gagal', 'waktu_bayar' => null]);
            }

            $transaction->update(['status' => 'kedaluwarsa']);
            $transaction->bookingLapangan?->slots()->update(['status' => 'dibatalkan']);

            return 'kedaluwarsa';
        }, 3);
    }
}
