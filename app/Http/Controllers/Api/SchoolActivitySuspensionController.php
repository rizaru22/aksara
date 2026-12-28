<?php

namespace App\\Http\\Controllers\\Api;

use App\\Http\\Controllers\\Controller;
use App\\Models\\SchoolActivitySuspension;
use Illuminate\\Http\\Request;
use Illuminate\\Validation\\ValidationException;

class SchoolActivitySuspensionController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()->hasRole('admin'), 403);

        return response()->json([
            'data' => SchoolActivitySuspension::query()
                ->with('creator:id,nama')
                ->orderByDesc('starts_on')
                ->orderByDesc('id')
                ->get(),
        ]);
    }

    public function store(Request $request)
    {
        abort_unless($request->user()->hasRole('admin'), 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:2000'],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on'],
            'disable_attendance' => ['required', 'boolean'],
            'disable_journals' => ['required', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (! $data['disable_attendance'] && ! $data['disable_journals']) {
            throw ValidationException::withMessages([
                'disable_attendance' => 'Pilih minimal satu aktivitas yang akan dinonaktifkan.',
            ]);
        }

        $data['is_active'] = $data['is_active'] ?? true;
        $data['created_by'] = $request->user()->id;
        $suspension = SchoolActivitySuspension::query()->create($data);

        return response()->json([
            'message' => 'Periode nonaktif berhasil ditambahkan.',
            'data' => $suspension->load('creator:id,nama'),
        ], 201);
    }

    public function update(Request $request, SchoolActivitySuspension $schoolActivitySuspension)
    {
        abort_unless($request->user()->hasRole('admin'), 403);

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:160'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'starts_on' => ['sometimes', 'required', 'date'],
            'ends_on' => ['sometimes', 'required', 'date', 'after_or_equal:starts_on'],
            'disable_attendance' => ['sometimes', 'required', 'boolean'],
            'disable_journals' => ['sometimes', 'required', 'boolean'],
            'is_active' => ['sometimes', 'required', 'boolean'],
        ]);

        $attendance = $data['disable_attendance'] ?? $schoolActivitySuspension->disable_attendance;
        $journals = $data['disable_journals'] ?? $schoolActivitySuspension->disable_journals;
        if (! $attendance && ! $journals) {
            throw ValidationException::withMessages([
                'disable_attendance' => 'Pilih minimal satu aktivitas yang akan dinonaktifkan.',
            ]);
        }

        $startsOn = $data['starts_on'] ?? $schoolActivitySuspension->starts_on->toDateString();
        $endsOn = $data['ends_on'] ?? $schoolActivitySuspension->ends_on->toDateString();
        if ($endsOn < $startsOn) {
            throw ValidationException::withMessages(['ends_on' => 'Tanggal selesai harus sama dengan atau setelah tanggal mulai.']);
        }

        $schoolActivitySuspension->update($data);

        return response()->json([
            'message' => 'Periode nonaktif berhasil diperbarui.',
            'data' => $schoolActivitySuspension->fresh()->load('creator:id,nama'),
        ]);
    }

    public function destroy(Request $request, SchoolActivitySuspension $schoolActivitySuspension)
    {
        abort_unless($request->user()->hasRole('admin'), 403);
        $schoolActivitySuspension->delete();

        return response()->json(['message' => 'Periode nonaktif berhasil dihapus.']);
    }
}
