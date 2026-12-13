<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AuthorizesSiboraRoles;
use App\Models\BookingLapangan;
use App\Models\JadwalSlot;
use App\Models\Lapangan;
use App\Models\Pembatalan;
use App\Models\Pembayaran;
use App\Models\Peralatan;
use App\Models\SewaPeralatan;
use App\Models\Transaksi;
use App\Services\TransactionService;
use App\Services\MidtransService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class BookingController extends Controller
{
    use AuthorizesSiboraRoles;

    public function bookVenue(Request $request, TransactionService $transactions)
    {
        $user = $request->user();
        abort_unless(
            $user && $user->role === 'pelanggan',
            403,
            'Booking fasilitas hanya tersedia untuk akun pelanggan.'
        );
        $data = $request->validate([
            'lapangan_id' => ['required', 'integer', 'exists:lapangan,lapangan_id'],
            'tanggal' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'jam_mulai' => ['required', 'date_format:H:i'],
            'durasi_jam' => ['required', 'integer', 'min:1', 'max:12'],
            'nama_penyewa' => ['required', 'string', 'max:120'],
            'no_hp_penyewa' => ['nullable', 'string', 'max:30'],
            'email_penyewa' => ['required', 'email:rfc', 'max:190'],
            'catatan' => ['nullable', 'string', 'max:2000'],
        ]);

        $result = DB::transaction(function () use ($data, $user, $transactions) {
            // Mengunci baris lapangan membuat proses cek benturan berurutan untuk lapangan yang sama.
            $venue = Lapangan::where('status', 'aktif')->whereKey($data['lapangan_id'])->lockForUpdate()->firstOrFail();
            $start = Carbon::createFromFormat('Y-m-d H:i', $data['tanggal'].' '.$data['jam_mulai']);
            $end = $start->copy()->addHours((int) $data['durasi_jam']);
            $opening = Carbon::parse($data['tanggal'].' '.$venue->jam_buka);
            $closing = Carbon::parse($data['tanggal'].' '.$venue->jam_tutup);

            if ($start->lt($opening) || $end->gt($closing) || !$end->gt($start)) {
                throw ValidationException::withMessages(['jam_mulai' => ['Waktu booking harus berada dalam jam operasional lapangan.']]);
            }
            if ($start->isPast()) {
                throw ValidationException::withMessages(['jam_mulai' => ['Waktu booking tidak boleh sudah lewat.']]);
            }

            $overlap = BookingLapangan::where('lapangan_id', $venue->lapangan_id)
                ->whereDate('tanggal', $data['tanggal'])
                ->whereTime('jam_mulai', '<', $end->format('H:i:s'))
                ->whereTime('jam_selesai', '>', $start->format('H:i:s'))
                ->whereHas('transaksi', fn ($q) => $q->blockingReservation())
                ->exists();
            if ($overlap) {
                throw ValidationException::withMessages(['jam_mulai' => ['Slot tersebut telah dipesan. Silakan pilih waktu lain.']]);
            }

            $price = (float) $venue->harga_per_jam;
            $subtotal = round($price * (int) $data['durasi_jam'], 2);
            $transaction = $transactions->createHeader($user, $data, $subtotal);
            $booking = BookingLapangan::create([
                'transaksi_id' => $transaction->transaksi_id,
                'lapangan_id' => $venue->lapangan_id,
                'tanggal' => $data['tanggal'],
                'jam_mulai' => $start->format('H:i:s'),
                'jam_selesai' => $end->format('H:i:s'),
                'durasi_jam' => $data['durasi_jam'],
                'harga_per_jam' => $price,
                'subtotal' => $subtotal,
            ]);
            JadwalSlot::create([
                'lapangan_id' => $venue->lapangan_id,
                'booking_id' => $booking->booking_id,
                'tanggal' => $data['tanggal'],
                'jam_mulai' => $start->format('H:i:s'),
                'jam_selesai' => $end->format('H:i:s'),
                'status' => 'dipesan',
            ]);
            return $transaction;
        }, 3);

        return response()->json(['message' => 'Booking berhasil dibuat. Silakan lanjutkan pembayaran.', 'data' => $result->load('bookingLapangan.lapangan', 'pembayaran')], 201);
    }

    public function rentEquipment(Request $request, TransactionService $transactions)
    {
        $user = $request->user();
        abort_unless(
            $user && $user->role === 'pelanggan',
            403,
            'Penyewaan peralatan hanya tersedia untuk akun pelanggan.'
        );

        $data = $request->validate([
            'tanggal_sewa' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'waktu_mulai' => ['required', 'date_format:H:i'],
            'durasi_jam' => ['required', 'integer', 'min:1', 'max:24'],
            'items' => ['required', 'array', 'min:1', 'max:15'],
            'items.*.peralatan_id' => ['required', 'integer', 'distinct', 'exists:peralatan,peralatan_id'],
            'items.*.jumlah' => ['required', 'integer', 'min:1', 'max:100'],
            'nama_penyewa' => ['required', 'string', 'max:120'],
            'no_hp_penyewa' => ['nullable', 'string', 'max:30'],
            'email_penyewa' => ['required', 'email:rfc', 'max:190'],
            'catatan' => ['nullable', 'string', 'max:2000'],
        ]);

        $start = Carbon::createFromFormat('Y-m-d H:i', $data['tanggal_sewa'].' '.$data['waktu_mulai']);
        $end = $start->copy()->addHours((int) $data['durasi_jam']);
        if ($start->isPast() || $end->format('Y-m-d') !== $start->format('Y-m-d')) {
            throw ValidationException::withMessages(['waktu_mulai' => ['Waktu sewa harus berada pada waktu mendatang dan selesai pada hari yang sama.']]);
        }

        $transaction = DB::transaction(function () use ($data, $user, $transactions, $start, $end) {
            $ids = collect($data['items'])->pluck('peralatan_id')->map(fn ($id) => (int) $id)->sort()->values();
            $items = Peralatan::whereIn('peralatan_id', $ids)->where('status', 'aktif')->orderBy('peralatan_id')->lockForUpdate()->get()->keyBy('peralatan_id');
            if ($items->count() !== $ids->count()) {
                throw ValidationException::withMessages(['items' => ['Satu atau lebih peralatan tidak tersedia.']]);
            }
            if ($items->pluck('pengelola_id')->unique()->count() > 1) {
                throw ValidationException::withMessages(['items' => ['Dalam satu transaksi, peralatan harus berasal dari pengelola yang sama.']]);
            }

            $subtotal = 0.0;
            foreach ($data['items'] as $line) {
                $equipment = $items->get((int) $line['peralatan_id']);
                $used = SewaPeralatan::where('peralatan_id', $equipment->peralatan_id)
                    ->whereDate('tanggal_sewa', $data['tanggal_sewa'])
                    ->whereTime('waktu_mulai', '<', $end->format('H:i:s'))
                    ->whereTime('waktu_selesai', '>', $start->format('H:i:s'))
                    ->whereHas('transaksi', fn ($q) => $q->blockingReservation())
                    ->sum('jumlah');
                if ((int) $used + (int) $line['jumlah'] > (int) $equipment->stok) {
                    throw ValidationException::withMessages(['items' => ["Stok {$equipment->nama} tidak cukup pada waktu yang dipilih."]]);
                }
                $subtotal += (float) $equipment->harga_per_jam * (int) $line['jumlah'] * (int) $data['durasi_jam'];
            }

            $headerData = [
                'nama_penyewa' => $data['nama_penyewa'],
                'no_hp_penyewa' => trim((string) ($data['no_hp_penyewa'] ?? '')) ?: ($user->profile?->no_hp ?? '-'),
                'email_penyewa' => $data['email_penyewa'], 'catatan' => $data['catatan'] ?? null,
            ];
            $transaction = $transactions->createHeader($user, $headerData, round($subtotal, 2));
            foreach ($data['items'] as $line) {
                $equipment = $items->get((int) $line['peralatan_id']);
                $lineSubtotal = round((float) $equipment->harga_per_jam * (int) $line['jumlah'] * (int) $data['durasi_jam'], 2);
                SewaPeralatan::create([
                    'transaksi_id' => $transaction->transaksi_id,
                    'peralatan_id' => $equipment->peralatan_id,
                    'jumlah' => $line['jumlah'],
                    'tanggal_sewa' => $data['tanggal_sewa'],
                    'waktu_mulai' => $start->format('H:i:s'),
                    'waktu_selesai' => $end->format('H:i:s'),
                    'durasi_jam' => $data['durasi_jam'],
                    'harga_per_jam' => $equipment->harga_per_jam,
                    'subtotal' => $lineSubtotal,
                ]);
            }
            return $transaction;
        }, 3);

        return response()->json(['message' => 'Permintaan sewa peralatan berhasil dibuat. Silakan lanjutkan pembayaran.', 'data' => $transaction->load('sewaPeralatan.peralatan', 'pembayaran')], 201);
    }

    public function history(Request $request)
    {
        $rows = Transaksi::with(['bookingLapangan.lapangan', 'sewaPeralatan.peralatan', 'pembayaran', 'pembatalan'])
            ->where('user_id', $request->user()->user_id)->orderByDesc('created_at')->paginate(15);
        return response()->json($rows);
    }

    public function show(Request $request, int $transaksi)
    {
        $row = Transaksi::with(['bookingLapangan.lapangan', 'sewaPeralatan.peralatan', 'pembayaran', 'pembatalan', 'user.profile'])
            ->findOrFail($transaksi);
        abort_unless($this->canSeeTransaction($request->user(), $row), 403, 'Transaksi ini tidak dapat diakses oleh akun Anda.');

        // Sisa waktu dihitung di server. Kirim presisi milidetik agar browser dapat
        // mengoreksi waktu tempuh request dan mengurangi selisih hitung mundur.
        $serverNow = now(config('app.timezone', 'Asia/Makassar'));
        $deadline = $row->batas_bayar;
        $serverNowEpochMs = ((int) $serverNow->format('U')) * 1000
            + intdiv((int) $serverNow->format('u'), 1000);
        $deadlineEpochMs = $deadline
            ? ((int) $deadline->format('U')) * 1000 + intdiv((int) $deadline->format('u'), 1000)
            : null;
        $remainingMs = $deadlineEpochMs !== null
            ? max(0, $deadlineEpochMs - $serverNowEpochMs)
            : null;

        $row->setAttribute('payment_server_now', $serverNow->toIso8601String());
        $row->setAttribute('payment_server_now_epoch_ms', $serverNowEpochMs);
        $row->setAttribute('payment_deadline_epoch_ms', $deadlineEpochMs);
        $row->setAttribute('payment_remaining_milliseconds', $remainingMs);
        $row->setAttribute(
            'payment_remaining_seconds',
            $remainingMs !== null ? $remainingMs / 1000 : null
        );

        return response()->json(['data' => $row]);
    }

    public function cancel(Request $request, int $transaksi, MidtransService $midtrans)
    {
        $user = $request->user();
        $data = $request->validate([
            'alasan' => ['nullable', 'string', 'min:5', 'max:2000'],
        ]);

        $snapshot = Transaksi::with('pembayaran')->findOrFail($transaksi);
        abort_unless(
            $this->canSeeTransaction($user, $snapshot),
            403,
            'Transaksi ini tidak dapat dibatalkan oleh akun Anda.'
        );

        if (in_array($snapshot->status, ['batal', 'kedaluwarsa'], true)) {
            throw ValidationException::withMessages([
                'transaksi' => ['Transaksi ini sudah dibatalkan atau kedaluwarsa.'],
            ]);
        }

        // Sebelum membatalkan booking, pastikan semua pembayaran online yang masih
        // menunggu benar-benar tidak dapat dibayar lagi di Midtrans. Jangan hanya
        // mengubah status lokal karena VA/QRIS lama dapat tetap aktif.
        $gatewayResults = [];
        $pendingPayments = $snapshot->pembayaran->where('status', 'menunggu');

        foreach ($pendingPayments as $payment) {
            if ($payment->metode === 'cash') {
                $gatewayResults[(int) $payment->pembayaran_id] = 'terminal';
                continue;
            }

            if (!in_array($payment->metode, ['bca', 'bni', 'qris'], true)) {
                $gatewayResults[(int) $payment->pembayaran_id] = 'terminal';
                continue;
            }

            // Snap token yang belum menghasilkan channel pembayaran dapat
            // mengembalikan 404 dari Get Status; belum ada instruksi yang aktif.
            if (!$payment->ref_gateway) {
                $gatewayResults[(int) $payment->pembayaran_id] = 'not_created';
                continue;
            }

            try {
                $gatewayState = $this->readVerifiedMidtransState($midtrans, $payment);

                // Jika Snap token sudah ada tetapi pelanggan belum memilih channel,
                // Core API dapat mengembalikan 404. Batalkan Snap session token juga
                // agar halaman lama tidak dapat dibuka lagi setelah booking dibatalkan.
                if ($gatewayState === 'not_created' && filled($payment->snap_token)) {
                    try {
                        $sessionResult = $midtrans->cancelSnapSession((string) $payment->snap_token);
                    } catch (Throwable $sessionError) {
                        Log::warning('Gagal membatalkan Snap session saat pembatalan booking.', [
                            'transaksi_id' => $snapshot->transaksi_id,
                            'pembayaran_id' => $payment->pembayaran_id,
                            'error_class' => get_class($sessionError),
                            'error_code' => $sessionError->getCode(),
                            'error' => $sessionError->getMessage(),
                        ]);

                        return response()->json([
                            'message' => 'Sesi Snap lama belum dapat dibatalkan. Booking belum dibatalkan agar pembayaran lama tidak tetap aktif.',
                        ], 409);
                    }

                    if ($sessionResult['status'] === 'in_progress') {
                        $gatewayState = $this->readVerifiedMidtransState($midtrans, $payment);
                        if ($gatewayState === 'not_created') {
                            return response()->json([
                                'message' => 'Midtrans menyatakan Snap session masih diproses, tetapi status transaksi belum tersedia. Booking belum dibatalkan demi keamanan.',
                            ], 409);
                        }
                    } elseif (in_array($sessionResult['status'], ['cancelled', 'already_cancelled', 'not_found'], true)) {
                        $gatewayState = $this->readVerifiedMidtransState($midtrans, $payment);
                    } else {
                        return response()->json([
                            'message' => 'Midtrans belum mengonfirmasi penutupan Snap session. Booking belum dibatalkan.',
                        ], 409);
                    }
                }

                if ($gatewayState === 'pending') {
                    try {
                        // Pembatalan eksplisit pelanggan memakai Cancel API, bukan
                        // Expire API. Status tetap harus diverifikasi sesudahnya.
                        $midtrans->cancelTransaction((string) $payment->ref_gateway);
                    } catch (Throwable $cancelError) {
                        Log::notice('Permintaan cancel saat pembatalan booking tidak memberikan respons sukses.', [
                            'transaksi_id' => $snapshot->transaksi_id,
                            'pembayaran_id' => $payment->pembayaran_id,
                            'error_class' => get_class($cancelError),
                            'error_code' => $cancelError->getCode(),
                            'error' => $cancelError->getMessage(),
                        ]);
                    }

                    $gatewayState = $this->readVerifiedMidtransState($midtrans, $payment);
                }

                if ($gatewayState === 'pending' || $gatewayState === 'unknown') {
                    return response()->json([
                        'message' => 'Status pembayaran masih aktif atau belum dapat dipastikan di Midtrans. Booking belum dibatalkan agar instruksi pembayaran lama tidak tetap aktif.',
                        'gateway_status' => $gatewayState,
                    ], 409);
                }

                $gatewayResults[(int) $payment->pembayaran_id] = $gatewayState;
            } catch (Throwable $error) {
                Log::warning('Gagal memastikan status Midtrans sebelum pembatalan booking.', [
                    'transaksi_id' => $snapshot->transaksi_id,
                    'pembayaran_id' => $payment->pembayaran_id,
                    'order_id' => $payment->ref_gateway,
                    'error_class' => get_class($error),
                    'error_code' => $error->getCode(),
                    'error' => $error->getMessage(),
                ]);

                return response()->json([
                    'message' => 'SIBORA belum dapat memastikan status pembayaran di Midtrans. Booking belum dibatalkan demi mencegah pembayaran ganda. Silakan coba kembali.',
                ], 502);
            }
        }

        $result = DB::transaction(function () use ($user, $transaksi, $data, $gatewayResults) {
            $transaction = Transaksi::whereKey($transaksi)->lockForUpdate()->firstOrFail();
            abort_unless(
                $this->canSeeTransaction($user, $transaction),
                403,
                'Transaksi ini tidak dapat dibatalkan oleh akun Anda.'
            );

            if (in_array($transaction->status, ['batal', 'kedaluwarsa'], true)) {
                throw ValidationException::withMessages([
                    'transaksi' => ['Transaksi ini sudah dibatalkan atau kedaluwarsa.'],
                ]);
            }

            if ($transaction->pembatalan()->exists()) {
                throw ValidationException::withMessages([
                    'transaksi' => ['Permohonan pembatalan untuk transaksi ini sudah tercatat.'],
                ]);
            }

            foreach ($gatewayResults as $paymentId => $gatewayState) {
                $payment = Pembayaran::where('transaksi_id', $transaction->transaksi_id)
                    ->whereKey($paymentId)
                    ->lockForUpdate()
                    ->first();

                // Webhook mungkin sudah memperbarui status saat pemeriksaan gateway.
                // Jangan menimpa pembayaran yang sudah berhasil.
                if (!$payment || $payment->status !== 'menunggu') {
                    continue;
                }

                if ($gatewayState === 'success') {
                    $payment->update([
                        'status' => 'berhasil',
                        'waktu_bayar' => $payment->waktu_bayar ?: now(),
                    ]);
                } else {
                    $payment->update([
                        'status' => 'gagal',
                        'waktu_bayar' => null,
                    ]);
                }
            }

            $paid = (float) $transaction->pembayaran()
                ->where('status', 'berhasil')
                ->sum('jumlah');

            $cancellation = Pembatalan::create([
                'transaksi_id' => $transaction->transaksi_id,
                'dibatalkan_oleh' => $user->user_id,
                'alasan' => trim((string) ($data['alasan'] ?? '')) ?: 'Dibatalkan oleh pelanggan',
                'status_refund' => $paid > 0 ? 'menunggu' : 'tidak_berlaku',
                'jumlah_refund' => $paid,
                'tanggal_batal' => now(),
            ]);

            $transaction->update(['status' => 'batal']);
            $transaction->bookingLapangan?->slots()->update(['status' => 'dibatalkan']);

            return [
                'transaction' => $transaction->fresh()->load('pembatalan', 'pembayaran'),
                'cancellation' => $cancellation,
                'paid' => $paid,
            ];
        }, 3);

        $message = $result['paid'] > 0
            ? 'Booking berhasil dibatalkan. Pembayaran yang sudah diterima tercatat sebagai permohonan refund dan perlu diproses oleh admin/pengelola.'
            : 'Booking berhasil dibatalkan. Slot telah dilepas dan instruksi pembayaran yang masih menunggu sudah ditutup atau dipastikan belum terbentuk.';

        return response()->json([
            'message' => $message,
            'data' => $result['transaction'],
            'refund' => [
                'status' => $result['cancellation']->status_refund,
                'jumlah' => $result['paid'],
            ],
        ]);
    }

    /**
     * Membaca status Midtrans dan memvalidasi identitas, nominal, mata uang,
     * serta signature sebelum status dipakai untuk memutuskan pembatalan.
     * Hasil: success, pending, terminal, not_created, atau unknown.
     */
    private function readVerifiedMidtransState(MidtransService $midtrans, Pembayaran $payment): string
    {
        try {
            $remote = $midtrans->getTransactionStatus((string) $payment->ref_gateway);
        } catch (Throwable $error) {
            if ((int) $error->getCode() === 404) {
                return 'not_created';
            }
            throw new RuntimeException('Status Midtrans tidak dapat dibaca.', (int) $error->getCode(), $error);
        }

        $orderId = (string) ($remote->order_id ?? '');
        $grossAmount = (string) ($remote->gross_amount ?? '');
        if ($orderId !== (string) $payment->ref_gateway || $grossAmount === '') {
            throw new RuntimeException('Identitas transaksi pada respons Midtrans tidak cocok.');
        }

        if (abs((float) $grossAmount - (float) $payment->jumlah) > 0.01) {
            throw new RuntimeException('Nominal transaksi pada respons Midtrans tidak cocok.');
        }

        if (isset($remote->currency) && strtoupper((string) $remote->currency) !== 'IDR') {
            throw new RuntimeException('Mata uang transaksi pada respons Midtrans tidak cocok.');
        }

        $signature = (string) ($remote->signature_key ?? '');
        $secret = (string) config('services.midtrans.signature_secret');
        if ($signature !== '' && $secret !== '') {
            $expected = hash(
                'sha512',
                $orderId . (string) ($remote->status_code ?? '') . $grossAmount . $secret
            );
            if (!hash_equals($expected, strtolower($signature))) {
                throw new RuntimeException('Signature respons status Midtrans tidak valid.');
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
        if (in_array($status, ['expire', 'cancel', 'deny', 'failure', 'refund', 'partial_refund'], true)) {
            return 'terminal';
        }

        return 'unknown';
    }

    public function managementIndex(Request $request)
    {
        $user = $this->requireRole('admin', 'pengelola');
        $query = Transaksi::with(['user.profile', 'bookingLapangan.lapangan', 'sewaPeralatan.peralatan', 'pembayaran']);
        if ($user->role === 'pengelola') {
            $query->where(function ($q) use ($user) {
                $q->whereHas('bookingLapangan.lapangan.pengelola', fn ($p) => $p->where('user_id', $user->user_id))
                    ->orWhereHas('sewaPeralatan.peralatan.pengelola', fn ($p) => $p->where('user_id', $user->user_id));
            });
        }
        if ($request->filled('status')) $query->where('status', $request->string('status')->toString());
        if ($request->filled('tanggal')) $query->whereDate('created_at', $request->string('tanggal')->toString());
        if ($request->filled('search')) {
            $term = '%'.$request->string('search')->toString().'%';
            $query->where(fn ($q) => $q->where('kode_booking', 'like', $term)->orWhere('nama_penyewa', 'like', $term));
        }
        return response()->json($query->orderByDesc('created_at')->paginate(20));
    }
}
