<?php

namespace Tests\Feature;

use App\Models\SchoolActivitySuspension;
use App\Models\Setting;
use App\Models\User;
use App\Services\SchoolActivityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SchoolActivitySuspensionTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_manage_activity_suspension_periods(): void
    {
        $admin = $this->userWith('admin', []);
        $this->actingAs($admin, 'sanctum');

        $id = $this->postJson('/api/v1/admin/activity-suspensions', [
            'name' => 'Asesmen Akhir Semester',
            'description' => 'Tidak ada KBM reguler.',
            'starts_on' => now()->toDateString(),
            'ends_on' => now()->addDays(6)->toDateString(),
            'disable_attendance' => false,
            'disable_journals' => true,
        ])->assertCreated()
            ->assertJsonPath('data.disable_journals', true)
            ->json('data.id');

        $this->patchJson('/api/v1/admin/activity-suspensions/'.$id, [
            'disable_attendance' => true,
            'is_active' => false,
        ])->assertOk()
            ->assertJsonPath('data.disable_attendance', true)
            ->assertJsonPath('data.is_active', false);

        $this->deleteJson('/api/v1/admin/activity-suspensions/'.$id)->assertOk();
        $this->assertDatabaseMissing('school_activity_suspensions', ['id' => $id]);
    }

    public function test_attendance_endpoints_are_blocked_during_an_active_suspension(): void
    {
        $teacher = $this->userWith('guru', ['absen-masuk', 'absen-pulang']);
        $this->setGeofence();
        SchoolActivitySuspension::query()->create([
            'name' => 'Libur Semester',
            'starts_on' => now()->toDateString(),
            'ends_on' => now()->toDateString(),
            'disable_attendance' => true,
            'disable_journals' => false,
            'is_active' => true,
        ]);

        $this->actingAs($teacher, 'sanctum');
        $this->getJson('/api/v1/teacher/attendance/today')
            ->assertOk()
            ->assertJsonPath('activity_suspension.attendance_disabled', true)
            ->assertJsonPath('check_in_available', false);

        $this->postJson('/api/v1/teacher/attendance/check-in', [
            'latitude' => 0,
            'longitude' => 0,
            'accuracy' => 5,
            'photo' => \Illuminate\Http\UploadedFile::fake()->image('attendance.jpg', 1200, 800),
            'liveness_type' => 'BLINK',
        ])->assertUnprocessable();

        $this->assertDatabaseCount('absensis', 0);
    }

    public function test_overlapping_suspensions_disable_each_activity_independently_and_only_within_inclusive_dates(): void
    {
        $today = now()->toDateString();
        SchoolActivitySuspension::query()->create([
            'name' => 'Asesmen',
            'starts_on' => now()->subDay()->toDateString(),
            'ends_on' => now()->addDay()->toDateString(),
            'disable_attendance' => false,
            'disable_journals' => true,
            'is_active' => true,
        ]);
        SchoolActivitySuspension::query()->create([
            'name' => 'Libur',
            'starts_on' => $today,
            'ends_on' => $today,
            'disable_attendance' => true,
            'disable_journals' => false,
            'is_active' => true,
        ]);

        $status = app(SchoolActivityService::class)->statusForDate($today);
        $this->assertTrue($status['attendance_disabled']);
        $this->assertTrue($status['journals_disabled']);
        $this->assertSame('Libur', $status['attendance_reason']);
        $this->assertSame('Asesmen', $status['journals_reason']);

        $tomorrow = app(SchoolActivityService::class)->statusForDate(now()->addDays(2)->toDateString());
        $this->assertFalse($tomorrow['attendance_disabled']);
        $this->assertFalse($tomorrow['journals_disabled']);
    }

    public function test_journal_workflow_is_rejected_during_a_journal_suspension(): void
    {
        SchoolActivitySuspension::query()->create([
            'name' => 'Asesmen',
            'starts_on' => now()->toDateString(),
            'ends_on' => now()->toDateString(),
            'disable_attendance' => false,
            'disable_journals' => true,
            'is_active' => true,
        ]);

        $this->expectException(ValidationException::class);
        app(SchoolActivityService::class)->assertEnabled('journals', now());
    }

    public function test_inactive_period_does_not_disable_school_activity(): void
    {
        SchoolActivitySuspension::query()->create([
            'name' => 'Periode dibatalkan',
            'starts_on' => now()->toDateString(),
            'ends_on' => now()->addDay()->toDateString(),
            'disable_attendance' => true,
            'disable_journals' => true,
            'is_active' => false,
        ]);

        $status = app(SchoolActivityService::class)->statusForDate(now()->toDateString());
        $this->assertFalse($status['attendance_disabled']);
        $this->assertFalse($status['journals_disabled']);
    }

    private function setGeofence(): void
    {
        foreach ([
            ['geofence_latitude', '0'], ['geofence_longitude', '0'],
            ['geofence_radius_meters', '100'], ['geofence_location_verified', '1'],
            ['is_geofence_strict', '1'], ['jam_masuk_batas', '23:59:59'],
        ] as [$key, $value]) {
            Setting::query()->create([
                'key' => $key, 'value' => $value, 'group' => 'test',
                'type' => 'string', 'label' => $key,
            ]);
        }
    }

    private function userWith(string $roleName, array $permissionNames): User
    {
        $role = Role::query()->firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        foreach ($permissionNames as $name) {
            $permission = Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
            $role->givePermissionTo($permission);
        }

        $user = User::query()->create([
            'nama' => 'Test '.$roleName,
            'email' => $roleName.'-'.uniqid().'@test.local',
            'password' => 'test-password-123',
        ]);
        $user->assignRole($role);

        return $user;
    }
}
