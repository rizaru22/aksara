<?php

namespace App\\Services;

use App\\Models\\SchoolActivitySuspension;
use Carbon\\CarbonInterface;
use Illuminate\\Support\\Collection;

class SchoolActivityService
{
    public function suspensionsForDate(CarbonInterface|string $date): Collection
    {
        $date = $date instanceof CarbonInterface ? $date->toDateString() : $date;

        return SchoolActivitySuspension::query()
            ->where('is_active', true)
            ->whereDate('starts_on', '<=', $date)
            ->whereDate('ends_on', '>=', $date)
            ->orderBy('starts_on')
            ->get();
    }

    public function statusForDate(CarbonInterface|string $date): array
    {
        $suspensions = $this->suspensionsForDate($date);
        $attendance = $suspensions->first(fn (SchoolActivitySuspension $item) => $item->disable_attendance);
        $journals = $suspensions->first(fn (SchoolActivitySuspension $item) => $item->disable_journals);

        return [
            'attendance_disabled' => (bool) $attendance,
            'journals_disabled' => (bool) $journals,
            'attendance_reason' => $attendance?->name,
            'journals_reason' => $journals?->name,
            'active_suspensions' => $suspensions->map(fn (SchoolActivitySuspension $item) => [
                'id' => $item->id,
                'name' => $item->name,
                'disable_attendance' => $item->disable_attendance,
                'disable_journals' => $item->disable_journals,
            ])->values(),
        ];
    }

    public function assertEnabled(string $activity, CarbonInterface|string $date): void
    {
        $status = $this->statusForDate($date);
        $key = $activity === 'attendance' ? 'attendance_disabled' : 'journals_disabled';
        if (! $status[$key]) {
            return;
        }

        $label = $activity === 'attendance' ? 'Presensi' : 'Jurnal mengajar';
        $reasonKey = $activity === 'attendance' ? 'attendance_reason' : 'journals_reason';
        throw \\Illuminate\\Validation\\ValidationException::withMessages([
            $activity => $label.' sedang dinonaktifkan karena '.$status[$reasonKey].'.',
        ]);
    }
}
