<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\User;
use App\Models\Violation;
use App\Models\ViolationType;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Covers the Admin "Record Student Violation" final submission
 * (POST /admin/violations) for the user_id-based identity model, including
 * students whose student_number is NULL.
 */
class AdminViolationStoreTest extends TestCase
{
    private function createTables(): void
    {
        foreach ([
            'admins' => function (Blueprint $table): void {
                $table->increments('id');
                $table->string('username')->nullable();
                $table->string('email');
                $table->string('password');
            },
            'admin_info_tbl' => function (Blueprint $table): void {
                $table->increments('id');
                $table->unsignedBigInteger('admin_id')->nullable();
                $table->string('firstname')->nullable();
                $table->string('middlename')->nullable();
                $table->string('lastname')->nullable();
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
                $table->unsignedBigInteger('recorded_by_security_id')->nullable();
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
            'prohibited_clothing_service_obligations' => function (Blueprint $table): void {
                $table->bigIncrements('obligation_id');
                $table->unsignedBigInteger('user_id')->index();
                $table->string('student_number')->nullable();
                $table->unsignedInteger('hours_outstanding')->default(0);
                $table->string('status', 20)->default('open');
                $table->unsignedBigInteger('record_id')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->unsignedBigInteger('completed_by_admin_id')->nullable();
                $table->timestamps();
            },
            'prohibited_clothing_service_offenses' => function (Blueprint $table): void {
                $table->bigIncrements('event_id');
                $table->unsignedBigInteger('violation_id')->unique();
                $table->unsignedBigInteger('user_id')->index();
                $table->unsignedBigInteger('obligation_id');
                $table->unsignedInteger('offense_number');
                $table->unsignedInteger('hours_added');
                $table->unsignedInteger('balance_after');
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
                $table->timestamp('read_at')->nullable();
                $table->timestamps();
            },
        ] as $name => $definition) {
            if (! Schema::hasTable($name)) {
                Schema::create($name, $definition);
            }
        }

        DB::table('roles_tbl')->insertOrIgnore([
            ['roles_id' => 2, 'roles_name' => 'Student'],
        ]);
        DB::table('status_tbl')->insertOrIgnore([
            ['status_id' => 1, 'status_name' => 'Active'],
        ]);
    }

    private function createAdmin(): Admin
    {
        return Admin::create([
            'username' => 'admin@example.com',
            'email' => 'admin@example.com',
            'password' => Hash::make('password'),
        ]);
    }

    private function createStudent(?string $studentNumber): User
    {
        return User::create([
            'student_number' => $studentNumber,
            'first_name' => 'Juan',
            'last_name' => 'Dela Cruz',
            'email' => ($studentNumber ?? 'nonumber') . '@example.com',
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

    private function violationPayload(User $student, int $violationTypeId, array $overrides = []): array
    {
        return array_merge([
            'user_id' => $student->user_id,
            'student_number' => $student->student_number,
            'violation_type_id' => $violationTypeId,
            'violation_date' => now()->format('Y-m-d H:i:s'),
            'description' => 'Caught in violation.',
            'identity_confirmed' => true,
        ], $overrides);
    }

    public function test_admin_can_store_violation_for_student_with_null_student_number(): void
    {
        $this->createTables();
        $admin = $this->createAdmin();
        $student = $this->createStudent(null);
        $this->createViolationType(1, 'Cheating');

        $this->actingAs($admin, 'admin')
            ->postJson(
                route('admin.violations.store'),
                $this->violationPayload($student, 1)
            )
            ->assertOk();

        $this->assertSame(1, Violation::count());

        $violation = Violation::firstOrFail();
        $this->assertSame((int) $student->user_id, (int) $violation->user_id);
        $this->assertNull($violation->student_number);
        $this->assertSame(1, (int) $violation->violation_type_id);
    }

    public function test_admin_store_sets_violation_type_id_for_regular_violation(): void
    {
        $this->createTables();
        $admin = $this->createAdmin();
        $student = $this->createStudent('2024-0001');
        $this->createViolationType(1, 'Cheating');

        $this->actingAs($admin, 'admin')
            ->postJson(
                route('admin.violations.store'),
                $this->violationPayload($student, 1)
            )
            ->assertOk();

        $violation = Violation::firstOrFail();
        $this->assertSame(1, (int) $violation->violation_type_id);
        $this->assertSame('2024-0001', $violation->student_number);
    }

    public function test_admin_store_does_not_duplicate_same_day_violation(): void
    {
        $this->createTables();
        $admin = $this->createAdmin();
        $student = $this->createStudent('2024-0001');
        $this->createViolationType(1, 'Cheating');

        $payload = $this->violationPayload($student, 1);

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.violations.store'), $payload)
            ->assertOk();

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.violations.store'), $payload)
            ->assertStatus(422);

        $this->assertSame(1, Violation::count());
    }

    public function test_admin_store_prohibited_clothing_second_offense_creates_cumulative_obligation(): void
    {
        $this->createTables();
        $admin = $this->createAdmin();
        $student = $this->createStudent(null);
        $this->createViolationType(8, 'Prohibited Clothing');

        // A prior confirmed offense makes the new recording the 2nd offense,
        // which is when the cumulative service obligation begins.
        Violation::create([
            'user_id' => (int) $student->user_id,
            'student_number' => $student->student_number,
            'violation_type_id' => 8,
            'violation_date' => now()->subDay(),
            'description' => 'First offense.',
            'status' => 'confirmed',
        ]);

        $this->actingAs($admin, 'admin')
            ->postJson(
                route('admin.violations.store'),
                $this->violationPayload($student, 8)
            )
            ->assertOk();

        $this->assertSame(2, Violation::count());

        $this->assertSame(
            1,
            DB::table('prohibited_clothing_service_obligations')->count()
        );
        $this->assertSame(
            3,
            (int) DB::table('prohibited_clothing_service_obligations')
                ->value('hours_outstanding')
        );
    }
}
