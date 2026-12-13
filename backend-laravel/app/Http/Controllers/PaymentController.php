<?php

namespace App\Http\Controllers;

use App\Services\MidtransService;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Concerns\AuthorizesSiboraRoles;
use App\Models\Pembayaran;
use App\Models\Transaksi;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PaymentController extends Controller
{
    use AuthorizesSiboraRoles;


    public function store(Request $request, int $transaksi)
    {
        $data = $request->validate([
            'metode' => ['required', 'in:bca,bni,qris,cash'],
            'jumlah' => ['sometimes', 'numeric', 'min:1'],
        ]);

        $user = $request->user();

        // Buat atau gunakan kembali record pembayaran yang masih menunggu.
        $result = DB::transaction(function () use ($transaksi, $data, $user) {
            $transaction = Transaksi::whereKey($transaksi)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless(
                (int) $transaction->user_id === (int) $user->user_id
                    || $user->role === 'admin',
                403,
                'Anda tidak dapat membayar transaksi ini.'
            );

            if (in_array($transaction->status, [
                'batal',
                'kedaluwarsa',
                'lunas',
            ], true)) {
                throw ValidationException::withMessages([
                    'transaksi' => [
                        'Transaksi sudah lunas, dibatalkan, atau kedaluwarsa.'
                    ],
                ]);
            }

            if (
                $transaction->status === 'menunggu_pembayaran'
                && $transaction->batas_bayar
                && $transaction->batas_bayar->isPast()
            ) {
                return [
                    'expired' => true,
                    'payment' => null,
                ];
            }

            // Periksa pembayaran yang sudah berhasil.
            $paid = (float) $transaction->pembayaran()
                ->where('status', 'berhasil')
                ->sum('jumlah');

            // Apabila sudah ada sesi Snap aktif, gunakan kembali sesi tersebut.
            $activeSnap = $transaction->pembayaran()
                ->where('status', 'menunggu')
                ->whereNotNull('snap_token')
                ->latest('pembayaran_id')
                ->first();

            if ($activeSnap) {
                if ($activeSnap->metode !== $data['metode']) {
                    throw ValidationException::withMessages([
                        'metode' => [
                            'Sesi pembayaran sebelumnya masih aktif. '
                                . 'Selesaikan pembayaran tersebut terlebih dahulu.'
                        ],
                    ]);
                }

                return [
                    'expired' => false,
                    'payment' => $activeSnap,
                ];
            }

            // Cari pembayaran pending yang belum mempunyai Snap Token.
            $pending = $transaction->pembayaran()
                ->where('status', 'menunggu')
                ->latest('pembayaran_id')
                ->first();

            $pendingOther = $transaction->pembayaran()
                ->where('status', 'menunggu')
                ->when(
                    $pending,
                    fn($query) => $query->where(
                        'pembayaran_id',
                        '!=',
                        $pending->pembayaran_id
                    )
                )
                ->sum('jumlah');

            $remaining = max(
                0,
                (float) $transaction->total_bayar - $paid - (float) $pendingOther
            );

            $amount = isset($data['jumlah'])
                ? (float) $data['jumlah']
                : $remaining;

            if ($amount <= 0 || $amount > $remaining) {
                throw ValidationException::withMessages([
                    'jumlah' => [
                        'Jumlah pembayaran harus lebih dari 0 '
                            . 'dan tidak melebihi sisa tagihan.'
                    ],
                ]);
            }

            if (abs($amount - round($amount)) > 0.001) {
                throw ValidationException::withMessages([
                    'jumlah' => [
                        'Nominal pembayaran Rupiah harus berupa bilangan bulat.'
                    ],
                ]);
            }

            if ($pending) {
                // Masih aman mengganti metode karena Snap belum dibuat.
                $pending->update([
                    'metode' => $data['metode'],
                    'jumlah' => round($amount, 2),
                ]);

                $payment = $pending->fresh();
            } else {
                $payment = Pembayaran::create([
                    'transaksi_id' => $transaction->transaksi_id,
                    'metode' => $data['metode'],
                    'ref_gateway' => null,
                    'snap_token' => null,
                    'jumlah' => round($amount, 2),
                    'status' => 'menunggu',
                    'waktu_bayar' => null,
                ]);
            }

            return [
                'expired' => false,
                'payment' => $payment,
            ];
        });

        // Tangani transaksi yang sudah melewati batas pembayaran.
        if ($result['expired']) {
            Transaksi::whereKey($transaksi)
                ->where('status', 'menunggu_pembayaran')
                ->update(['status' => 'kedaluwarsa']);

            throw ValidationException::withMessages([
                'transaksi' => ['Batas waktu pembayaran telah lewat.'],
            ]);
        }

        $payment = $result['payment']->load('transaksi');
        $transaction = $payment->transaksi;

        // CASH tidak dikirim ke Midtrans.
        if ($payment->metode === 'cash') {
            return response()->json([
                'message' => 'Pembayaran tunai dicatat. '
                    . 'Silakan lakukan pembayaran kepada pengelola di lokasi.',
                'data' => $payment,
                'payment_gateway' => [
                    'provider' => 'manual',
                    'method' => 'cash',
                    'requires_manual_confirmation' => true,
                ],
            ]);
        }

        // Nominal Rupiah harus integer untuk Midtrans.
        $grossAmount = (int) round((float) $payment->jumlah);

        if ($grossAmount < 1) {
            return response()->json([
                'message' => 'Nominal pembayaran tidak valid.',
            ], 422);
        }

        // Order ID unik dan disimpan pada ref_gateway.
        $orderId = $payment->ref_gateway
            ?: 'SIBORA-PAY-' . $payment->pembayaran_id;

        $payment->update([
            'ref_gateway' => $orderId,
        ]);

        // Sesuaikan masa berlaku Snap dengan batas bayar SIBORA.
        $deadline = $transaction->batas_bayar;

        $remainingSeconds = $deadline
            ? $deadline->getTimestamp() - now()->getTimestamp()
            : 86400;

        if ($remainingSeconds < 300) {
            $payment->update(['status' => 'gagal']);

            return response()->json([
                'message' => 'Sisa waktu pembayaran kurang dari 5 menit. '
                    . 'Silakan buat transaksi baru.',
            ], 422);
        }

        $durationMinutes = (int) ceil($remainingSeconds / 60);

        // Data nama pelanggan.
        $nameParts = preg_split(
            '/\s+/',
            trim($transaction->nama_penyewa),
            2
        );

        $customerFirstName = $nameParts[0] ?: 'Pelanggan';
        $customerLastName = $nameParts[1] ?? '';

        // Mapping metode pembayaran SIBORA ke Midtrans.
        $enabledPayment = [
            'bca' => 'bca_va',
            'bni' => 'bni_va',
            'qris' => 'other_qris',
        ];

        $params = [
            'transaction_details' => [
                'order_id' => $orderId,
                'gross_amount' => $grossAmount,
            ],

            'item_details' => [
                [
                    'id' => 'SIBORA-' . $transaction->transaksi_id,
                    'price' => $grossAmount,
                    'quantity' => 1,
                    'name' => 'Tagihan SIBORA ' . $transaction->kode_booking,
                ],
            ],

            'customer_details' => [
                'first_name' => $customerFirstName,
                'last_name' => $customerLastName,
                'email' => $transaction->email_penyewa,
                'phone' => $transaction->no_hp_penyewa,
            ],

            'enabled_payments' => [
                $enabledPayment[$payment->metode],
            ],

            'expiry' => [
                'start_time' => now('Asia/Jakarta')
                    ->format('Y-m-d H:i:s O'),
                'unit' => 'minute',
                'duration' => $durationMinutes,
            ],
        ];

        try {
            // Membuat Snap Token melalui Midtrans SDK.
            $midtrans = app(MidtransService::class);

            $snapToken = $midtrans->createSnapToken($params);

            $payment->update([
                'snap_token' => $snapToken,
            ]);
        } catch (\Throwable $e) {
            Log::error('Gagal membuat transaksi Midtrans Snap.', [
                'pembayaran_id' => $payment->pembayaran_id,
                'transaksi_id' => $transaction->transaksi_id,
                'error' => $e->getMessage(),
            ]);

            $payment->update([
                'status' => 'gagal',
            ]);

            return response()->json([
                'message' => 'Gagal membuat sesi pembayaran Midtrans. '
                    . 'Silakan coba kembali.',
            ], 502);
        }

        return response()->json([
            'message' => 'Snap Token berhasil dibuat.',
            'data' => $payment->fresh()->load('transaksi'),
            'payment_gateway' => [
                'provider' => 'midtrans',
                'mode' => config('services.midtrans.is_production')
                    ? 'production'
                    : 'sandbox',
                'snap_token' => $snapToken,
                'client_key' => config('services.midtrans.client_key'),
                'order_id' => $orderId,
            ],
        ]);
    }


    public function mockConfirm(Request $request, int $pembayaran)
    {
        abort_unless(app()->environment('local'), 404, 'Endpoint demo hanya tersedia di environment local.');
        $user = $request->user();
        $result = DB::transaction(function () use ($user, $pembayaran) {
            $payment = Pembayaran::whereKey($pembayaran)->lockForUpdate()->firstOrFail();
            $transaction = Transaksi::whereKey($payment->transaksi_id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $transaction->user_id === (int) $user->user_id || $user->role === 'admin', 403);
            if ($payment->status === 'berhasil') {
                throw ValidationException::withMessages(['pembayaran' => ['Pembayaran ini sudah dikonfirmasi.']]);
            }
            if ($transaction->status === 'batal' || $transaction->status === 'kedaluwarsa') {
                throw ValidationException::withMessages(['transaksi' => ['Transaksi tidak lagi dapat dibayar.']]);
            }
            if ($transaction->batas_bayar && $transaction->batas_bayar->isPast()) {
                return ['expired' => true, 'payment' => null];
            }
            $payment->update([
                'status' => 'berhasil',
                'waktu_bayar' => now(),
                'ref_gateway' => $payment->ref_gateway ?: 'MOCK-' . $payment->pembayaran_id . '-' . Str::upper(Str::random(8)),
            ]);
            $paid = (float) $transaction->pembayaran()->where('status', 'berhasil')->sum('jumlah');
            $transaction->update(['status' => $paid >= (float) $transaction->total_bayar ? 'lunas' : 'dp']);
            return ['expired' => false, 'payment' => $payment->fresh()->load('transaksi')];
        });
        if ($result['expired']) {
            Transaksi::whereKey(Pembayaran::findOrFail($pembayaran)->transaksi_id)->where('status', 'menunggu_pembayaran')->update(['status' => 'kedaluwarsa']);
            throw ValidationException::withMessages(['transaksi' => ['Batas waktu pembayaran telah lewat.']]);
        }
        return response()->json(['message' => 'Pembayaran demo berhasil dikonfirmasi.', 'data' => $result['payment']]);
    }


    public function webhook(Request $request)
    {
        $secret = (string) config('services.midtrans.signature_secret');

        if ($secret === '') {
            return response()->json([
                'message' => 'Midtrans Signature Secret Key belum dikonfigurasi.',
            ], 503);
        }

        $data = $request->validate([
            'order_id' => ['required', 'string', 'max:50'],
            'status_code' => ['required', 'string', 'max:10'],
            'gross_amount' => ['required', 'numeric'],
            'signature_key' => ['required', 'string', 'size:128'],
            'transaction_status' => ['required', 'string', 'max:30'],
            'fraud_status' => ['nullable', 'string', 'max:30'],
            'currency' => ['nullable', 'string', 'max:3'],
        ]);

        // Gunakan nilai gross_amount asli dari request untuk menghitung signature.
        $grossAmountRaw = (string) $request->input('gross_amount');

        // Verifikasi Signature Secret Key resmi Midtrans.
        $expectedSignature = hash(
            'sha512',
            $data['order_id']
                . $data['status_code']
                . $grossAmountRaw
                . $secret
        );

        if (!hash_equals(
            $expectedSignature,
            strtolower($data['signature_key'])
        )) {
            return response()->json([
                'message' => 'Signature notifikasi Midtrans tidak valid.',
            ], 403);
        }

        // Cari pembayaran berdasarkan order_id SIBORA.
        $payment = Pembayaran::where('ref_gateway', $data['order_id'])
            ->first();

        if (!$payment) {
            return response()->json([
                'message' => 'Pembayaran tidak ditemukan.',
            ], 404);
        }

        // Pastikan nominal dan mata uang sesuai.
        $expectedAmount = number_format(
            (float) $payment->jumlah,
            2,
            '.',
            ''
        );

        $receivedAmount = number_format(
            (float) $grossAmountRaw,
            2,
            '.',
            ''
        );

        if ($expectedAmount !== $receivedAmount) {
            return response()->json([
                'message' => 'Nominal notifikasi tidak sesuai dengan pembayaran SIBORA.',
            ], 422);
        }

        if (
            isset($data['currency'])
            && strtoupper($data['currency']) !== 'IDR'
        ) {
            return response()->json([
                'message' => 'Mata uang transaksi tidak sesuai.',
            ], 422);
        }

        $gatewayStatus = strtolower($data['transaction_status']);
        $fraudStatus = strtolower($data['fraud_status'] ?? '');

        // Pemetaan status Midtrans ke status database SIBORA.
        $paymentStatus = match ($gatewayStatus) {
            'settlement' => 'berhasil',

            'capture' => (
                $fraudStatus === ''
                || $fraudStatus === 'accept'
            ) ? 'berhasil' : (
                $fraudStatus === 'deny' ? 'gagal' : 'menunggu'
            ),

            'pending' => 'menunggu',

            'deny', 'cancel', 'expire', 'failure' => 'gagal',

            'refund' => 'dikembalikan',

            default => null,
        };

        // Status yang belum dipetakan tidak mengubah database.
        if ($paymentStatus === null) {
            return response()->json([
                'message' => 'Status notifikasi belum memerlukan perubahan.',
            ]);
        }

        // Status sukses harus mempunyai status_code 200.
        if (
            $paymentStatus === 'berhasil'
            && (string) $data['status_code'] !== '200'
        ) {
            return response()->json([
                'message' => 'Kode status transaksi berhasil tidak valid.',
            ], 422);
        }

        // Proses dengan database transaction dan row locking.
        $result = DB::transaction(function () use (
            $data,
            $paymentStatus,
            $gatewayStatus
        ) {
            $payment = Pembayaran::whereKey(
                Pembayaran::where('ref_gateway', $data['order_id'])
                    ->value('pembayaran_id')
            )->lockForUpdate()->firstOrFail();

            $transaction = Transaksi::whereKey($payment->transaksi_id)
                ->lockForUpdate()
                ->firstOrFail();

            // Jangan menurunkan status pembayaran yang sudah berhasil.
            if (
                $payment->status === 'berhasil'
                && $paymentStatus !== 'berhasil'
            ) {
                return $payment->fresh();
            }

            // Abaikan notifikasi pending yang datang terlambat.
            if (
                in_array($payment->status, ['gagal', 'dikembalikan'], true)
                && $paymentStatus === 'menunggu'
            ) {
                return $payment->fresh();
            }

            $payment->update([
                'status' => $paymentStatus,
                'waktu_bayar' => $paymentStatus === 'berhasil'
                    ? now()
                    : null,
            ]);

            $this->syncTransactionPaymentStatus($transaction);

            return $payment->fresh()->load('transaksi');
        });

        return response()->json([
            'message' => 'Notifikasi pembayaran Midtrans berhasil diproses.',
            'data' => $result,
        ]);
    }

    private function syncTransactionPaymentStatus(
        Transaksi $transaction
    ): void {
        // Jangan mengaktifkan kembali transaksi yang sudah dibatalkan
        // atau kedaluwarsa.
        if (in_array($transaction->status, ['batal', 'kedaluwarsa'], true)) {
            return;
        }

        $paid = (float) $transaction->pembayaran()
            ->where('status', 'berhasil')
            ->sum('jumlah');

        $total = (float) $transaction->total_bayar;

        if ($paid >= $total) {
            $status = 'lunas';
        } elseif ($paid > 0) {
            $status = 'dp';
        } elseif (
            $transaction->batas_bayar
            && $transaction->batas_bayar->isPast()
        ) {
            $status = 'kedaluwarsa';
        } else {
            $status = 'menunggu_pembayaran';
        }

        $transaction->update([
            'status' => $status,
        ]);
    }
}
