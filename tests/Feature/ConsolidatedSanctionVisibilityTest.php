<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\DisciplinarySanction;
use App\Models\StudentSanctionRecord;
use App\Models\User;
use App\Models\Violation;
use App\Models\ViolationType;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Verifies that a consolidated Prohibited Clothing (type 8) sanction record is
 * visible in the Admin "Student Sanctions" list and that its violation type is
 * resolved reliably — including when the direct violation relationship is
 * unavailable and when the student has no student_number.
 */
class ConsolidatedSanctionVisibilityTest extends TestCase
{
    public function test_consolidated_record_appears_in_admin_student_sanctions(): void
    {
        $this->createTables();
        $admin = $this->createAdmin('admin@example.com');
        $student = $this->createStudent('2024-0001');
        $this->createViolationType(8, 'Prohibited Clothing');
        $this->createDisciplinarySanction(8, '2nd Offense', 'Community service 3 hours');

        $violation = $this->createConfirmedViolation($student, 8);
        $record = $this->createRecord($student, $violation->violation_id, 1);

        $response = $this->actingAs($admin, 'admin')->get(route('admin.sanctions.index'));

        $response->assertOk();
        $response->assertSee('Prohibited Clothing');
        $response->assertSee('2024-0001');
        $response->assertSee('Juan Dela Cruz');

        $this->assertSame('Prohibited Clothing', $record->violation_type_display);
    }

    public function test_record_with_direct_violation_resolves_type(): void
    {
        $this->createTables();
        $student = $this->createStudent('2024-0002');
        $this->createViolationType(8, 'Prohibited Clothing');
        $this->createDisciplinarySanction(8, '2nd Offense', 'Community service 3 hours');

        $violation = $this->createConfirmedViolation($student, 8);
        $record = $this->createRecord($student, $violation->violation_id, 1);

        $this->assertSame('Prohibited Clothing', $record->violation_type_display);
        $this->assertSame(8, $record->violation_type_id);
    }

    public function test_record_without_direct_violation_resolves_type_via_assigned_sanction(): void
    {
        $this->createTables();
        $student = $this->createStudent('2024-0003');
        $this->createViolationType(8, 'Prohibited Clothing');
        $sanction = $this->createDisciplinarySanction(8, '2nd Offense', 'Community service 3 hours');

        // No direct violation; the type must come from the assigned sanction.
        $record = StudentSanctionRecord::create([
            'user_id' => $student->user_id,
            'student_number' => $student->student_number,
            'assigned_sanction_id' => $sanction->disciplinary_sanction_id,
            'status' => StudentSanctionRecord::STATUS_IN_PROGRESS,
            'date_assigned' => now(),
        ]);

        $this->assertSame('Prohibited Clothing', $record->violation_type_display);
        $this->assertSame(8, $record->violation_type_id);
    }

    public function test_null_student_number_is_found_through_user_id(): void
    {
        $this->createTables();
        $admin = $this->createAdmin('admin@example.com');
        $student = $this->createStudent(null);
        $this->assertNull($student->student_number);

        $this->createViolationType(8, 'Prohibited Clothing');
        $this->createDisciplinarySanction(8, '2nd Offense', 'Community service 3 hours');

        $violation = $this->createConfirmedViolation($student, 8);
        $record = $this->createRecord($student, $violation->violation_id, 1);

        // Ownership works by user_id even though student_number is NULL.
        $this->assertSame(1, StudentSanctionRecord::ownedBy($student)->count());

        $response = $this->actingAs($admin, 'admin')->get(route('admin.sanctions.index'));
        $response->assertOk();
        $response->assertSee('Prohibited Clothing');
        $response->assertSee('Juan Dela Cruz');
    }

    public function test_search_by_student_name_finds_consolidated_record(): void
    {
        $this->createTables();
        $admin = $this->createAdmin('admin@example.com');
        $student = $this->createStudent('2024-0004');
        $this->createViolationType(8, 'Prohibited Clothing');
        $this->createDisciplinarySanction(8, '2nd Offense', 'Community service 3 hours');

        $violation = $this->createConfirmedViolation($student, 8);
        $this->createRecord($student, $violation->violation_id, 1);

        $response = $this->actingAs($admin, 'admin')
            ->get(route('admin.sanctions.index', ['record_search' => 'Dela Cruz']));

        $response->assertOk();
        $response->assertSee('Prohibited Clothing');
        $response->assertSee('2024-0004');
    }

    public function test_search_by_violation_type_finds_consolidated_record(): void
    {
        $this->createTables();
        $admin = $this->createAdmin('admin@example.com');
        $student = $this->createStudent('2024-0005');
        $this->createViolationType(8, 'Prohibited Clothing');
        $this->createDisciplinarySanction(8, '2nd Offense', 'Community service 3 hours');

        $violation = $this->createConfirmedViolation($student, 8);
        $this->createRecord($student, $violation->violation_id, 1);

        $response = $this->actingAs($admin, 'admin')
            ->get(route('admin.sanctions.index', ['record_search' => 'Prohibited Clothing']));

        $response->assertOk();
        $response->assertSee('2024-0005');
    }

    public function test_filter_by_violation_type_works_for_consolidated_records(): void
    {
        $this->createTables();
        $admin = $this->createAdmin('admin@example.com');
        $student = $this->createStudent('2024-0006');
        $this->createViolationType(8, 'Prohibited Clothing');
        $this->createDisciplinarySanction(8, '2nd Offense', 'Community service 3 hours');

        $violation = $this->createConfirmedViolation($student, 8);
        $this->createRecord($student, $violation->violation_id, 1);

        $response = $this->actingAs($admin, 'admin')
            ->get(route('admin.sanctions.index', ['record_violation_type' => 8]));

        $response->assertOk();
        $response->assertSee('2024-0006');
        $response->assertSee('Prohibited Clothing');
    }

    public function test_regular_community_service_record_remains_visible(): void
    {
        $this->createTables();
        $admin = $this->createAdmin('admin@example.com');
        $student = $this->createStudent('2024-0007');
        $this->createViolationType(1, 'Cheating');
        $this->createDisciplinarySanction(1, '1st Offense', 'Community service 40 hours');

        $violation = $this->createConfirmedViolation($student, 1);
        $this->createRecord($student, $violation->violation_id, 1);

        $response = $this->actingAs($admin, 'admin')->get(route('admin.sanctions.index'));
        $response->assertOk();
        $response->assertSee('Cheating');
        $response->assertSee('Community service 40 hours');
    }

    public function test_regular_campus_service_record_remains_visible(): void
    {
        $this->createTables();
        $admin = $this->createAdmin('admin@example.com');
        $student = $this->createStudent('2024-0008');
        $this->createViolationType(2, 'Vandalism');
        $this->createDisciplinarySanction(2, '1st Offense', 'Campus service 20 hours');

        $violation = $this->createConfirmedViolation($student, 2);
        $this->createRecord($student, $violation->violation_id, 1);

        $response = $this->actingAs($admin, 'admin')->get(route('admin.sanctions.index'));
        $response->assertOk();
        $response->assertSee('Vandalism');
        $response->assertSee('Campus service 20 hours');
    }

    public function test_other_service_types_are_not_labeled_prohibited_clothing(): void
    {
        $this->createTables();
        $student = $this->createStudent('2024-0009');
        $this->createViolationType(1, 'Cheating');
        $sanction = $this->createDisciplinarySanction(1, '1st Offense', 'Community service 40 hours');

        // A community-service record that is NOT Prohibited Clothing.
        $record = StudentSanctionRecord::create([
            'user_id' => $student->user_id,
            'student_number' => $student->student_number,
            'assigned_sanction_id' => $sanction->disciplinary_sanction_id,
            'status' => StudentSanctionRecord::STATUS_IN_PROGRESS,
            'date_assigned' => now(),
        ]);

        $this->assertSame('Cheating', $record->violation_type_display);
        $this->assertNotSame('Prohibited Clothing', $record->violation_type_display);
    }

    private function createRecord(User $student, int $violationId, int $sanctionId): StudentSanctionRecord
    {
        return StudentSanctionRecord::create([
            'user_id' => $student->user_id,
            'student_number' => $student->student_number,
            'violation_id' => $violationId,
            'assigned_sanction_id' => $sanctionId,
            'status' => StudentSanctionRecord::STATUS_IN_PROGRESS,
            'date_assigned' => now(),
            'cumulative_service_hours' => 3,
        ]);
    }

    private function createConfirmedViolation(User $student, int $violationTypeId): Violation
    {
        return Violation::create([
            'user_id' => $student->user_id,
            'student_number' => $student->student_number,
            'violation_type_id' => $violationTypeId,
            'violation_type' => (string) $violationTypeId,
            'violation_date' => now(),
            'description' => 'Confirmed violation.',
            'recorder_type' => 'admin',
            'recorder_name' => 'Admin One',
            'status' => 'confirmed',
        ]);
    }

    private function createAdmin(string $email): Admin
    {
        return Admin::create([
            'username' => $email,
            'email' => $email,
            'password' => Hash::make('Password123!'),
            'mfa_totp_enabled' => 0,
        ]);
    }

    private function createStudent(?string $studentNumber): User
    {
        return User::create([
            'student_number' => $studentNumber,
            'first_name' => 'Juan',
            'last_name' => 'Dela Cruz',
            'email' => $studentNumber !== null ? $studentNumber . '@example.com' : null,
            'password_hash' => Hash::make('Password123!'),
            'roles_id' => 2,
            'status_id' => 1,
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

    private function createDisciplinarySanction(int $typeId, string $offense, string $sanction): DisciplinarySanction
    {
        return DisciplinarySanction::create([
            'violation_type_id' => $typeId,
            'offense_level' => $offense,
            'disciplinary_sanction' => $sanction,
        ]);
    }

    private function createTables(): void
    {
        foreach ([
            'admins' => function (Blueprint $table): void {
                $table->increments('id');
                $table->string('username')->nullable();
                $table->string('email');
                $table->string('password');
                $table->boolean('mfa_totp_enabled')->default(false);
            },
            'admin_info_tbl' => function (Blueprint $table): void {
                $table->unsignedBigInteger('admin_id')->primary();
                $table->string('firstname')->nullable();
                $table->string('middlename')->nullable();
                $table->string('lastname')->nullable();
                $table->string('role')->nullable();
                $table->unsignedBigInteger('role_id')->nullable();
            },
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
            'student_info_tbl' => function (Blueprint $table): void {
                $table->unsignedBigInteger('user_id')->primary();
                $table->unsignedBigInteger('program_id')->nullable();
                $table->unsignedBigInteger('year_id')->nullable();
                $table->unsignedBigInteger('section_id')->nullable();
                $table->unsignedBigInteger('student_status_id')->nullable();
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
                $table->unsignedInteger('approved_by_admin_id')->nullable();
                $table->dateTime('approved_at')->nullable();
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
                $table->unsignedInteger('cumulative_service_hours')->nullable();
                $table->timestamp('date_assigned')->nullable();
                $table->timestamp('date_completed')->nullable();
                $table->string('proof_path', 500)->nullable();
                $table->string('proof_original_name', 255)->nullable();
                $table->timestamp('proof_submitted_at')->nullable();
                $table->text('proof_notes')->nullable();
                $table->unsignedBigInteger('completion_reviewed_by_admin_id')->nullable();
                $table->timestamp('completion_reviewed_at')->nullable();
                $table->text('completion_remarks')->nullable();
            },
            'sanction_proofs_tbl' => function (Blueprint $table): void {
                $table->increments('proof_id');
                $table->string('proof_code', 32)->nullable();
                $table->unsignedBigInteger('record_id')->nullable();
                $table->string('student_number', 50)->nullable();
                $table->string('disk_path', 500)->nullable();
                $table->string('original_name', 255)->nullable();
                $table->string('mime_type', 120)->nullable();
                $table->unsignedBigInteger('file_size')->nullable();
                $table->char('sha256_hash', 64)->nullable();
                $table->text('notes')->nullable();
                $table->string('status', 20)->default('submitted');
                $table->unsignedBigInteger('reviewed_by_admin_id')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->text('review_remarks')->nullable();
                $table->timestamp('submitted_at')->nullable();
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
                $table->timestamp('read_at')->nullable();
                $table->timestamps();
            },
            'admin_notifications_tbl' => function (Blueprint $table): void {
                $table->increments('id');
                $table->string('type', 50)->nullable();
                $table->string('title')->nullable();
                $table->text('message')->nullable();
                $table->string('target_type', 50)->nullable();
                $table->unsignedBigInteger('target_id')->nullable();
                $table->unsignedBigInteger('recipient_id')->nullable();
                $table->boolean('is_read')->default(false);
                $table->timestamp('read_at')->nullable();
                $table->timestamps();
            },
            'audit_logs' => function (Blueprint $table): void {
                $table->increments('id');
                $table->string('actor_type', 20)->nullable();
                $table->unsignedBigInteger('actor_id')->nullable();
                $table->string('action', 100)->nullable();
                $table->string('module', 100)->nullable();
                $table->text('description')->nullable();
                $table->string('ip_address', 64)->nullable();
                $table->string('user_agent', 500)->nullable();
                $table->timestamp('created_at')->nullable();
            },
        ] as $name => $definition) {
            if (Schema::hasTable($name)) {
                continue;
            }
            Schema::create($name, $definition);
        }
    }
}
