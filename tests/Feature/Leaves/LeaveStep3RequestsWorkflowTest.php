<?php

namespace Tests\Feature\Leaves;

use App\Enums\Role;
use App\Enums\WorkType;
use App\Models\Department;
use App\Models\User;
use App\Modules\Leaves\Database\Seeders\LeavePermissionSeeder;
use App\Modules\Leaves\Database\Seeders\LeaveTypeSeeder;
use App\Modules\Leaves\Models\LeaveBalance;
use App\Modules\Leaves\Models\LeaveType;
use App\Services\SettingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LeaveStep3RequestsWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    private function nextWorkingDayFrom(User $user, Carbon $afterDate, int $skipWorkingDays = 0): Carbon
    {
        $cursor = $afterDate->copy()->startOfDay();
        $found = 0;

        for ($i = 0; $i < 60; $i++) {
            if ($user->isWorkingDay($cursor)) {
                if ($found === $skipWorkingDays) {
                    return $cursor->copy();
                }
                $found++;
            }
            $cursor->addDay();
        }

        return $afterDate;
    }

    public function test_notice_backdate_consecutive_weekend_attachment_and_overlap_validations(): void
    {
        Storage::fake('public');
        $this->seed(LeavePermissionSeeder::class);
        $this->seed(LeaveTypeSeeder::class);

        $originalWeekend = SettingService::get('weekend_days', ['friday']);
        SettingService::setBatch(['weekend_days' => ['friday']]);

        try {
            $dept = Department::create([
                'name' => 'Tech Dept S3',
                'weekend_days' => ['friday', 'saturday'],
            ]);

            $employee = User::factory()->create([
                'role' => Role::EMPLOYEE,
                'work_type' => WorkType::ONSITE,
                'working_days' => null,
            ]);
            $employee->departments()->attach($dept->id, ['is_primary' => true]);

            Sanctum::actingAs($employee);

            $annual = LeaveType::where('code', 'annual')->firstOrFail();
            $casual = LeaveType::where('code', 'casual')->firstOrFail();
            $sick = LeaveType::where('code', 'sick')->firstOrFail();

            // 1. Annual requires >= 3 days notice -> tomorrow is blocked
            $tomorrow = Carbon::today()->addDay();
            $this->postJson('/api/leaves/requests', [
                'leave_type_id' => $annual->id,
                'start_date' => $tomorrow->format('Y-m-d'),
                'end_date' => $tomorrow->format('Y-m-d'),
                'reason' => 'طلب إجازة سنوية قبل الموعد مباشرة',
            ])->assertStatus(422)->assertJsonValidationErrors(['start_date']);

            // Employee cannot bypass min_notice_days via notice_override
            $this->postJson('/api/leaves/requests', [
                'leave_type_id' => $annual->id,
                'start_date' => $tomorrow->format('Y-m-d'),
                'end_date' => $tomorrow->format('Y-m-d'),
                'reason' => 'محاولة تجاوز الإشعار المسبق',
                'notice_override' => true,
            ])->assertStatus(422)->assertJsonValidationErrors(['notice_override']);

            // 2. Submitting purely on employee's weekend (next Friday -> Saturday) fails (0 working days)
            $nextFriday = Carbon::today()->next(Carbon::FRIDAY);
            $nextSaturday = $nextFriday->copy()->addDay();
            if ($nextFriday->diffInDays(Carbon::today(), false) <= -3) {
                $this->postJson('/api/leaves/requests', [
                    'leave_type_id' => $annual->id,
                    'start_date' => $nextFriday->format('Y-m-d'),
                    'end_date' => $nextSaturday->format('Y-m-d'),
                    'reason' => 'اختبار طلب في أيام العطلة الأسبوعية',
                ])->assertStatus(422)->assertJsonValidationErrors(['start_date']);
            }

            // 3. Casual backdated > 1 day ago fails; max consecutive > 2 days fails
            $threeDaysAgo = Carbon::today()->subDays(3);
            $this->postJson('/api/leaves/requests', [
                'leave_type_id' => $casual->id,
                'start_date' => $threeDaysAgo->format('Y-m-d'),
                'end_date' => $threeDaysAgo->format('Y-m-d'),
                'reason' => 'إجازة عارضة قديمة جداً',
            ])->assertStatus(422)->assertJsonValidationErrors(['start_date']);

            $workStart = $this->nextWorkingDayFrom($employee, Carbon::today()->addDays(5));
            $workEnd3 = $this->nextWorkingDayFrom($employee, $workStart, 2); // spans 3 working days
            $this->postJson('/api/leaves/requests', [
                'leave_type_id' => $casual->id,
                'start_date' => $workStart->format('Y-m-d'),
                'end_date' => $workEnd3->format('Y-m-d'),
                'reason' => 'محاولة طلب 3 أيام عارضة متصلة',
            ])->assertStatus(422)->assertJsonValidationErrors(['end_date']);

            // 4. Sick > 2 working days requires attachment
            $this->postJson('/api/leaves/requests', [
                'leave_type_id' => $sick->id,
                'start_date' => $workStart->format('Y-m-d'),
                'end_date' => $workEnd3->format('Y-m-d'),
                'reason' => 'إجازة مرضية تحتاج تقرير طبي',
            ])->assertStatus(422)->assertJsonValidationErrors(['attachment']);

            $this->post('/api/leaves/requests', [
                'leave_type_id' => $sick->id,
                'start_date' => $workStart->format('Y-m-d'),
                'end_date' => $workEnd3->format('Y-m-d'),
                'reason' => 'إجازة مرضية مع تقرير طبي معتمد',
                'attachment' => UploadedFile::fake()->create('medical_report.pdf', 120, 'application/pdf'),
            ])->assertCreated();

            // 5. Overlapping Annual request on same date blocked
            $this->postJson('/api/leaves/requests', [
                'leave_type_id' => $annual->id,
                'start_date' => $workStart->format('Y-m-d'),
                'end_date' => $workStart->format('Y-m-d'),
                'reason' => 'طلب متداخل مع الإجازة المرضية',
            ])->assertStatus(422)->assertJsonValidationErrors(['start_date']);

            // 6. Two complementary half-days (morning + afternoon) on a free working day work, duplicate period fails
            $freeDay = $this->nextWorkingDayFrom($employee, $workEnd3->copy()->addDays(7));
            $this->postJson('/api/leaves/requests', [
                'leave_type_id' => $annual->id,
                'start_date' => $freeDay->format('Y-m-d'),
                'end_date' => $freeDay->format('Y-m-d'),
                'is_half_day' => true,
                'half_day_period' => 'morning',
                'reason' => 'نصف يوم صباحي لموعد شخصي',
            ])->assertCreated();

            $this->postJson('/api/leaves/requests', [
                'leave_type_id' => $annual->id,
                'start_date' => $freeDay->format('Y-m-d'),
                'end_date' => $freeDay->format('Y-m-d'),
                'is_half_day' => true,
                'half_day_period' => 'morning',
                'reason' => 'تكرار نفس النصف الصباحي',
            ])->assertStatus(422)->assertJsonValidationErrors(['start_date']);

            $this->postJson('/api/leaves/requests', [
                'leave_type_id' => $annual->id,
                'start_date' => $freeDay->format('Y-m-d'),
                'end_date' => $freeDay->format('Y-m-d'),
                'is_half_day' => true,
                'half_day_period' => 'afternoon',
                'reason' => 'نصف يوم مسائي مكمل',
            ])->assertCreated();
        } finally {
            SettingService::setBatch(['weekend_days' => $originalWeekend]);
            SettingService::clearCache();
        }
    }

    public function test_reservation_team_conflicts_approval_rejection_and_cancel_refund_flow(): void
    {
        $this->seed(LeavePermissionSeeder::class);
        $this->seed(LeaveTypeSeeder::class);

        $dept = Department::create(['name' => 'Design S3', 'weekend_days' => ['friday']]);
        $manager = User::factory()->create(['role' => Role::MANAGER]);

        $empA = User::factory()->create(['role' => Role::EMPLOYEE, 'work_type' => WorkType::ONSITE]);
        $empA->departments()->attach($dept->id, ['is_primary' => true]);

        $empB = User::factory()->create(['role' => Role::EMPLOYEE, 'work_type' => WorkType::ONSITE]);
        $empB->departments()->attach($dept->id, ['is_primary' => true]);

        $annual = LeaveType::where('code', 'annual')->firstOrFail();
        $casual = LeaveType::where('code', 'casual')->firstOrFail();

        $day1 = $this->nextWorkingDayFrom($empA, Carbon::today()->addDays(6));
        $year = (int) $day1->year;

        // Emp A submits 1-day Casual -> reserves 1.00 on BOTH Casual (7->6) & Annual (21->20)
        Sanctum::actingAs($empA);
        $casualRes = $this->postJson('/api/leaves/requests', [
            'leave_type_id' => $casual->id,
            'start_date' => $day1->format('Y-m-d'),
            'end_date' => $day1->format('Y-m-d'),
            'reason' => 'ظرف عائلي طارئ يتطلب إجازة عارضة',
        ])->assertCreated();
        $casualReqId = $casualRes->json('data.id');

        $casualBal = LeaveBalance::where('user_id', $empA->id)->where('leave_type_id', $casual->id)->where('year', $year)->firstOrFail();
        $annualBal = LeaveBalance::where('user_id', $empA->id)->where('leave_type_id', $annual->id)->where('year', $year)->firstOrFail();
        $this->assertSame('1.00', $casualBal->pending_days);
        $this->assertSame('6.00', $casualBal->available_days);
        $this->assertSame('1.00', $annualBal->pending_days);
        $this->assertSame('20.00', $annualBal->available_days);

        // Manager approves Emp A's casual leave -> pending 1 -> used 1
        Sanctum::actingAs($manager);
        $this->postJson("/api/leaves/requests/{$casualReqId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->assertSame('0.00', $casualBal->fresh()->pending_days);
        $this->assertSame('1.00', $casualBal->fresh()->used_days);
        $this->assertSame('1.00', $annualBal->fresh()->used_days);
        $this->assertSame('20.00', $annualBal->fresh()->available_days);

        // Emp B in same department previews same date -> sees Emp A in team_conflicts!
        Sanctum::actingAs($empB);
        $previewB = $this->postJson('/api/leaves/requests/preview', [
            'leave_type_id' => $annual->id,
            'start_date' => $day1->format('Y-m-d'),
            'end_date' => $day1->format('Y-m-d'),
        ])->assertOk();
        $this->assertCount(1, $previewB->json('data.team_conflicts'));
        $this->assertSame($empA->id, $previewB->json('data.team_conflicts.0.user_id'));

        $reqBId = $this->postJson('/api/leaves/requests', [
            'leave_type_id' => $annual->id,
            'start_date' => $day1->format('Y-m-d'),
            'end_date' => $day1->format('Y-m-d'),
            'reason' => 'طلب سنوي لزميل في نفس القسم',
        ])->assertCreated()->json('data.id');

        // Reject without reason fails 422; reject with valid reason releases pending balance
        Sanctum::actingAs($manager);
        $this->postJson("/api/leaves/requests/{$reqBId}/reject", ['rejection_reason' => 'لا'])
            ->assertStatus(422);

        $this->postJson("/api/leaves/requests/{$reqBId}/reject", [
            'rejection_reason' => 'تعارض مع إجازة زميل آخر في نفس القسم خلال ذروة التسليم',
        ])->assertOk()->assertJsonPath('data.status', 'rejected');

        $empBAnnual = LeaveBalance::where('user_id', $empB->id)->where('leave_type_id', $annual->id)->where('year', $year)->firstOrFail();
        $this->assertSame('0.00', $empBAnnual->pending_days);
        $this->assertSame('21.00', $empBAnnual->available_days);

        // Manager cancels Emp A's approved casual leave -> requires reason and refunds BOTH Casual & Annual!
        $this->postJson("/api/leaves/requests/{$casualReqId}/cancel", [])
            ->assertStatus(422)->assertJsonValidationErrors(['cancellation_reason']);

        $this->postJson("/api/leaves/requests/{$casualReqId}/cancel", [
            'cancellation_reason' => 'تم التراجع بناءً على طلب الموظف وموافقة الإدارة',
        ])->assertOk()->assertJsonPath('data.status', 'cancelled');

        $this->assertSame('0.00', $casualBal->fresh()->used_days);
        $this->assertSame('7.00', $casualBal->fresh()->available_days);
        $this->assertSame('0.00', $annualBal->fresh()->used_days);
        $this->assertSame('21.00', $annualBal->fresh()->available_days);

        // Calendar endpoint succeeds cleanly
        $this->getJson('/api/leaves/calendar?start_date=' . $day1->copy()->startOfMonth()->format('Y-m-d') . '&end_date=' . $day1->copy()->endOfMonth()->format('Y-m-d'))
            ->assertOk()
            ->assertJsonStructure(['data' => ['leaves', 'holidays']]);
    }
}
