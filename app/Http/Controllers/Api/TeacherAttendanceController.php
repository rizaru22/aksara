<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Absensi;
use App\Models\AttendanceCorrection;
use App\Models\HariLibur;
use App\Models\JadwalPresensiHarian;
use App\Models\PengajuanIzin;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\TeacherAttendanceRejectedNotification;
use App\Notifications\TeacherAttendanceCorrectionResultNotification;
use App\Services\HaversineService;
use App\Services\SchoolActivityService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class TeacherAttendanceController extends Controller
{
    private const DEFAULT_GPS_ACCURACY_METERS = 40;

    /**
     * Mengambil batas akurasi GPS yang berlaku untuk seluruh presensi masuk/pulang.
     * Nilai diutamakan dari pengaturan database agar admin dapat menyesuaikan per sekolah,
     * lalu fallback ke config/aksara.php untuk lingkungan yang belum mempunyai data setting.
     */
    private function maxGpsAccuracyMeters(): int
    {
        $configured = Setting::value('attendance_gps_accuracy_meters');
        if ($configured !== null && $configured !== '') {
            return max(1, min(100, (int) $configured));
        }

        return max(1, min(100, (int) config('aksara.gps_accuracy.attendance_meters', self::DEFAULT_GPS_ACCURACY_METERS)));
    }

    /**
     * Batas GPS yang dipakai untuk finalisasi jurnal, agar fitur jurnal dapat punya nilai berbeda
     * dari absensi harian jika sekolah membutuhkannya.
     */
    private function journalMaxGpsAccuracyMeters(): int
    {
        $configured = Setting::value('journal_gps_accuracy_meters');
        if ($configured !== null && $configured !== '') {
            return max(1, min(100, (int) $configured));
        }

        return max(1, min(100, (int) config('aksara.gps_accuracy.journal_meters', $this->maxGpsAccuracyMeters())));
    }

    /**
     * Endpoint GET /api/v1/teacher/attendance/today.
     * Mengembalikan status presensi hari ini, jadwal masuk, status hari libur, serta batas validasi GPS.
     * Data ini dipakai UI dashboard untuk menentukan apakah tombol absen masuk/pulang aktif.
     */
    public function today(Request $request, SchoolActivityService $activities)
    {
        $now = now(config('app.timezone'));
        $activityStatus = $activities->statusForDate($now);
        $attendance = Absensi::query()
            ->where('user_id', $request->user()->id)
            ->whereDate('tanggal', $now->toDateString())
            ->with(['corrections' => fn ($query) => $query->latest()->select('id', 'absensi_id', 'session', 'reason', 'status', 'review_note', 'created_at')])
            ->first();
        $approvedLeave = $this->approvedLeaveForDate($request->user(), $now);
        $holiday = $this->holidayForDate($now);
        if (! $holiday && $now->isSunday()) {
            $holiday = (object) ['nama' => 'Hari Minggu', 'jenis' => 'MINGGU'];
        }
        $checkInStart = $this->checkInStartAt($now);
        $checkInAvailable = ! $activityStatus['attendance_disabled']
            && ! $holiday
            && ! $approvedLeave
            && ! $attendance?->jam_masuk
            && $now->greaterThanOrEqualTo($checkInStart);

        return response()->json([
            'data' => $attendance,
            'approved_leave' => $approvedLeave ? [
                'tanggal_mulai' => $approvedLeave->tanggal_mulai,
                'tanggal_selesai' => $approvedLeave->tanggal_selesai,
            ] : null,
            'holiday' => $holiday,
            'activity_suspension' => $activityStatus,
            'check_in_available' => $checkInAvailable,
            'check_in_opens_at' => $checkInStart->format('H:i'),
            'check_in_seconds_until' => max(0, $checkInStart->getTimestamp() - $now->getTimestamp()),
            'gps_accuracy_limit_meters' => $this->maxGpsAccuracyMeters(),
            'journal_gps_accuracy_limit_meters' => $this->journalMaxGpsAccuracyMeters(),
        ]);
    }

    /**
     * Endpoint POST /api/v1/teacher/attendance/location-check.
     * Fungsi ini adalah preflight verification untuk mengecek GPS dan geofence sebelum upload foto.
     * Tujuannya untuk memberi feedback cepat ke frontend, apakah lokasi valid, dekat sekolah, atau masuk mode non-strict.
     */
    public function verifyLocation(Request $request, HaversineService $distance)
    {
        $validated = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy' => ['required', 'numeric', 'min:0', 'max:'.$this->maxGpsAccuracyMeters()],
            'action' => ['nullable', 'in:check-in,check-out'],
        ]);

        $now = now(config('app.timezone'));
        app(SchoolActivityService::class)->assertEnabled('attendance', $now);
        $action = $validated['action'] ?? 'check-in';
        if ($this->holidayForDate($now) || $now->isSunday()) {
            throw ValidationException::withMessages(['location' => 'Presensi dinonaktifkan hari ini karena merupakan hari libur.']);
        }
        $attendance = Absensi::query()->where('user_id', $request->user()->id)
            ->whereDate('tanggal', $now->toDateString())->first();
        if ($action === 'check-out' && (! $attendance?->jam_masuk || $attendance?->jam_pulang)) {
            throw ValidationException::withMessages(['attendance' => 'Absen pulang hanya tersedia setelah absen masuk tercatat dan sebelum absen pulang dilakukan.']);
        }
        if ($this->approvedLeaveForDate($request->user(), $now)
            && ($action === 'check-in' || ! $attendance?->jam_masuk)) {
            throw ValidationException::withMessages(['location' => 'Presensi dinonaktifkan karena izin/cuti Anda disetujui hari ini.']);
        }
        if ($action === 'check-in' && $now->lessThan($this->checkInStartAt($now))) {
            throw ValidationException::withMessages([
                'attendance' => 'Absen masuk baru dapat dilakukan mulai pukul '.$this->checkInStartAt($now)->format('H:i').'.',
            ]);
        }

        $geo = $this->geofence($distance, (float) $validated['latitude'], (float) $validated['longitude']);
        return response()->json([
            'within' => $geo['within'],
            'distance_meters' => $geo['distance'],
            'radius_meters' => $geo['radius'],
            'accuracy_meters' => (float) $validated['accuracy'],
            'accepted' => $geo['accepted'],
            'strict_mode' => filter_var(Setting::value('is_geofence_strict', false), FILTER_VALIDATE_BOOLEAN),
            // 'gps_accuracy_limit_meters' => $this->maxGpsAccuracyMeters(),
            // 'journal_gps_accuracy_limit_meters' => $this->journalMaxGpsAccuracyMeters(),
        ]);
    }

    /**
     * Endpoint POST /api/v1/teacher/attendance/check-in.
     * Menyimpan data absensi masuk beserta foto, liveness, koordinat, dan akurasi GPS.
     * Proses ini memvalidasi geofence, jadwal, izin, dan riwayat absensi untuk hari yang sama.
     */
    public function checkIn(Request $request, HaversineService $distance)
    {
        $validated = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy' => ['required', 'numeric', 'min:0', 'max:'.$this->maxGpsAccuracyMeters()],
            'photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'liveness_type' => ['required', 'in:BLINK'],
        ]);

        $now = now(config('app.timezone'));
        app(SchoolActivityService::class)->assertEnabled('attendance', $now);
        $geo = $this->geofence($distance, (float) $validated['latitude'], (float) $validated['longitude']);
        $strict = filter_var(Setting::value('is_geofence_strict', false), FILTER_VALIDATE_BOOLEAN);
        if (! $geo['within'] && $strict) {
            throw ValidationException::withMessages(['location' => 'Anda berada di luar radius geofence sekolah.']);
        }

        $path = $request->file('photo')?->store('attendance', 'local');
        try {
            $attendance = DB::transaction(function () use ($request, $validated, $geo, $now, $path): Absensi {
                $record = Absensi::query()
                    ->where('user_id', $request->user()->id)
                    ->whereDate('tanggal', $now->toDateString())
                    ->lockForUpdate()
                    ->first();

                if ($this->holidayForDate($now) || $now->isSunday()) {
                    $holiday = $this->holidayForDate($now);
                    throw ValidationException::withMessages([
                        'attendance' => 'Absen masuk dinonaktifkan karena hari ini merupakan '.($holiday?->nama ?? 'Hari Minggu').'.',
                    ]);
                }

                if ($this->approvedLeaveForDate($request->user(), $now)) {
                    throw ValidationException::withMessages([
                        'attendance' => 'Absen masuk dinonaktifkan karena izin/cuti Anda sudah disetujui untuk hari ini.',
                    ]);
                }

                if ($record?->jam_masuk) {
                    throw ValidationException::withMessages(['attendance' => 'Presensi masuk hari ini sudah tercatat.']);
                }

                $schedule = JadwalPresensiHarian::query()->where('hari', $this->hariPresensi($now))->first();
                $checkInStart = $this->checkInStartAt($now, $schedule);
                if ($now->lessThan($checkInStart)) {
                    throw ValidationException::withMessages([
                        'attendance' => 'Absen masuk untuk hari ini baru dibuka pukul '.$checkInStart->format('H:i').'.',
                    ]);
                }
                $deadline = $schedule?->jam_masuk_akhir ?? Setting::value('jam_masuk_batas', '07:15:00');
                $deadlineAt = Carbon::parse($now->toDateString().' '.$deadline, config('app.timezone'));
                $lateMinutes = $now->greaterThan($deadlineAt) ? (int) $deadlineAt->diffInMinutes($now) : 0;
                $record ??= new Absensi(['user_id' => $request->user()->id, 'tanggal' => $now->toDateString()]);
                $record->fill([
                    'jam_masuk' => $now->format('H:i:s'),
                    'foto_masuk' => $path,
                    'lat_masuk' => $validated['latitude'],
                    'long_masuk' => $validated['longitude'],
                    'distance_masuk' => $geo['distance'],
                    'gps_accuracy_masuk' => $validated['accuracy'],
                    'liveness_type_masuk' => $validated['liveness_type'],
                    'status_verifikasi_masuk' => $geo['within'] ? 'PENDING' : 'FLAGGED',
                    'keterlambatan_menit' => $lateMinutes,
                ])->save();
                $record->livenessLogs()->create([
                    'gesture_type' => strtolower($validated['liveness_type']),
                    'is_passed' => true,
                ]);

                return $record->refresh();
            });
        } catch (QueryException $exception) {
            if ($path) Storage::disk('local')->delete($path);
            throw ValidationException::withMessages(['attendance' => 'Presensi masuk sudah tercatat untuk hari ini.']);
        } catch (\Throwable $exception) {
            if ($path) Storage::disk('local')->delete($path);
            throw $exception;
        }

        return response()->json(['message' => 'Presensi masuk berhasil dicatat.', 'data' => $attendance], 201);
    }

    /**
     * Endpoint POST /api/v1/teacher/attendance/check-out.
     * Menyimpan data absensi pulang dengan validasi jam keluar, alasan saat pulang di luar jadwal,
     * serta pengecekan geofence dan akurasi GPS yang sama seperti absensi masuk.
     */
    public function checkOut(Request $request, HaversineService $distance)
    {
        $now = now(config('app.timezone'));
        app(SchoolActivityService::class)->assertEnabled('attendance', $now);
        $validated = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy' => ['required', 'numeric', 'min:0', 'max:'.$this->maxGpsAccuracyMeters()],
            'photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'liveness_type' => ['required', 'in:BLINK'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $now = now(config('app.timezone'));
        $geo = $this->geofence($distance, (float) $validated['latitude'], (float) $validated['longitude']);
        $strict = filter_var(Setting::value('is_geofence_strict', false), FILTER_VALIDATE_BOOLEAN);
        if (! $geo['within'] && $strict) {
            throw ValidationException::withMessages(['location' => 'Anda berada di luar radius geofence sekolah.']);
        }

        $path = $request->file('photo')?->store('attendance', 'local');
        try {
            $attendance = DB::transaction(function () use ($request, $validated, $geo, $now, $path): Absensi {
                $record = Absensi::query()
                    ->where('user_id', $request->user()->id)
                    ->whereDate('tanggal', $now->toDateString())
                    ->lockForUpdate()
                    ->first();

                if (($holiday = $this->holidayForDate($now)) || $now->isSunday()) {
                    throw ValidationException::withMessages([
                        'attendance' => 'Absen pulang dinonaktifkan karena hari ini merupakan '.($holiday?->nama ?? 'Hari Minggu').'.',
                    ]);
                }
                if ($this->approvedLeaveForDate($request->user(), $now) && ! $record?->jam_masuk) {
                    throw ValidationException::withMessages([
                        'attendance' => 'Absen pulang dinonaktifkan karena izin/cuti Anda sudah disetujui untuk hari ini.',
                    ]);
                }
                if (! $record?->jam_masuk) {
                    throw ValidationException::withMessages(['attendance' => 'Presensi masuk harus tercatat sebelum presensi pulang.']);
                }
                // If the leave was approved after the teacher had checked in, allow checkout
                // to finish the existing attendance record and avoid leaving it incomplete.
                if ($record->jam_pulang) {
                    throw ValidationException::withMessages(['attendance' => 'Presensi pulang hari ini sudah tercatat.']);
                }

                $schedule = JadwalPresensiHarian::query()->where('hari', $this->hariPresensi($now))->first();
                $checkoutStatus = 'TEPAT_WAKTU';
                if ($schedule?->jam_pulang_mulai) {
                    $checkoutStart = Carbon::parse($now->toDateString().' '.$schedule->jam_pulang_mulai, config('app.timezone'));
                    if ($now->lessThan($checkoutStart)) {
                        $checkoutStatus = 'PULANG_AWAL';
                    }
                }
                if ($schedule?->jam_pulang_akhir) {
                    $checkoutEnd = Carbon::parse($now->toDateString().' '.$schedule->jam_pulang_akhir, config('app.timezone'));
                    if ($now->greaterThan($checkoutEnd)) $checkoutStatus = 'DI_LUAR_JADWAL';
                }
                if ($checkoutStatus !== 'TEPAT_WAKTU' && blank($validated['reason'] ?? null)) {
                    $boundary = $checkoutStatus === 'PULANG_AWAL' ? $schedule->jam_pulang_mulai : $schedule->jam_pulang_akhir;
                    $ruleName = $checkoutStatus === 'PULANG_AWAL' ? 'sebelum' : 'setelah';
                    throw ValidationException::withMessages([
                        'reason' => 'Absen pulang '.$ruleName.' pukul '.substr($boundary, 0, 5).' wajib disertai alasan.',
                    ]);
                }

                $record->fill([
                    'jam_pulang' => $now->format('H:i:s'),
                    'foto_pulang' => $path,
                    'lat_pulang' => $validated['latitude'],
                    'long_pulang' => $validated['longitude'],
                    'distance_pulang' => $geo['distance'],
                    'gps_accuracy_pulang' => $validated['accuracy'],
                    'liveness_type_pulang' => $validated['liveness_type'],
                    'status_verifikasi_pulang' => $geo['within'] ? 'PENDING' : 'FLAGGED',
                    'status_waktu_pulang' => $checkoutStatus,
                    'alasan_pulang_awal' => $validated['reason'] ?? null,
                ])->save();
                $record->livenessLogs()->create([
                    'session' => 'check-out',
                    'gesture_type' => strtolower($validated['liveness_type']),
                    'is_passed' => true,
                ]);

                return $record->refresh();
            });
        } catch (\Throwable $exception) {
            if ($path) Storage::disk('local')->delete($path);
            throw $exception;
        }

        return response()->json(['message' => 'Presensi pulang berhasil dicatat.', 'data' => $attendance]);
    }

    /**
     * Endpoint GET /api/v1/teacher/attendance/flagged.
     * Mengambil seluruh presensi yang perlu ditinjau admin karena masuk dalam status pending atau flagged.
     */
    public function flagged()
    {
        $items = Absensi::query()
            ->with('user:id,nama,nip,email')
            ->where(fn ($query) => $query
                ->whereIn('status_verifikasi_masuk', ['PENDING', 'FLAGGED'])
                ->orWhereIn('status_verifikasi_pulang', ['PENDING', 'FLAGGED']))
            ->latest('tanggal')
            ->paginate(20);

        return response()->json($items);
    }

    /**
     * Endpoint POST /api/v1/teacher/attendance/{absensi}/correction.
     * Memungkinkan guru mengajukan koreksi untuk presensi yang sebelumnya ditolak oleh admin dan menunggu review.
     */
    public function submitCorrection(Request $request, Absensi $absensi)
    {
        abort_unless((int) $absensi->user_id === (int) $request->user()->id, 404);

        $data = $request->validate([
            'session' => ['required', 'in:masuk,pulang'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
            'evidence' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);
        $statusColumn = $data['session'] === 'masuk' ? 'status_verifikasi_masuk' : 'status_verifikasi_pulang';
        if ($absensi->{$statusColumn} !== 'REJECTED') {
            throw ValidationException::withMessages(['session' => 'Koreksi hanya dapat diajukan untuk sesi yang ditolak admin.']);
        }

        if ($absensi->corrections()->where('session', $data['session'])->where('status', 'PENDING')->exists()) {
            throw ValidationException::withMessages(['session' => 'Pengajuan koreksi sesi ini masih menunggu tinjauan admin.']);
        }

        $evidencePath = $request->file('evidence')?->store('attendance-corrections', 'local');
        try {
            $correction = DB::transaction(function () use ($request, $absensi, $data, $statusColumn, $evidencePath): AttendanceCorrection {
                $lockedAttendance = Absensi::query()->lockForUpdate()->findOrFail($absensi->id);
                if ($lockedAttendance->{$statusColumn} !== 'REJECTED') {
                    throw ValidationException::withMessages(['session' => 'Status presensi sudah berubah; perbarui halaman lalu coba lagi.']);
                }
                if ($lockedAttendance->corrections()->where('session', $data['session'])->where('status', 'PENDING')->exists()) {
                    throw ValidationException::withMessages(['session' => 'Pengajuan koreksi sesi ini masih menunggu tinjauan admin.']);
                }

                return AttendanceCorrection::query()->create([
                    'absensi_id' => $lockedAttendance->id,
                    'user_id' => $request->user()->id,
                    'session' => $data['session'],
                    'reason' => $data['reason'],
                    'evidence_photo' => $evidencePath,
                    'original_status' => $lockedAttendance->{$statusColumn},
                    'status' => 'PENDING',
                ]);
            });
        } catch (Throwable $exception) {
            if ($evidencePath) Storage::disk('local')->delete($evidencePath);
            throw $exception;
        }

        return response()->json(['message' => 'Pengajuan koreksi terkirim dan menunggu tinjauan admin.', 'data' => $correction], 201);
    }

    /**
     * Endpoint GET /api/v1/teacher/attendance/corrections.
     * Menampilkan daftar koreksi presensi yang statusnya masih menunggu persetujuan admin.
     */
    public function corrections()
    {
        $items = AttendanceCorrection::query()
            ->with(['user:id,nama,nip', 'attendance:id,tanggal,jam_masuk,jam_pulang,foto_masuk,foto_pulang,status_verifikasi_masuk,status_verifikasi_pulang'])
            ->where('status', 'PENDING')
            ->latest()
            ->paginate(20);

        return response()->json($items);
    }

    /**
     * Endpoint POST /api/v1/teacher/attendance/corrections/{attendanceCorrection}/review.
     * Menetapkan keputusan review pengajuan koreksi presensi dan mengirimkan notifikasi hasil ke guru terkait.
     */
    public function reviewCorrection(Request $request, AttendanceCorrection $attendanceCorrection)
    {
        $data = $request->validate([
            'decision' => ['required', 'in:APPROVED,REJECTED'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($request, $attendanceCorrection, $data): void {
            $correction = AttendanceCorrection::query()->lockForUpdate()->findOrFail($attendanceCorrection->id);
            if ($correction->status !== 'PENDING') {
                throw ValidationException::withMessages(['decision' => 'Pengajuan koreksi ini sudah ditinjau.']);
            }

            $attendance = Absensi::query()->lockForUpdate()->findOrFail($correction->absensi_id);
            $statusColumn = $correction->session === 'masuk' ? 'status_verifikasi_masuk' : 'status_verifikasi_pulang';
            if ($attendance->{$statusColumn} !== 'REJECTED') {
                throw ValidationException::withMessages(['decision' => 'Status presensi berubah, sehingga koreksi ini tidak dapat diterapkan.']);
            }

            $correction->forceFill([
                'status' => $data['decision'],
                'reviewed_by' => $request->user()->id,
                'review_note' => $data['note'] ?? null,
            ])->save();

            if ($data['decision'] === 'APPROVED') {
                $attendance->forceFill([$statusColumn => 'APPROVED'])->save();
            }
        });

        try {
            $correction = $attendanceCorrection->refresh()->load(['user:id,nama', 'attendance:id,tanggal']);
            $correction->user?->notify(new TeacherAttendanceCorrectionResultNotification(
                $correction->session,
                Carbon::parse($correction->attendance?->tanggal)->format('d/m/Y'),
                $data['decision'],
                "attendance-correction-result-{$correction->id}",
            ));
        } catch (Throwable $exception) {
            Log::warning('Could not send attendance correction result push notification.', [
                'correction_id' => $attendanceCorrection->id,
                'exception' => $exception->getMessage(),
            ]);
        }

        return response()->json(['message' => 'Tinjauan koreksi tersimpan.', 'data' => $attendanceCorrection->refresh()]);
    }

    /**
     * Endpoint GET /api/v1/teacher/attendance/corrections/{attendanceCorrection}/evidence.
     * Mengunduh bukti pendukung yang dilampirkan saat guru mengajukan koreksi presensi.
     */
    public function correctionEvidence(AttendanceCorrection $attendanceCorrection)
    {
        $path = $attendanceCorrection->evidence_photo;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->download($path);
    }

    /**
     * Endpoint POST /api/v1/teacher/attendance/{absensi}/review.
     * Menyelesaikan proses review status verifikasi masuk atau pulang oleh admin dan memberi notifikasi bila ditolak.
     */
    public function review(Request $request, Absensi $absensi)
    {
        $data = $request->validate([
            'session' => ['required', 'in:masuk,pulang'],
            'decision' => ['required', 'in:APPROVED,REJECTED'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $column = $data['session'] === 'masuk' ? 'status_verifikasi_masuk' : 'status_verifikasi_pulang';
        if (! in_array($absensi->{$column}, ['PENDING', 'FLAGGED'], true)) {
            throw ValidationException::withMessages(['decision' => 'Presensi ini sudah ditinjau atau tidak menunggu verifikasi.']);
        }

        $absensi->forceFill([
            $column => $data['decision'],
            'catatan_admin' => $data['note'] ?? null,
            'approved_by' => $request->user()->id,
        ])->save();

        if ($data['decision'] === 'REJECTED') {
            try {
                $sessionLabel = $data['session'] === 'masuk' ? 'masuk' : 'pulang';
                $absensi->user?->notify(new TeacherAttendanceRejectedNotification(
                    $sessionLabel,
                    Carbon::parse($absensi->tanggal)->format('d/m/Y'),
                    "attendance-rejected-{$absensi->id}-{$data['session']}",
                ));
            } catch (Throwable $exception) {
                Log::warning('Could not send attendance rejection push notification.', [
                    'absensi_id' => $absensi->id,
                    'session' => $data['session'],
                    'exception' => $exception->getMessage(),
                ]);
            }
        }

        return response()->json(['message' => 'Tinjauan presensi tersimpan.', 'data' => $absensi->refresh()]);
    }

    /**
     * Moderasi beberapa sesi presensi sekaligus.
     * Semua item diproses atomik agar tidak ada keputusan massal yang tersimpan setengah jalan.
     */
    public function bulkReview(Request $request)
    {
        $data = $request->validate([
            'decision' => ['required', 'in:APPROVED,REJECTED'],
            'note' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.id' => ['required', 'integer', 'distinct', 'exists:absensis,id'],
            'items.*.session' => ['required', 'in:masuk,pulang'],
        ]);

        $reviewed = DB::transaction(function () use ($request, $data): array {
            $result = [];
            foreach ($data['items'] as $item) {
                $absensi = Absensi::query()->lockForUpdate()->findOrFail($item['id']);
                $column = $item['session'] === 'masuk'
                    ? 'status_verifikasi_masuk'
                    : 'status_verifikasi_pulang';

                if (! in_array($absensi->{$column}, ['PENDING', 'FLAGGED'], true)) {
                    throw ValidationException::withMessages([
                        'items' => "Presensi #{$absensi->id} sesi {$item['session']} sudah ditinjau atau tidak menunggu verifikasi. Tidak ada perubahan yang disimpan.",
                    ]);
                }

                $absensi->forceFill([
                    $column => $data['decision'],
                    'catatan_admin' => $data['note'] ?? null,
                    'approved_by' => $request->user()->id,
                ])->save();

                $result[] = ['attendance' => $absensi, 'session' => $item['session']];
            }

            return $result;
        });

        if ($data['decision'] === 'REJECTED') {
            foreach ($reviewed as $entry) {
                try {
                    $absensi = $entry['attendance'];
                    $absensi->user?->notify(new TeacherAttendanceRejectedNotification(
                        $entry['session'],
                        Carbon::parse($absensi->tanggal)->format('d/m/Y'),
                        "attendance-rejected-{$absensi->id}-{$entry['session']}",
                    ));
                } catch (Throwable $exception) {
                    Log::warning('Could not send bulk attendance rejection push notification.', [
                        'absensi_id' => $entry['attendance']->id,
                        'session' => $entry['session'],
                        'exception' => $exception->getMessage(),
                    ]);
                }
            }
        }

        return response()->json([
            'message' => count($reviewed).' sesi presensi berhasil '.($data['decision'] === 'APPROVED' ? 'disetujui.' : 'ditolak.'),
            'reviewed_count' => count($reviewed),
            'decision' => $data['decision'],
        ]);
    }

    /**
     * Endpoint GET /api/v1/teacher/attendance/{absensi}/photo/{session}.
     * Menyediakan dokumen foto presensi masuk atau pulang untuk kebutuhan review atau audit admin.
     */
    public function photo(Request $request, Absensi $absensi, string $session)
    {
        abort_unless(in_array($session, ['masuk', 'pulang'], true), 404);
        $path = $absensi->{'foto_'.$session};
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->download($path);
    }

    private function hariPresensi(Carbon $date): string
    {
        return [
            1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis',
            5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu',
        ][$date->dayOfWeekIso];
    }

    private function checkInStartAt(Carbon $date, ?JadwalPresensiHarian $schedule = null): Carbon
    {
        $schedule ??= JadwalPresensiHarian::query()->where('hari', $this->hariPresensi($date))->first();
        $startTime = $schedule?->jam_masuk_mulai ?: '07:00';

        return Carbon::parse($date->toDateString().' '.$startTime, config('app.timezone'));
    }

    private function approvedLeaveForDate(User $user, Carbon $date): ?PengajuanIzin
    {
        return PengajuanIzin::query()
            ->where('user_id', $user->id)
            ->where('jenis_pengajuan', 'CUTI')
            ->where('status_approval', 'APPROVED')
            ->whereDate('tanggal_mulai', '<=', $date->toDateString())
            ->whereDate('tanggal_selesai', '>=', $date->toDateString())
            ->latest('updated_at')
            ->first();
    }

    private function holidayForDate(Carbon $date): ?HariLibur
    {
        return HariLibur::query()->whereDate('tanggal', $date->toDateString())->first();
    }

    /**
     * Melakukan kalkulasi jarak titik GPS user terhadap titik sekolah.
     * Hasilnya dipakai untuk menentukan apakah lokasi diterima, ditolak, atau hanya ditandai untuk review.
     */
    private function geofence(HaversineService $distance, float $latitude, float $longitude): array
    {
        $verified = filter_var(Setting::value('geofence_location_verified', false), FILTER_VALIDATE_BOOLEAN);
        $latitudeSetting = Setting::value('geofence_latitude', config('aksara.geofence.latitude'));
        $longitudeSetting = Setting::value('geofence_longitude', config('aksara.geofence.longitude'));
        if (! $verified || $latitudeSetting === null || $longitudeSetting === null) {
            throw new ServiceUnavailableHttpException(null, 'Lokasi sekolah belum diverifikasi oleh Admin.');
        }
        $schoolLatitude = (float) $latitudeSetting;
        $schoolLongitude = (float) $longitudeSetting;
        $radius = (int) Setting::value('geofence_radius_meters', config('aksara.geofence.radius_meters'));
        $meters = $distance->calculateDistance($latitude, $longitude, $schoolLatitude, $schoolLongitude);
        $within = $meters <= $radius;
        $strict = filter_var(Setting::value('is_geofence_strict', false), FILTER_VALIDATE_BOOLEAN);

        return ['distance' => $meters, 'within' => $within, 'radius' => $radius, 'accepted' => $within || ! $strict];
    }
}
