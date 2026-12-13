<?php

namespace App\Http\Controllers;

use App\Services\MidtransService;
use App\Services\PaymentExpiryService;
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

        // Tahap pertama hanya membaca/memperbarui data lokal. Pemanggilan Midtrans
        // dilakukan di luar transaksi database agar row lock tidak tertahan oleh jaringan.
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

            if (in_array($transaction->status, ['batal', 'kedaluwarsa', 'lunas'], true)) {
                throw ValidationException::withMessages([
                    'transaksi' => ['Transaksi sudah lunas, dibatalkan, atau kedaluwarsa.'],
                ]);
            }

            if (
                $transaction->status === 'menunggu_pembayaran'
                && $transaction->batas_bayar
                && $transaction->batas_bayar->isPast()
            ) {
                return ['expired' => true];
            }

            $paid = (float) $transaction->pembayaran()
                ->where('status', 'berhasil')
                ->sum('jumlah');

            // Sesi Snap yang sudah dibuat tidak boleh hanya diganti label metodenya.
            // Minta helper memeriksa status gateway terlebih dahulu.
            $activeSnap = $transaction->pembayaran()
                ->where('status', 'menunggu')
                ->whereIn('metode', ['bca', 'bni', 'qris'])
                ->whereNotNull('snap_token')
                ->latest('pembayaran_id')
                ->first();

            if ($activeSnap) {
                if ($activeSnap->metode === $data['metode']) {
                    return [
                        'expired' => false,
                        'payment' => $activeSnap,
                        'force_create_snap' => false,
                    ];
                }

                $switchLimit = max(0, (int) config('sibora.max_payment_method_switches', 3));
                if ((int) ($transaction->jumlah_pergantian_metode ?? 0) >= $switchLimit) {
                    return [
                        'expired' => false,
                        'switch_limit_reached' => true,
                        'switch_limit' => $switchLimit,
                        'switch_count' => (int) ($transaction->jumlah_pergantian_metode ?? 0),
                    ];
                }

                return [
                    'expired' => false,
                    'switch_required' => true,
                    'payment_id' => $activeSnap->pembayaran_id,
                ];
            }

            // Jika Snap Token belum ada, metode masih boleh diganti langsung.
            $pending = $transaction->pembayaran()
                ->where('status', 'menunggu')
                ->latest('pembayaran_id')
                ->first();

            $pendingOther = (float) $transaction->pembayaran()
                ->where('status', 'menunggu')
                ->when(
                    $pending,
                    fn ($query) => $query->where(
                        'pembayaran_id',
                        '!=',
                        $pending->pembayaran_id
                    )
                )
                ->sum('jumlah');

            $remaining = max(0, (float) $transaction->total_bayar - $paid - $pendingOther);
            $amount = isset($data['jumlah']) ? (float) $data['jumlah'] : $remaining;

            if ($amount <= 0 || $amount > $remaining) {
                throw ValidationException::withMessages([
                    'jumlah' => ['Jumlah pembayaran harus lebih dari 0 dan tidak melebihi sisa tagihan.'],
                ]);
            }

            if (abs($amount - round($amount)) > 0.001) {
                throw ValidationException::withMessages([
                    'jumlah' => ['Nominal pembayaran Rupiah harus berupa bilangan bulat.'],
                ]);
            }

            $switchingAwayFromCash = $pending
                && $pending->metode === 'cash'
                && $data['metode'] !== 'cash';

            if ($switchingAwayFromCash) {
                $switchLimit = max(0, (int) config('sibora.max_payment_method_switches', 3));
                if ((int) ($transaction->jumlah_pergantian_metode ?? 0) >= $switchLimit) {
                    return [
                        'expired' => false,
                        'switch_limit_reached' => true,
                        'switch_limit' => $switchLimit,
                        'switch_count' => (int) ($transaction->jumlah_pergantian_metode ?? 0),
                    ];
                }
            }

            if ($pending) {
                $pending->update([
                    'metode' => $data['metode'],
                    'jumlah' => round($amount, 2),
                ]);
                if ($switchingAwayFromCash) {
                    $transaction->increment('jumlah_pergantian_metode');
                }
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
                'force_create_snap' => false,
            ];
        });

        if (!empty($result['switch_limit_reached'])) {
            return response()->json([
                'message' => 'Batas penggantian metode pembayaran sudah tercapai. Silakan lanjutkan metode pembayaran yang terakhir dipilih.',
                'jumlah_pergantian_metode' => $result['switch_count'],
                'maksimal_pergantian_metode' => $result['switch_limit'],
            ], 409);
        }

        if ($result['expired']) {
            // Deadline hanya memicu verifikasi. Jangan melepas slot atau mengubah
            // status menjadi kedaluwarsa sebelum status Midtrans dipastikan aman.
            $latestStatus = app(PaymentExpiryService::class)->processTransaction($transaksi);
            $fresh = Transaksi::with('pembayaran')->findOrFail($transaksi);

            if ($latestStatus === 'lunas') {
                return response()->json([
                    'message' => 'Pembayaran sudah berhasil diverifikasi. Tidak perlu membuat pembayaran baru.',
                    'data' => $fresh,
                ], 409);
            }

            if ($latestStatus === 'kedaluwarsa') {
                return response()->json([
                    'message' => 'Batas pembayaran telah berakhir dan slot sudah dilepas.',
                    'data' => $fresh,
                ], 409);
            }

            return response()->json([
                'message' => 'Batas waktu telah tercapai. SIBORA sedang memastikan status pembayaran sebelumnya; slot tetap ditahan sampai verifikasi selesai.',
                'data' => $fresh,
            ], 409);
        }

        $forceCreateSnap = (bool) ($result['force_create_snap'] ?? false);

        if (!empty($result['switch_required'])) {
            // Penggantian ke CASH juga didukung, tetapi helper wajib membatalkan
            // Snap session/Core API transaction dan memverifikasi status terminal.
            $switchResult = $this->preparePendingSnapMethodChange(
                $transaksi,
                (int) $result['payment_id'],
                $data
            );

            if ($switchResult instanceof \Illuminate\Http\JsonResponse) {
                return $switchResult;
            }

            $payment = $switchResult['payment'];
            $forceCreateSnap = (bool) $switchResult['force_create_snap'];
        } else {
            $payment = $result['payment'];
        }

        $payment->load('transaksi');
        $transaction = $payment->transaksi;

        // Gunakan kembali Snap Token jika metode tidak berubah. Jika Snap belum
        // pernah membentuk transaksi gateway, helper mengosongkan token lama agar
        // token baru dengan order_id yang sama menggantikannya di Midtrans.
        if (
            !$forceCreateSnap
            && $payment->metode !== 'cash'
            && filled($payment->snap_token)
        ) {
            return response()->json([
                'message' => 'Sesi pembayaran aktif ditemukan.',
                'data' => $payment,
                'payment_gateway' => [
                    'provider' => 'midtrans',
                    'mode' => config('services.midtrans.is_production') ? 'production' : 'sandbox',
                    'snap_token' => $payment->snap_token,
                    'client_key' => config('services.midtrans.client_key'),
                    'order_id' => $payment->ref_gateway,
                    'reused' => true,
                ],
            ]);
        }

        if ($payment->metode === 'cash') {
            return response()->json([
                'message' => 'Pembayaran tunai dicatat. Silakan lakukan pembayaran kepada pengelola di lokasi.',
                'data' => $payment,
                'payment_gateway' => [
                    'provider' => 'manual',
                    'method' => 'cash',
                    'requires_manual_confirmation' => true,
                ],
            ]);
        }

        $grossAmount = (int) round((float) $payment->jumlah);
        if ($grossAmount < 1) {
            return response()->json(['message' => 'Nominal pembayaran tidak valid.'], 422);
        }

        // Order ID dibuat unik per percobaan pembayaran agar tidak bentrok antar database lokal
        // pada akun Midtrans Sandbox yang sama. Percobaan ulang memakai order_id yang sama.
        $orderId = $payment->ref_gateway
            ?: 'SIBORA-PAY-' . $payment->pembayaran_id . '-' . Str::upper(Str::random(6));
        $payment->update(['ref_gateway' => $orderId]);

        // Satu sumber kebenaran untuk SIBORA dan Midtrans: batas_bayar di database.
        // Midtrans meminta start_time dalam WIB (+0700), sedangkan SIBORA ditampilkan dalam WITA (+0800).
        $requestTime = now('Asia/Jakarta')->startOfSecond();
        $deadline = $transaction->batas_bayar;
        $remainingSeconds = $deadline
            ? $deadline->getTimestamp() - $requestTime->getTimestamp()
            : 0;

        // Gunakan durasi asli booking (created_at -> batas_bayar) agar transaksi lama
        // tetap konsisten dengan deadline yang sudah tersimpan. start_time absolut
        // + duration berakhir tepat pada batas_bayar, tidak dihitung ulang dari klik Snap.
        $transactionCreatedAt = $transaction->created_at;
        $expiryDurationSeconds = ($deadline && $transactionCreatedAt)
            ? $deadline->getTimestamp() - $transactionCreatedAt->getTimestamp()
            : 0;
        $durationMinutes = (int) round($expiryDurationSeconds / 60);

        if ($remainingSeconds < 300 || $durationMinutes < 5 || $durationMinutes > 10080) {
            return response()->json([
                'message' => 'Sisa waktu atau rentang batas pembayaran tidak memenuhi ketentuan Midtrans (minimal 5 menit). SIBORA tidak membuat sesi baru agar masa berlaku gateway tidak melewati batas booking.',
            ], 422);
        }

        $expiryStartTime = $deadline->copy()
            ->subMinutes($durationMinutes)
            ->setTimezone('Asia/Jakarta');

        $nameParts = preg_split('/\\s+/', trim($transaction->nama_penyewa), 2);
        $customerFirstName = $nameParts[0] ?: 'Pelanggan';
        $customerLastName = $nameParts[1] ?? '';

        $enabledPayment = [
            'bca' => 'bca_va',
            'bni' => 'bni_va',
            'qris' => 'other_qris',
        ];

        $appOrigin = rtrim($request->getSchemeAndHttpHost() ?: (string) config('app.url'), '/');
        $finishUrl = $appOrigin
            . '/pembayaran-hasil.html?transaksi_id='
            . $transaction->transaksi_id
            . '&snap_success=1';

        $params = [
            'transaction_details' => [
                'order_id' => $orderId,
                'gross_amount' => $grossAmount,
            ],
            'item_details' => [[
                'id' => 'SIBORA-' . $transaction->transaksi_id,
                'price' => $grossAmount,
                'quantity' => 1,
                'name' => 'Tagihan SIBORA ' . $transaction->kode_booking,
            ]],
            'customer_details' => array_filter([
                'first_name' => $customerFirstName,
                'last_name' => $customerLastName,
                'email' => $transaction->email_penyewa,
                'phone' => ($transaction->no_hp_penyewa && $transaction->no_hp_penyewa !== '-')
                    ? $transaction->no_hp_penyewa
                    : null,
            ], fn ($value) => $value !== null && $value !== ''),
            'enabled_payments' => [$enabledPayment[$payment->metode]],
            'callbacks' => [
                'finish' => $finishUrl,
                'error' => $finishUrl,
                'unfinish' => $appOrigin . '/pembayaran.html?transaksi_id=' . $transaction->transaksi_id,
            ],
            // Jangan mengirim page_expiry terpisah: Midtrans memprioritaskan
            // page_expiry untuk halaman Snap. Satu expiry absolut di sini mengatur
            // halaman Snap sekaligus instruksi pembayaran VA/QRIS sampai batas_bayar.
            'expiry' => [
                'start_time' => $expiryStartTime->format('Y-m-d H:i:s O'),
                'unit' => 'minute',
                'duration' => $durationMinutes,
            ],
        ];

        try {
            $midtrans = app(MidtransService::class);
            $snapToken = $midtrans->createSnapToken($params);

            DB::transaction(function () use ($payment, $transaction, $snapToken) {
                $lockedTransaction = Transaksi::whereKey($transaction->transaksi_id)
                    ->lockForUpdate()
                    ->firstOrFail();
                $lockedPayment = Pembayaran::whereKey($payment->pembayaran_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (
                    $lockedPayment->status !== 'menunggu'
                    || $lockedTransaction->status !== 'menunggu_pembayaran'
                    || !$lockedTransaction->batas_bayar
                    || $lockedTransaction->batas_bayar->isPast()
                ) {
                    throw new \RuntimeException('Batas booking berubah atau sudah berakhir saat Snap Token dibuat.');
                }

                // Jangan pernah menggeser batas_bayar saat Snap dibuat/dibuka ulang.
                $lockedPayment->update(['snap_token' => $snapToken]);
            });
        } catch (\Throwable $e) {
            if (
                !$payment->snap_token
                && str_contains(strtolower($e->getMessage()), 'order_id has already been taken')
            ) {
                $payment->update(['ref_gateway' => null]);
            }

            // Jangan tandai gagal: request Snap dapat gagal di sisi jaringan setelah
            // Midtrans menerima pembuatan token. Biarkan percobaan menunggu agar dapat
            // diperiksa/dicoba ulang dengan order_id yang sama secara aman.
            Log::error('Gagal membuat transaksi Midtrans Snap.', [
                'pembayaran_id' => $payment->pembayaran_id,
                'transaksi_id' => $transaction->transaksi_id,
                'error_class' => get_class($e),
                'error_code' => $e->getCode(),
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'Gagal menyiapkan sesi pembayaran Midtrans. Status percobaan tetap disimpan agar aman untuk dicoba kembali. Silakan coba lagi.',
            ], 502);
        }

        return response()->json([
            'message' => 'Snap Token berhasil dibuat.',
            'data' => $payment->fresh()->load('transaksi'),
            'payment_gateway' => [
                'provider' => 'midtrans',
                'mode' => config('services.midtrans.is_production') ? 'production' : 'sandbox',
                'snap_token' => $snapToken,
                'client_key' => config('services.midtrans.client_key'),
                'order_id' => $orderId,
                'reused' => false,
                'expiry' => [
                    'start_time_wib' => $expiryStartTime->format('Y-m-d H:i:s O'),
                    'duration_minutes' => $durationMinutes,
                    'deadline_wita' => $deadline->copy()->setTimezone('Asia/Makassar')->toIso8601String(),
                ],
            ],
        ]);
    }

    /**
     * Mengganti metode pada sesi Snap yang sudah mempunyai token.
     *
     * Ada dua jalur aman:
     * 1. Status 404: belum ada channel yang dipilih, sehingga token baru boleh
     *    dibuat memakai order_id yang sama. Midtrans akan membatalkan token lama.
     * 2. Status pending: minta Midtrans expire, lalu wajib membaca status ulang.
     *    Percobaan baru hanya dibuat setelah status lama benar-benar terminal.
     */
    private function preparePendingSnapMethodChange(
        int $transactionId,
        int $paymentId,
        array $data
    ): array|\Illuminate\Http\JsonResponse {
        $transaction = Transaksi::findOrFail($transactionId);
        $switchLimit = max(0, (int) config('sibora.max_payment_method_switches', 3));
        $switchingToCash = $data['metode'] === 'cash';

        if ((int) ($transaction->jumlah_pergantian_metode ?? 0) >= $switchLimit) {
            return response()->json([
                'message' => 'Batas penggantian metode pembayaran sudah tercapai. Silakan lanjutkan metode pembayaran yang terakhir dipilih.',
                'jumlah_pergantian_metode' => (int) ($transaction->jumlah_pergantian_metode ?? 0),
                'maksimal_pergantian_metode' => $switchLimit,
            ], 409);
        }

        $remainingSeconds = $transaction->batas_bayar
            ? $transaction->batas_bayar->getTimestamp() - now(config('app.timezone'))->getTimestamp()
            : 0;

        // Metode online baru membutuhkan minimal 5 menit sesuai batas Midtrans.
        // Peralihan ke CASH tidak membuat Snap baru, sehingga boleh selama deadline
        // booking masih berlaku dan transaksi online lama berhasil ditutup.
        if (!$switchingToCash && $remainingSeconds < 300) {
            return response()->json([
                'message' => 'Sisa waktu kurang dari 5 menit. Metode online baru tidak dibuat agar masa berlaku gateway tidak melewati batas booking. Anda masih dapat memilih CASH selama booking belum kedaluwarsa.',
            ], 409);
        }
        if ($remainingSeconds <= 0) {
            return response()->json([
                'message' => 'Batas waktu booking telah berakhir. Metode pembayaran tidak dapat diganti.',
            ], 409);
        }

        $payment = Pembayaran::whereKey($paymentId)->firstOrFail();
        if (!in_array($payment->metode, ['bca', 'bni', 'qris'], true) || !$payment->ref_gateway) {
            return response()->json([
                'message' => 'Sesi pembayaran sebelumnya tidak valid untuk diganti.',
            ], 409);
        }

        $midtrans = app(MidtransService::class);
        $notCreatedYet = false;

        try {
            $remote = $midtrans->getTransactionStatus($payment->ref_gateway);
        } catch (\Throwable $error) {
            if ($this->isMidtransNotFound($error)) {
                $notCreatedYet = true;
                $remote = null;
            } else {
                Log::warning('Gagal memeriksa status sebelum mengganti metode pembayaran.', [
                    'transaksi_id' => $transactionId,
                    'pembayaran_id' => $paymentId,
                    'order_id' => $payment->ref_gateway,
                    'midtrans_environment' => config('services.midtrans.is_production') ? 'production' : 'sandbox',
                    'error_class' => get_class($error),
                    'error_code' => $error->getCode(),
                    'error' => $error->getMessage(),
                ]);

                return response()->json([
                    'message' => 'SIBORA belum dapat memastikan status pembayaran sebelumnya di Midtrans. Metode belum diganti agar tidak terjadi pembayaran ganda. Coba kembali setelah beberapa saat.',
                ], 502);
            }
        }

        $gatewayStatus = '';
        $fraudStatus = '';

        // Get Status 404 berarti channel Core API belum terbentuk. Jika pelanggan
        // beralih ke CASH, batalkan Snap session memakai token agar popup/token lama
        // tidak dapat digunakan kembali. Setelah itu, cek Core API sekali lagi untuk
        // menutup kemungkinan pelanggan memilih channel tepat pada waktu bersamaan.
        if ($notCreatedYet && $switchingToCash && filled($payment->snap_token)) {
            try {
                $sessionCancellation = $midtrans->cancelSnapSession($payment->snap_token);
            } catch (\Throwable $cancelSessionError) {
                Log::warning('Gagal membatalkan Snap session sebelum berpindah ke CASH.', [
                    'transaksi_id' => $transactionId,
                    'pembayaran_id' => $paymentId,
                    'order_id' => $payment->ref_gateway,
                    'error_class' => get_class($cancelSessionError),
                    'error_code' => $cancelSessionError->getCode(),
                    'error' => $cancelSessionError->getMessage(),
                ]);

                return response()->json([
                    'message' => 'Sesi Snap lama belum dapat dibatalkan. Metode belum diganti agar pelanggan tidak masih dapat membayar melalui instruksi lama.',
                ], 409);
            }

            if ($sessionCancellation['status'] === 'in_progress') {
                // Midtrans menyatakan sesi sedang diproses. Jangan menganggapnya aman
                // hanya karena Get Status sebelumnya sempat 404.
                try {
                    $remote = $midtrans->getTransactionStatus($payment->ref_gateway);
                    $notCreatedYet = false;
                } catch (\Throwable $statusError) {
                    Log::notice('Snap session sedang diproses tetapi status Core API belum tersedia.', [
                        'transaksi_id' => $transactionId,
                        'pembayaran_id' => $paymentId,
                        'error_code' => $statusError->getCode(),
                        'error' => $statusError->getMessage(),
                    ]);
                    return response()->json([
                        'message' => 'Midtrans sedang memproses sesi pembayaran lama. Metode CASH belum dapat diaktifkan. Tutup popup dan coba kembali setelah status tersedia.',
                    ], 409);
                }
            } elseif (in_array($sessionCancellation['status'], ['cancelled', 'already_cancelled', 'not_found'], true)) {
                // Cancel Session sukses/idempotent atau token tidak ditemukan. Tetap
                // lakukan Get Status untuk memastikan tidak ada Core API transaction.
                try {
                    $remote = $midtrans->getTransactionStatus($payment->ref_gateway);
                    $notCreatedYet = false;
                } catch (\Throwable $statusError) {
                    if ($this->isMidtransNotFound($statusError)) {
                        $notCreatedYet = true;
                        $remote = null;
                    } else {
                        return response()->json([
                            'message' => 'Snap session sudah ditutup, tetapi SIBORA belum dapat memverifikasi status Core API. Metode belum diganti. Coba kembali.',
                        ], 502);
                    }
                }
            } else {
                return response()->json([
                    'message' => 'Midtrans belum mengonfirmasi pembatalan sesi Snap. Metode CASH belum diaktifkan.',
                ], 409);
            }
        }

        if (!$notCreatedYet) {
            $validationError = $this->validateMidtransStatusResponse($remote, $payment);
            if ($validationError) {
                return $validationError;
            }

            $gatewayStatus = strtolower((string) ($remote->transaction_status ?? ''));
            $fraudStatus = strtolower((string) ($remote->fraud_status ?? ''));

            if ($this->isSuccessfulMidtransStatus($gatewayStatus, $fraudStatus)) {
                $this->markPaymentSuccessfulFromMidtrans($paymentId);
                return response()->json([
                    'message' => 'Pembayaran sebelumnya ternyata sudah berhasil di Midtrans. Metode tidak diganti; status transaksi SIBORA telah diperbarui.',
                    'already_paid' => true,
                ], 409);
            }

            if ($gatewayStatus === 'pending') {
                try {
                    if ($switchingToCash) {
                        $midtrans->cancelTransaction($payment->ref_gateway);
                    } else {
                        $midtrans->expireTransaction($payment->ref_gateway);
                    }
                } catch (\Throwable $closeError) {
                    // Hasil Cancel/Expire tidak dianggap final sebelum Get Status.
                    Log::notice('Permintaan penutupan transaksi saat mengganti metode tidak memberikan respons sukses.', [
                        'transaksi_id' => $transactionId,
                        'pembayaran_id' => $paymentId,
                        'target_method' => $data['metode'],
                        'error_class' => get_class($closeError),
                        'error_code' => $closeError->getCode(),
                        'error' => $closeError->getMessage(),
                    ]);
                }

                try {
                    $remote = $midtrans->getTransactionStatus($payment->ref_gateway);
                } catch (\Throwable $statusError) {
                    Log::warning('Tidak dapat memverifikasi hasil Cancel/Expire sebelum mengganti metode.', [
                        'transaksi_id' => $transactionId,
                        'pembayaran_id' => $paymentId,
                        'target_method' => $data['metode'],
                        'error_class' => get_class($statusError),
                        'error_code' => $statusError->getCode(),
                        'error' => $statusError->getMessage(),
                    ]);

                    return response()->json([
                        'message' => 'Midtrans belum memberikan status akhir untuk pembayaran sebelumnya. Metode belum diganti. Silakan periksa kembali beberapa saat lagi.',
                    ], 409);
                }

                $validationError = $this->validateMidtransStatusResponse($remote, $payment);
                if ($validationError) {
                    return $validationError;
                }

                $gatewayStatus = strtolower((string) ($remote->transaction_status ?? ''));
                $fraudStatus = strtolower((string) ($remote->fraud_status ?? ''));

                if ($this->isSuccessfulMidtransStatus($gatewayStatus, $fraudStatus)) {
                    $this->markPaymentSuccessfulFromMidtrans($paymentId);
                    return response()->json([
                        'message' => 'Pembayaran sebelumnya berhasil saat proses penggantian metode. Metode tidak diganti; status SIBORA telah diperbarui.',
                        'already_paid' => true,
                    ], 409);
                }
            }

            $terminalStatuses = ['expire', 'cancel', 'deny', 'failure'];
            if (
                !in_array($gatewayStatus, $terminalStatuses, true)
                && !($gatewayStatus === 'capture' && $fraudStatus === 'deny')
            ) {
                return response()->json([
                    'message' => 'Pembayaran sebelumnya masih aktif di Midtrans. Metode belum diganti untuk mencegah dua pembayaran berjalan bersamaan.',
                    'gateway_status' => $gatewayStatus ?: 'unknown',
                ], 409);
            }
        }

        $switchResult = DB::transaction(function () use (
            $transactionId,
            $paymentId,
            $data,
            $notCreatedYet,
            $switchLimit,
            $switchingToCash
        ) {
            $transaction = Transaksi::whereKey($transactionId)
                ->lockForUpdate()
                ->firstOrFail();
            $lockedPayment = Pembayaran::whereKey($paymentId)
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($transaction->status, ['batal', 'kedaluwarsa', 'lunas'], true)) {
                return ['error' => 'Transaksi sudah tidak dapat menerima pembayaran baru.'];
            }

            if ($transaction->batas_bayar && $transaction->batas_bayar->isPast()) {
                return ['error' => 'Batas pembayaran telah berakhir. Metode tidak diganti.'];
            }

            if ((int) ($transaction->jumlah_pergantian_metode ?? 0) >= $switchLimit) {
                return ['error' => 'Batas penggantian metode pembayaran sudah tercapai. Lanjutkan metode terakhir atau buat booking baru setelah transaksi berakhir.'];
            }

            if ($lockedPayment->status === 'berhasil') {
                return ['error' => 'Pembayaran sebelumnya sudah berhasil. Muat ulang status transaksi.'];
            }

            // Cegah dua permintaan penggantian yang berjalan bersamaan membuat
            // dua percobaan baru untuk transaksi yang sama.
            $otherPending = $transaction->pembayaran()
                ->where('status', 'menunggu')
                ->where('pembayaran_id', '!=', $paymentId)
                ->latest('pembayaran_id')
                ->first();

            if ($otherPending) {
                if (
                    $otherPending->metode === $data['metode']
                    && $otherPending->snap_token
                ) {
                    return [
                        'payment' => $otherPending,
                        'force_create_snap' => false,
                    ];
                }

                return ['error' => 'Percobaan pembayaran lain sedang diproses. Muat ulang halaman sebelum mengganti metode.'];
            }

            if ($notCreatedYet && $lockedPayment->status === 'menunggu') {
                // Snap belum membentuk Core API transaction. Jika target CASH, Snap
                // session sudah dibatalkan oleh token endpoint di atas. Jika target
                // online lain, token lama diganti oleh token baru dengan order_id sama.
                $lockedPayment->update([
                    'metode' => $data['metode'],
                    'snap_token' => null,
                    'ref_gateway' => $switchingToCash ? null : $lockedPayment->ref_gateway,
                ]);
                $transaction->increment('jumlah_pergantian_metode');

                return [
                    'payment' => $lockedPayment->fresh(),
                    'force_create_snap' => !$switchingToCash,
                    'switch_count' => (int) $transaction->fresh()->jumlah_pergantian_metode,
                ];
            }

            // Percobaan lama telah berstatus terminal di Midtrans. Simpan jejaknya,
            // lalu buat row baru; target CASH tidak mempunyai order_id/Snap Token.
            $paid = (float) $transaction->pembayaran()
                ->where('status', 'berhasil')
                ->sum('jumlah');
            $pendingOtherAmount = (float) $transaction->pembayaran()
                ->where('status', 'menunggu')
                ->where('pembayaran_id', '!=', $paymentId)
                ->sum('jumlah');
            $remaining = max(0, (float) $transaction->total_bayar - $paid - $pendingOtherAmount);
            $amount = isset($data['jumlah']) ? (float) $data['jumlah'] : $remaining;

            if ($amount <= 0 || $amount > $remaining || abs($amount - round($amount)) > 0.001) {
                return ['error' => 'Sisa tagihan tidak valid untuk membuat percobaan pembayaran baru. Muat ulang status transaksi.'];
            }

            $lockedPayment->update([
                'status' => 'gagal',
                'waktu_bayar' => null,
            ]);

            $newPayment = Pembayaran::create([
                'transaksi_id' => $transaction->transaksi_id,
                'metode' => $data['metode'],
                'ref_gateway' => null,
                'snap_token' => null,
                'jumlah' => round($amount, 2),
                'status' => 'menunggu',
                'waktu_bayar' => null,
            ]);
            $transaction->increment('jumlah_pergantian_metode');

            return [
                'payment' => $newPayment,
                'force_create_snap' => !$switchingToCash,
                'switch_count' => (int) $transaction->fresh()->jumlah_pergantian_metode,
            ];
        });

        if (!empty($switchResult['error'])) {
            return response()->json(['message' => $switchResult['error']], 409);
        }

        return $switchResult;
    }

    private function isMidtransNotFound(\Throwable $error): bool
    {
        return (int) $error->getCode() === 404;
    }

    private function validateMidtransStatusResponse(
        object $remote,
        Pembayaran $payment
    ): ?\Illuminate\Http\JsonResponse {
        $remoteOrderId = (string) ($remote->order_id ?? '');
        $grossAmountRaw = (string) ($remote->gross_amount ?? '');

        if ($remoteOrderId !== $payment->ref_gateway || $grossAmountRaw === '') {
            return response()->json([
                'message' => 'Data status dari Midtrans tidak cocok dengan transaksi SIBORA.',
            ], 422);
        }

        if (abs((float) $grossAmountRaw - (float) $payment->jumlah) > 0.01) {
            return response()->json([
                'message' => 'Nominal status Midtrans tidak sesuai dengan tagihan SIBORA.',
            ], 422);
        }

        if (isset($remote->currency) && strtoupper((string) $remote->currency) !== 'IDR') {
            return response()->json([
                'message' => 'Mata uang status Midtrans tidak sesuai.',
            ], 422);
        }

        $signature = (string) ($remote->signature_key ?? '');
        $secret = (string) config('services.midtrans.signature_secret');
        if ($signature !== '' && $secret !== '') {
            $expectedSignature = hash(
                'sha512',
                $remoteOrderId . (string) ($remote->status_code ?? '') . $grossAmountRaw . $secret
            );

            if (!hash_equals($expectedSignature, strtolower($signature))) {
                return response()->json([
                    'message' => 'Signature pada status Midtrans tidak valid.',
                ], 403);
            }
        }

        return null;
    }

    private function isSuccessfulMidtransStatus(string $gatewayStatus, string $fraudStatus): bool
    {
        return $gatewayStatus === 'settlement'
            || ($gatewayStatus === 'capture' && in_array($fraudStatus, ['', 'accept'], true));
    }

    private function markPaymentSuccessfulFromMidtrans(int $paymentId): void
    {
        DB::transaction(function () use ($paymentId) {
            $paymentSnapshot = Pembayaran::findOrFail($paymentId);
            $transaction = Transaksi::whereKey($paymentSnapshot->transaksi_id)
                ->lockForUpdate()
                ->firstOrFail();
            $payment = Pembayaran::whereKey($paymentId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($payment->status !== 'dikembalikan') {
                $payment->update([
                    'status' => 'berhasil',
                    'waktu_bayar' => $payment->waktu_bayar ?: now(),
                ]);
            }

            $this->syncTransactionPaymentStatus($transaction);
        });
    }


    /**
     * Konfirmasi pembayaran tunai hanya dapat dilakukan admin/pengelola
     * yang berwenang atas transaksi tersebut.
     */
    public function confirmCash(Request $request, int $pembayaran)
    {
        $user = $this->requireRole('admin', 'pengelola');

        $payment = DB::transaction(function () use ($user, $pembayaran) {
            $paymentSnapshot = Pembayaran::findOrFail($pembayaran);
            $transaction = Transaksi::whereKey($paymentSnapshot->transaksi_id)
                ->lockForUpdate()
                ->firstOrFail();
            $payment = Pembayaran::whereKey($pembayaran)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless(
                $this->canSeeTransaction($user, $transaction),
                403,
                'Anda tidak berwenang mengonfirmasi pembayaran transaksi ini.'
            );

            abort_unless(
                $payment->metode === 'cash',
                422,
                'Hanya pembayaran CASH yang dapat dikonfirmasi secara manual.'
            );

            // Permintaan berulang tidak membuat pembayaran tercatat dua kali.
            if ($payment->status === 'berhasil') {
                return $payment->fresh()->load('transaksi');
            }

            if ($payment->status !== 'menunggu') {
                abort(409, 'Pembayaran ini tidak lagi menunggu konfirmasi.');
            }

            if (in_array($transaction->status, ['batal', 'kedaluwarsa', 'lunas'], true)) {
                abort(409, 'Transaksi tidak dapat dikonfirmasi pada status saat ini.');
            }

            if ($transaction->batas_bayar && $transaction->batas_bayar->isPast()) {
                abort(409, 'Batas waktu pembayaran telah lewat.');
            }

            $payment->update([
                'status' => 'berhasil',
                'waktu_bayar' => now(),
                'ref_gateway' => $payment->ref_gateway
                    ?: 'CASH-PAY-' . $payment->pembayaran_id,
            ]);

            $this->syncTransactionPaymentStatus($transaction);

            return $payment->fresh()->load('transaksi');
        });

        return response()->json([
            'message' => 'Pembayaran tunai berhasil dikonfirmasi.',
            'data' => $payment,
        ]);
    }


    /**
     * Memeriksa status transaksi langsung ke Midtrans.
     * Dipanggil saat pengguna meminta pemeriksaan status atau timer mencapai nol.
     */
    public function refreshMidtransStatus(Request $request, int $transaksi)
    {
        $user = $request->user();
        $transaction = Transaksi::with('pembayaran')->findOrFail($transaksi);

        abort_unless(
            (int) $transaction->user_id === (int) $user->user_id
                || $user->role === 'admin',
            403,
            'Anda tidak dapat memeriksa pembayaran transaksi ini.'
        );

        if (in_array($transaction->status, ['batal', 'kedaluwarsa', 'lunas'], true)) {
            return response()->json([
                'message' => 'Status transaksi sudah final.',
                'data' => $transaction->fresh()->load('bookingLapangan.lapangan', 'sewaPeralatan.peralatan', 'pembayaran'),
            ]);
        }

        $deadlinePassed = $transaction->batas_bayar
            && $transaction->batas_bayar->isPast();

        if ($deadlinePassed) {
            $processedStatus = app(PaymentExpiryService::class)->processTransaction($transaksi);
            $fresh = Transaksi::with('bookingLapangan.lapangan', 'sewaPeralatan.peralatan', 'pembayaran')
                ->findOrFail($transaksi);

            return response()->json([
                'message' => match ($processedStatus) {
                    'lunas' => 'Pembayaran berhasil diverifikasi.',
                    'kedaluwarsa' => 'Pembayaran kedaluwarsa dan slot telah dilepas.',
                    'dp' => 'Pembayaran sebagian terdeteksi. Booking tetap ditahan untuk penanganan petugas.',
                    default => 'SIBORA masih memverifikasi status gateway. Slot tetap ditahan sampai hasilnya dipastikan.',
                },
                'gateway_status' => $processedStatus,
                'data' => $fresh,
            ], $processedStatus === 'menunggu_pembayaran' ? 202 : 200);
        }

        $payment = $transaction->pembayaran()
            ->where('status', 'menunggu')
            ->whereIn('metode', ['bca', 'bni', 'qris'])
            ->whereNotNull('ref_gateway')
            ->latest('pembayaran_id')
            ->first();

        if (!$payment) {
            return response()->json([
                'message' => 'Tidak ada pembayaran online yang sedang menunggu.',
                'data' => Transaksi::with('bookingLapangan.lapangan', 'sewaPeralatan.peralatan', 'pembayaran')->findOrFail($transaksi),
            ]);
        }

        $midtrans = app(MidtransService::class);

        try {
            $remote = $midtrans->getTransactionStatus($payment->ref_gateway);
        } catch (\Throwable $error) {
            // 404 sebelum deadline adalah kondisi normal saat Snap masih dibuka
            // tetapi pelanggan belum memilih metode pembayaran.
            if ((int) $error->getCode() === 404) {
                return response()->json([
                    'message' => 'Sesi Snap masih tersedia dan belum ada channel pembayaran yang dipilih.',
                    'data' => Transaksi::with('bookingLapangan.lapangan', 'sewaPeralatan.peralatan', 'pembayaran')->findOrFail($transaksi),
                    'gateway_status' => 'not_created_yet',
                ]);
            }

            Log::warning('Gagal memeriksa status transaksi ke Midtrans.', [
                'transaksi_id' => $transaksi,
                'pembayaran_id' => $payment->pembayaran_id,
                'error_class' => get_class($error),
                'error_code' => $error->getCode(),
                'error' => $error->getMessage(),
            ]);

            return response()->json([
                'message' => 'Status Midtrans belum dapat diperiksa. Silakan coba kembali.',
            ], 502);
        }

        $gatewayStatus = strtolower((string) ($remote->transaction_status ?? ''));

        // Status API Midtrans adalah komunikasi server-ke-server yang diotorisasi
        // dengan Server Key. Tetap cocokkan order ID, nominal, mata uang, dan signature
        // bila signature_key disediakan oleh respons status.
        $remoteOrderId = (string) ($remote->order_id ?? '');
        $grossAmountRaw = (string) ($remote->gross_amount ?? '');
        if ($remoteOrderId !== $payment->ref_gateway || $grossAmountRaw === '') {
            return response()->json([
                'message' => 'Data status dari Midtrans tidak cocok dengan transaksi SIBORA.',
            ], 422);
        }

        if (abs((float) $grossAmountRaw - (float) $payment->jumlah) > 0.01) {
            return response()->json([
                'message' => 'Nominal status Midtrans tidak sesuai dengan tagihan SIBORA.',
            ], 422);
        }

        if (isset($remote->currency) && strtoupper((string) $remote->currency) !== 'IDR') {
            return response()->json([
                'message' => 'Mata uang status Midtrans tidak sesuai.',
            ], 422);
        }

        $signature = (string) ($remote->signature_key ?? '');
        $secret = (string) config('services.midtrans.signature_secret');
        if ($signature !== '' && $secret !== '') {
            $expectedSignature = hash(
                'sha512',
                $remoteOrderId
                    . (string) ($remote->status_code ?? '')
                    . $grossAmountRaw
                    . $secret
            );

            if (!hash_equals($expectedSignature, strtolower($signature))) {
                return response()->json([
                    'message' => 'Signature pada status Midtrans tidak valid.',
                ], 403);
            }
        }

        $remoteFraudStatus = strtolower((string) ($remote->fraud_status ?? ''));
        $paymentStatus = match ($gatewayStatus) {
            'settlement' => 'berhasil',
            'capture' => in_array($remoteFraudStatus, ['', 'accept'], true)
                ? 'berhasil'
                : ($remoteFraudStatus === 'deny' ? 'gagal' : 'menunggu'),
            'pending' => 'menunggu',
            'deny', 'cancel', 'expire', 'failure' => 'gagal',
            'refund' => 'dikembalikan',
            default => null,
        };

        if ($paymentStatus !== null) {
            DB::transaction(function () use ($payment, $paymentStatus) {
                $lockedTransaction = Transaksi::whereKey($payment->transaksi_id)
                    ->lockForUpdate()
                    ->firstOrFail();
                $lockedPayment = Pembayaran::whereKey($payment->pembayaran_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($lockedPayment->status === 'berhasil' && $paymentStatus !== 'dikembalikan') {
                    return;
                }
                if ($lockedPayment->status === 'dikembalikan' && $paymentStatus !== 'dikembalikan') {
                    return;
                }
                if ($lockedPayment->status === 'gagal' && $paymentStatus === 'menunggu') {
                    return;
                }

                $lockedPayment->update([
                    'status' => $paymentStatus,
                    'waktu_bayar' => match ($paymentStatus) {
                        'berhasil' => $lockedPayment->waktu_bayar ?: now(),
                        'dikembalikan' => $lockedPayment->waktu_bayar,
                        default => null,
                    },
                ]);

                $this->syncTransactionPaymentStatus($lockedTransaction);
            });
        }

        return response()->json([
            'message' => 'Status pembayaran berhasil disinkronkan dengan Midtrans.',
            'gateway_status' => $gatewayStatus ?: 'unknown',
            'data' => Transaksi::with('bookingLapangan.lapangan', 'sewaPeralatan.peralatan', 'pembayaran')->findOrFail($transaksi),
        ]);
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
            $paymentStatus
        ) {
            $paymentId = Pembayaran::where('ref_gateway', $data['order_id'])
                ->value('pembayaran_id');
            $paymentSnapshot = Pembayaran::findOrFail($paymentId);
            $transaction = Transaksi::whereKey($paymentSnapshot->transaksi_id)
                ->lockForUpdate()
                ->firstOrFail();
            $payment = Pembayaran::whereKey($paymentId)
                ->lockForUpdate()
                ->firstOrFail();

            // Notifikasi settlement duplikat tidak boleh mengubah waktu bayar.
            if ($payment->status === 'berhasil' && $paymentStatus === 'berhasil') {
                return $payment->fresh();
            }

            // Abaikan notifikasi lama yang datang setelah pembayaran berhasil.
            // Refund adalah transisi yang sah dan tetap harus diproses.
            if (
                $payment->status === 'berhasil'
                && $paymentStatus !== 'dikembalikan'
            ) {
                return $payment->fresh();
            }

            // Abaikan notifikasi pending yang datang setelah gagal/refund,
            // serta notifikasi selain refund yang datang setelah refund.
            if (
                ($payment->status === 'gagal' && $paymentStatus === 'menunggu')
                || ($payment->status === 'dikembalikan' && $paymentStatus !== 'dikembalikan')
            ) {
                return $payment->fresh();
            }

            $payment->update([
                'status' => $paymentStatus,
                'waktu_bayar' => match ($paymentStatus) {
                    'berhasil' => now(),
                    // Simpan waktu pembayaran awal untuk jejak audit refund.
                    'dikembalikan' => $payment->waktu_bayar,
                    default => null,
                },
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
        } else {
            // Status pending tidak otomatis kedaluwarsa hanya karena waktu habis.
            // PaymentExpiryService yang memverifikasi gateway sebelum melepas slot.
            $status = 'menunggu_pembayaran';
        }

        $transaction->update([
            'status' => $status,
        ]);
    }
}
