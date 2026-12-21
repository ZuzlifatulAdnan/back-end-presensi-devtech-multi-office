<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\OvertimeIndexRequest;
use App\Models\Overtime;
use App\Support\ApiResponse;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class OvertimeController extends Controller
{
    public function startOvertime(Request $request)
    {
        try {
            $user = Auth::user();

            if (! $user) {
                return response()->json(['message' => 'Pegawai tidak ditemukan.'], 401);
            }

            $validator = Validator::make($request->all(), [
                'notes' => 'nullable|string|max:255',
                'reason' => 'nullable|string|max:255',
                'start_document_path' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:2048',
            ]);

            if ($validator->fails()) {
                return response()->json(['message' => 'Semua kolom harus diisi.', 'errors' => $validator->errors()], 422);
            }
            $now = Carbon::now();
            // $now = Carbon::now()->addHour(9);
            $startTime = $now->format('H:i'); // contoh: 17:05
            $date = $now->toDateString(); // contoh: 2025-08-07
            Log::info('Start Overtime', [
                'user_id' => $user->id,
                'start_time' => $startTime,
                'date' => $date,
            ]);

            // Cek apakah sudah ada lembur yang sedang berlangsung
            $existingOvertime = Overtime::where('user_id', $user->id)
                ->whereDate('date', $date)
                ->whereNotNull('start_time')
                ->whereNull('end_time')
                ->first();

            if ($existingOvertime) {
                return response()->json(['message' => 'Anda sudah memulai lembur hari ini.'], 422);
            }
            $documentPath = null;
            if ($request->hasFile('start_document_path')) {
                $document = $request->file('start_document_path');
                $documentPath = $document->store('overtime_documents', 'public');
            }

            Overtime::create([
                'user_id' => $user->id,
                'date' => $date,
                'start_time' => $startTime,
                'reason' => $request->reason,
                'status' => 'pending',
                'document' => $documentPath,
                'notes' => $request->notes,
            ]);

            return response()->json(['message' => 'Lembur berhasil dimulai'], 201);
        } catch (\Throwable $th) {
            Log::error('Gagal memulai lembur', ['exception' => $th]);

            return response()->json(['message' => 'Gagal memulai lembur'], 500);
        }
    }

    public function index(OvertimeIndexRequest $request)
    {
        try {
            $user = Auth::user();

            if (! $user) {
                return response()->json(['message' => 'Pegawai tidak ditemukan.'], 401);
            }

            $validated = $request->validated();

            $query = Overtime::where('user_id', $user->id)
                ->orderBy('date', 'desc');

            if (isset($validated['month'])) {
                [$year, $month] = explode('-', $validated['month']);
                $query->whereYear('date', $year)
                    ->whereMonth('date', $month);
            }

            if ($request->hasAny(['page', 'per_page'])) {
                return ApiResponse::success(
                    $query->paginate((int) ($validated['per_page'] ?? 25)),
                    'Daftar lembur'
                );
            }

            $overtimes = $query->get();

            return response()->json(['data' => $overtimes, 'message' => 'Daftar lembur'], 200);
        } catch (\Throwable $th) {
            Log::error('Gagal mendapatkan data lembur', ['exception' => $th]);

            return response()->json(['message' => 'Gagal Mendapatkan Data lembur'], 500);
        }
    }

    public function endOvertime(Request $request)
    {
        try {
            $user = Auth::user();

            if (! $user) {
                return response()->json(['message' => 'Pegawai tidak ditemukan.'], 401);
            }

            $validator = Validator::make($request->all(), [
                'id' => 'required|exists:overtimes,id',
                'reason' => 'nullable|string|max:255',
            ]);

            if ($validator->fails()) {
                return response()->json(['message' => 'Semua kolom harus diisi.', 'errors' => $validator->errors()], 422);
            }
            $data = $validator->validated();

            $overtime = Overtime::where('id', $data['id'])
                ->where('user_id', $user->id)
                ->first();

            if (! $overtime) {
                return response()->json(['message' => 'Data lembur tidak ditemukan.'], 404);
            }

            if ($overtime->end_time) {
                return response()->json(['message' => 'Data lembur sudah diakhiri.'], 400);
            }
            $now = Carbon::now();
            // $now = Carbon::now()->addHour(12);
            $endTime = $now->format('H:i');

            $overtime->update([
                'end_time' => $endTime,
                'reason' => $request->reason ?? $overtime->reason,
                'status' => 'pending', // biar supervisor bisa review
            ]);

            return response()->json(['data' => $overtime, 'message' => 'Lembur berhasil diselesaikan dan menunggu persetujuan'], 200);
        } catch (\Throwable $th) {
            Log::error('Gagal Menyelesaikan lembur', ['exception' => $th]);

            return response()->json(['message' => 'Gagal Menyelesaikan lembur'], 500);
        }
    }

    public function checkTodayOvertimeStatus()
    {
        try {
            $user = Auth::user();

            if (! $user) {
                return response()->json(['message' => 'Pegawai tidak ditemukan.'], 401);
            }

            $today = now('Asia/Jakarta');

            // Cek status lembur
            $overtime = Overtime::where('user_id', $user->id)
                ->whereDate('date', $today->toDateString())
                ->latest()
                ->first();

            if (! $overtime) {
                return response()->json([
                    'status' => 'not_started',
                    'message' => 'Belum ada lembur hari ini',
                    'data' => null,
                ], 200);
            }

            if ($overtime->start_time && ! $overtime->end_time) {
                return response()->json([
                    'status' => 'in_progress',
                    'message' => 'Lembur sedang berlangsung',
                    'data' => $overtime,
                ], 200);
            }

            if ($overtime->start_time && $overtime->end_time) {
                return response()->json([
                    'status' => 'completed',
                    'message' => $this->completedOvertimeMessage($overtime),
                    'data' => $overtime,
                ], 200);
            }

            return response()->json([
                'status' => 'not_started',
                'message' => 'Status lembur tidak diketahui',
                'data' => $overtime,
            ], 200);
        } catch (\Throwable $th) {
            Log::error('Gagal memeriksa status lembur', ['exception' => $th]);

            return response()->json(['message' => 'Gagal memeriksa status lembur'], 500);
        }
    }

    private function completedOvertimeMessage(Overtime $overtime): string
    {
        return match ($overtime->status) {
            'approved' => 'Lembur telah disetujui',
            'rejected' => 'Lembur ditolak',
            default => 'Lembur telah selesai, menunggu persetujuan',
        };
    }
}
