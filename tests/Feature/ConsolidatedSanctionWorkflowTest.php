<?php

namespace Tests\Feature;

use App\Models\DisciplinarySanction;
use App\Models\SanctionRequest;
use App\Models\StudentSanctionRecord;
use App\Models\User;
use App\Models\Violation;
use App\Models\ViolationType;
use App\Services\ProhibitedClothingSanctionRequestService;
use App\Services\ProhibitedClothingServiceBalanceService;
use App\Services\SanctionRequestDecisionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Consolidated Prohibited Clothing / Dress Code sanction workflow.
 *
 * Covers:
 *  1. Multiple confirmed type-8 violations consolidate into ONE active request.
 *  2. Pending violations stay visible but never enter the request or offense count.
 *  3. A newly confirmed violation joins the existing active request (no duplicate).
 *  4. Approving a consolidated request processes every eligible violation once.
 *  5. Non-type-8 violations keep the individual one-record-per-violation flow.
 *  6. NULL student_number accounts work end to end.
 *  7. Rejection keeps the violation associations for resubmission.
 */
class ConsolidatedSanctionWorkflowTest extends TestCase
{
    private function createTables(): void
    {
        foreach ([
            'users_tbl' => function (Blueprint $table): void {
                $table->increments('user_id');
                $table->string('student_number')->nullable();
                $table->string('first_name')->nullable();
                $table->string('middle_name')->nullable();
                $table->string('last_name')->nullable();
                $table->string('email')->nullable();
                $table->string('password_hash')->nullable();
                $table->unsignedInteger('roles_id')->nullable();
                $table->unsignedInteger('status_id')->nullable();
                $table->timestamp('profile_completed_at')->nullable();
                $table->timestamps();
            },
            'roles_tbl' => function (Blueprint $table): void {
                $table->increments('roles_id');
                $table->string('roles_name');
            },
            'status_tbl' => function (Blueprint $table): void {
                $table->increments('status_id');
                $table->string('status_name');
            },
            'violation_category_tbl' => function (Blueprint $table): void {
                $table->increments('violation_category_id');
                $table->string('category_name');
            },
            'violation_type_tbl' => function (Blueprint $table): void {
                $table->increments('violation_type_id');
                $table->string('violation_type');
                $table->unsignedBigInteger('violation_category_id')->nullable();
                $table->string('severity_level')->nullable();
            },
            'violation_tbl' => function (Blueprint $table): void {
                $table->increments('violation_id');
                $table->unsignedInteger('user_id')->nullable();
                $table->string('student_number')->nullable();
                $table->unsignedInteger('violation_type_id')->nullable();
                $table->string('violation_type')->nullable();
                $table->dateTime('violation_date')->nullable();
                $table->text('description')->nullable();
                $table->unsignedBigInteger('recorder_id')->nullable();
                $table->string('recorder_type', 20)->nullable();
                $table->string('recorder_name', 150)->nullable();
                $table->string('status', 20)->nullable();
                $table->unsignedBigInteger('reviewed_by_admin_id')->nullable();
                $table->dateTime('reviewed_at')->nullable();
                $table->text('review_remarks')->nullable();
            },
            'disciplinary_sanctions' => function (Blueprint $table): void {
                $table->increments('disciplinary_sanction_id');
                $table->unsignedBigInteger('violation_type_id')->nullable();
                $table->string('offense_level')->nullable();
                $table->string('disciplinary_sanction')->nullable();
            },
            'sanction_requests_tbl' => function (Blueprint $table): void {
                $table->increments('request_id');
                $table->unsignedInteger('user_id')->nullable();
                $table->string('student_number')->nullable();
                $table->unsignedInteger('violation_type_id');
                $table->dateTime('request_date')->nullable();
                $table->boolean('is_active')->default(true);
                $table->string('status')->nullable();
                $table->boolean('is_resubmission')->default(false);
                $table->text('decline_reason')->nullable();
                $table->unsignedInteger('approved_by_admin_id')->nullable();
                $table->dateTime('approved_at')->nullable();
            },
            'sanction_request_violations_tbl' => function (Blueprint $table): void {
                $table->unsignedInteger('request_id');
                $table->unsignedInteger('violation_id');
                $table->timestamp('created_at')->nullable();
                $table->primary(['request_id', 'violation_id']);
            },
            'student_sanction_records_tbl' => function (Blueprint $table): void {
                $table->increments('record_id');
                $table->unsignedInteger('user_id')->nullable();
                $table->string('student_number')->nullable();
                $table->unsignedBigInteger('violation_id')->nullable();
                $table->unsignedBigInteger('assigned_sanction_id')->nullable();
                $table->unsignedBigInteger('assigned_by_admin_id')->nullable();
                $table->string('status')->nullable();
                $table->date('deadline_date')->nullable();
                $table->string('designated_office', 255)->nullable();
                $table->date('starting_date')->nullable();
                $table->timestamp('date_assigned')->nullable();
                $table->timestamp('date_completed')->nullable();
                $table->unsignedInteger('cumulative_service_hours')->nullable();
                $table->string('proof_path', 500)->nullable();
                $table->string('proof_access_key', 100)->nullable();
                $table->string('proof_original_name', 255)->nullable();
                $table->timestamp('proof_submitted_at')->nullable();
                $table->text('proof_notes')->nullable();
                $table->unsignedBigInteger('completion_reviewed_by_admin_id')->nullable();
                $table->timestamp('completion_reviewed_at')->nullable();
                $table->text('completion_remarks')->nullable();
                $table->text('reopen_reason')->nullable();
                $table->timestamp('reopened_at')->nullable();
                $table->unsignedBigInteger('reopened_by_admin_id')->nullable();
            },
            'prohibited_clothing_service_obligations' => function (Blueprint $table): void {
                $table->bigIncrements('obligation_id');
                $table->unsignedBigInteger('user_id')->index();
                $table->string('student_number')->nullable()->index();
                $table->unsignedInteger('hours_outstanding')->default(0);
                $table->string('status', 20)->default('open')->index();
                $table->unsignedBigInteger('record_id')->nullable()->index();
                $table->timestamp('completed_at')->nullable();
                $table->unsignedBigInteger('completed_by_admin_id')->nullable();
                $table->timestamp('reopened_at')->nullable();
                $table->unsignedBigInteger('reopened_by_admin_id')->nullable();
                $table->unsignedBigInteger('merged_into_obligation_id')->nullable();
                $table->unsignedInteger('merged_hours')->default(0);
                $table->timestamps();
            },
            'prohibited_clothing_service_offenses' => function (Blueprint $table): void {
                $table->bigIncrements('event_id');
                $table->unsignedBigInteger('violation_id')->unique();
                $table->unsignedBigInteger('user_id')->index();
                $table->unsignedBigInteger('obligation_id')->index();
                $table->unsignedInteger('offense_number');
                $table->unsignedInteger('hours_added');
                $table->unsignedInteger('balance_after');
                $table->timestamp('created_at')->nullable();
            },
            'prohibited_clothing_service_obligation_events' => function (Blueprint $table): void {
                $table->bigIncrements('event_id');
                $table->unsignedBigInteger('obligation_id')->index();
                $table->unsignedBigInteger('user_id')->index();
                $table->string('event_type', 32);
                $table->unsignedInteger('hours')->default(0);
                $table->unsignedBigInteger('related_obligation_id')->nullable();
                $table->unsignedBigInteger('admin_id')->nullable();
                $table->timestamp('created_at')->nullable();
            },
            'notifications_tbl' => function (Blueprint $table): void {
                $table->increments('notification_id');
                $table->string('student_number')->nullable();
                $table->string('recipient_type', 20)->nullable();
                $table->unsignedBigInteger('recipient_id')->nullable();
                $table->string('notification_type', 50)->nullable();
                $table->string('title')->nullable();
                $table->text('message')->nullable();
                $table->string('target_type', 50)->nullable();
                $table->unsignedBigInteger('target_id')->nullable();
                $table->boolean('is_read')->default(false);
                $table->timestamp('created_at')->nullable();
            },
            'audit_logs' => function (Blueprint $table): void {
                $table->increments('id');
                $table->string('actor_type', 20)->nullable();
                $table->unsignedBigInteger('actor_id')->nullable();
                $table->string('action', 100)->nullable();
                $table->string('module', 100)->nullable();
                $table->text('description')->nullable();
                $table->timestamp('created_at')->nullable();
            },
        ] as $name => $definition) {
            if (! Schema::hasTable($name)) {
                Schema::create($name, $definition);
            }
        }

        DB::table('roles_tbl')->insert(['roles_id' => 2, 'roles_name' => 'Student']);
        DB::table('status_tbl')->insert(['status_id' => 1, 'status_name' => 'Active']);
    }

    private function createStudent(?string $studentNumber = '2026-0001'): User
    {
        return User::create([
            'student_number' => $studentNumber,
            'first_name' => 'Juan',
            'last_name' => 'Dela Cruz',
            'email' => $studentNumber !== null ? $studentNumber . '@example.com' : null,
            'password_hash' => Hash::make('Password123!'),
            'roles_id' => 2,
            'status_id' => 1,
            'profile_completed_at' => now()->subDay(),
        ]);
    }

    private function createViolationType(int $id, string $type): void
    {
        ViolationType::create([
            'violation_type_id' => $id,
            'violation_type' => $type,
            'violation_category_id' => 1,
            'severity_level' => 1,
        ]);
    }

    private function createDisciplinarySanction(int $typeId, string $offense, string $sanction): void
    {
        DisciplinarySanction::create([
            'violation_type_id' => $typeId,
            'offense_level' => $offense,
            'disciplinary_sanction' => $sanction,
        ]);
    }

    private function createViolation(
        User $student,
        int $typeId,
        string $status,
        ?string $date = null
    ): Violation {
        return Violation::create([
            'user_id' => $student->user_id,
            'student_number' => $student->student_number,
            'violation_type_id' => $typeId,
            'violation_type' => (string) $typeId,
            'violation_date' => $date ?: now(),
            'description' => 'Recorded violation.',
            'recorder_type' => 'admin',
            'recorder_name' => 'Admin One',
            'status' => $status,
        ]);
    }

    private function createActiveRequest(User $student, int $typeId): SanctionRequest
    {
        return SanctionRequest::create([
            'user_id' => $student->user_id,
            'student_number' => $student->student_number,
            'violation_type_id' => $typeId,
            'request_date' => now(),
            'is_active' => true,
            'status' => 'Pending',
        ]);
    }

    public function test_multiple_confirmed_prohibited_clothing_violations_consolidate_into_one_request(): void
    {
        $this->createTables();
        $student = $this->createStudent('2026-0001');
        $this->createViolationType(8, 'Prohibited Clothing');

        $first = $this->createViolation($student, 8, 'confirmed', '2026-01-01 09:00:00');
        $second = $this->createViolation($student, 8, 'confirmed', '2026-01-02 09:00:00');

        $service = app(ProhibitedClothingSanctionRequestService::class);

        $this->assertSame(2, $service->groupableViolations($student, 8)->count());
        $this->assertNull($service->activeRequest($student, 8));

        $request = $this->createActiveRequest($student, 8);
        $linked = $service->syncEligibleViolations($request, $student, 8);

        $this->assertSame([(int) $first->violation_id, (int) $second->violation_id], $linked);
        $this->assertSame(1, SanctionRequest::where('violation_type_id', 8)->where('is_active', true)->count());
        $this->assertSame(2, DB::table('sanction_request_violations_tbl')->count());
    }

    public function test_pending_violations_stay_visible_but_are_not_included_or_counted(): void
    {
        $this->createTables();
        $student = $this->createStudent('2026-0002');
        $this->createViolationType(8, 'Prohibited Clothing');

        $this->createViolation($student, 8, 'confirmed', '2026-01-01 09:00:00');
        $this->createViolation($student, 8, 'pending', '2026-01-02 09:00:00');

        $service = app(ProhibitedClothingSanctionRequestService::class);

        // Only the confirmed violation is groupable.
        $this->assertSame(1, $service->groupableViolations($student, 8)->count());
        // The pending violation remains visible via its own query.
        $this->assertSame(1, $service->pendingViolations($student, 8)->count());
        // Pending does not shift the effective offense number.
        $this->assertSame(1, app(ProhibitedClothingServiceBalanceService::class)->effectiveOffenseNumber((int) $student->user_id, 8));
    }

    public function test_new_confirmed_violation_joins_existing_active_request_without_duplicate(): void
    {
        $this->createTables();
        $student = $this->createStudent('2026-0003');
        $this->createViolationType(8, 'Prohibited Clothing');

        $first = $this->createViolation($student, 8, 'confirmed', '2026-01-01 09:00:00');
        $service = app(ProhibitedClothingSanctionRequestService::class);

        $request = $this->createActiveRequest($student, 8);
        $service->syncEligibleViolations($request, $student, 8);
        $this->assertSame(1, DB::table('sanction_request_violations_tbl')->count());

        // A second violation is confirmed while the request is still active.
        $second = $this->createViolation($student, 8, 'confirmed', '2026-01-02 09:00:00');
        $service->attachNewlyConfirmedViolation($second);

        // Still exactly one active request, now carrying both violations.
        $this->assertSame(1, SanctionRequest::where('violation_type_id', 8)->where('is_active', true)->count());
        $this->assertSame(2, DB::table('sanction_request_violations_tbl')->count());
        $this->assertSame(
            [(int) $first->violation_id, (int) $second->violation_id],
            DB::table('sanction_request_violations_tbl')->orderBy('violation_id')->pluck('violation_id')->map(fn ($id) => (int) $id)->all()
        );
    }

    public function test_consolidated_approval_processes_every_eligible_violation_once(): void
    {
        $this->createTables();
        $student = $this->createStudent('2026-0004');
        $this->createViolationType(8, 'Prohibited Clothing');
        $this->createDisciplinarySanction(8, '1st Offense', 'Warning');
        $this->createDisciplinarySanction(8, '2nd Offense', 'Community service 3 hours');

        $this->createViolation($student, 8, 'confirmed', '2026-01-01 09:00:00');
        $this->createViolation($student, 8, 'confirmed', '2026-01-02 09:00:00');
        $this->createViolation($student, 8, 'confirmed', '2026-01-03 09:00:00');

        $service = app(ProhibitedClothingSanctionRequestService::class);
        $request = $this->createActiveRequest($student, 8);
        $service->syncEligibleViolations($request, $student, 8);

        app(SanctionRequestDecisionService::class)->finalize(
            $request,
            SanctionRequestDecisionService::DECISION_APPROVED,
            'admin',
            1,
            'the Office of Student Services',
            'Administrator',
            [
                'assigned_by_admin_id' => 1,
                'date_assigned' => now(),
                'deadline_date' => now()->addDays(7),
                'designated_office' => 'Library',
                'starting_date' => now()->addDay()->startOfDay(),
            ]
        );

        $request->refresh();
        $this->assertFalse((bool) $request->is_active);
        $this->assertSame('Approved', $request->status);

        // One cumulative obligation, one sanction record, and one offense event
        // per eligible offense (offenses 2 and 3; offense 1 is a warning).
        $this->assertSame(1, DB::table('prohibited_clothing_service_obligations')->count());
        $this->assertSame(6, (int) DB::table('prohibited_clothing_service_obligations')->value('hours_outstanding'));
        $this->assertSame(2, DB::table('prohibited_clothing_service_offenses')->count());

        $records = StudentSanctionRecord::where('user_id', $student->user_id)->get();
        $this->assertSame(1, $records->count());
        $this->assertSame(6, (int) $records->first()->cumulative_service_hours);
        $this->assertSame('Library', $records->first()->designated_office);
        $this->assertNotNull($records->first()->starting_date);
        $this->assertNotNull($records->first()->deadline_date);

        // Re-processing the same request is refused and creates nothing new.
        try {
            app(SanctionRequestDecisionService::class)->finalize(
                $request,
                SanctionRequestDecisionService::DECISION_APPROVED,
                'admin',
                1,
                'the Office of Student Services',
                'Administrator',
                ['assigned_by_admin_id' => 1, 'date_assigned' => now()]
            );
            $this->fail('Expected a ValidationException for an already-processed request.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('sanction_request', $e->errors());
        }

        $this->assertSame(1, DB::table('prohibited_clothing_service_obligations')->count());
        $this->assertSame(2, DB::table('prohibited_clothing_service_offenses')->count());
        $this->assertSame(1, StudentSanctionRecord::where('user_id', $student->user_id)->count());
    }

    public function test_other_violation_types_keep_individual_sanction_records(): void
    {
        $this->createTables();
        $student = $this->createStudent('2026-0005');
        $this->createViolationType(1, 'Cheating');
        $this->createDisciplinarySanction(1, '1st Offense', 'Community service 20 hours');

        $this->createViolation($student, 1, 'confirmed', '2026-01-01 09:00:00');
        $this->createViolation($student, 1, 'confirmed', '2026-01-02 09:00:00');

        $service = app(ProhibitedClothingSanctionRequestService::class);
        $this->assertFalse($service->supports(ViolationType::find(1)));

        $request = $this->createActiveRequest($student, 1);
        $request->violations()->sync(
            Violation::where('user_id', $student->user_id)->pluck('violation_id')->all()
        );

        app(SanctionRequestDecisionService::class)->finalize(
            $request,
            SanctionRequestDecisionService::DECISION_APPROVED,
            'admin',
            1,
            'the Office of Student Services',
            'Administrator',
            ['assigned_by_admin_id' => 1, 'date_assigned' => now()]
        );

        // Non-consolidated types still produce one record per violation.
        $this->assertSame(2, StudentSanctionRecord::where('user_id', $student->user_id)->count());
        $this->assertSame(0, DB::table('prohibited_clothing_service_obligations')->count());
    }

    public function test_null_student_number_is_supported_end_to_end(): void
    {
        $this->createTables();
        $student = $this->createStudent(null);
        $this->assertNull($student->student_number);

        $this->createViolationType(8, 'Prohibited Clothing');
        $this->createDisciplinarySanction(8, '1st Offense', 'Warning');
        $this->createDisciplinarySanction(8, '2nd Offense', 'Community service 3 hours');

        $this->createViolation($student, 8, 'confirmed', '2026-01-01 09:00:00');
        $this->createViolation($student, 8, 'confirmed', '2026-01-02 09:00:00');

        $service = app(ProhibitedClothingSanctionRequestService::class);
        $this->assertSame(2, $service->groupableViolations($student, 8)->count());

        $request = $this->createActiveRequest($student, 8);
        $service->syncEligibleViolations($request, $student, 8);

        app(SanctionRequestDecisionService::class)->finalize(
            $request,
            SanctionRequestDecisionService::DECISION_APPROVED,
            'admin',
            1,
            'the Office of Student Services',
            'Administrator',
            ['assigned_by_admin_id' => 1, 'date_assigned' => now()]
        );

        $record = StudentSanctionRecord::ownedBy($student)->first();
        $this->assertNotNull($record);
        $this->assertSame((int) $student->user_id, (int) $record->user_id);
        $this->assertNull($record->student_number);

        // Ownership scoping matches by user_id, never by a NULL number.
        $this->assertSame(1, StudentSanctionRecord::ownedBy($student)->count());

        // A notification was addressed to the account (recipient_id), not the
        // NULL student number.
        $notification = DB::table('notifications_tbl')
            ->where('recipient_type', 'student')
            ->where('recipient_id', $student->user_id)
            ->first();
        $this->assertNotNull($notification);
    }

    public function test_rejection_keeps_violation_associations_for_resubmission(): void
    {
        $this->createTables();
        $student = $this->createStudent('2026-0006');
        $this->createViolationType(8, 'Prohibited Clothing');

        $this->createViolation($student, 8, 'confirmed', '2026-01-01 09:00:00');
        $this->createViolation($student, 8, 'confirmed', '2026-01-02 09:00:00');

        $service = app(ProhibitedClothingSanctionRequestService::class);
        $request = $this->createActiveRequest($student, 8);
        $service->syncEligibleViolations($request, $student, 8);

        app(SanctionRequestDecisionService::class)->finalize(
            $request,
            SanctionRequestDecisionService::DECISION_DECLINED,
            'admin',
            1,
            'the Office of Student Services',
            'Administrator',
            [],
            'Declined for testing.'
        );

        $request->refresh();
        $this->assertFalse((bool) $request->is_active);
        $this->assertSame('Declined', $request->status);

        // The violations remain linked and groupable (declined, not approved).
        $this->assertSame(2, DB::table('sanction_request_violations_tbl')->count());
        $this->assertSame(2, $service->groupableViolations($student, 8)->count());
    }

    public function test_new_post_completion_violation_starts_a_fresh_service_cycle(): void
    {
        $this->createTables();
        $student = $this->createStudent('2026-0099');
        $this->createViolationType(8, 'Prohibited Clothing');
        $this->createDisciplinarySanction(8, '1st Offense', 'Warning');
        $this->createDisciplinarySanction(8, '2nd Offense', 'Community service 3 hours');

        $policy = app(ProhibitedClothingServiceBalanceService::class);

        for ($offense = 1; $offense <= 5; $offense++) {
            $violation = $this->createViolation(
                $student,
                8,
                'confirmed',
                now()->subDays(6 - $offense)->toDateTimeString()
            );
            $policy->processEffectiveViolation($violation);
        }

        $oldObligation = DB::table('prohibited_clothing_service_obligations')
            ->where('user_id', $student->user_id)
            ->where('status', 'open')
            ->first();

        $this->assertNotNull($oldObligation);
        $this->assertSame(12, (int) $oldObligation->hours_outstanding);

        DB::table('prohibited_clothing_service_obligations')
            ->where('obligation_id', $oldObligation->obligation_id)
            ->update([
                'hours_outstanding' => 0,
                'status' => 'completed',
                'completed_at' => now()->subSecond(),
                'updated_at' => now(),
            ]);

        // Simulate a confirmed sixth violation whose balance event was missed
        // by the recording request; the student record page must reconcile it.
        $sixthViolation = $this->createViolation(
            $student,
            8,
            'confirmed',
            now()->toDateTimeString()
        );

        $policy->ensureLatestPostCompletionViolationProcessed($student);

        $newObligation = DB::table('prohibited_clothing_service_obligations')
            ->where('user_id', $student->user_id)
            ->where('status', 'open')
            ->orderByDesc('obligation_id')
            ->first();

        $this->assertNotNull($newObligation);
        $this->assertNotSame(
            (int) $oldObligation->obligation_id,
            (int) $newObligation->obligation_id
        );
        $this->assertSame(3, (int) $newObligation->hours_outstanding);
        $this->assertSame(
            6,
            (int) DB::table('prohibited_clothing_service_offenses')
                ->where('violation_id', $sixthViolation->violation_id)
                ->value('offense_number')
        );
    }
}
