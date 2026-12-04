<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('student_sanction_records_tbl')
            && ! Schema::hasColumn('student_sanction_records_tbl', 'cumulative_service_hours')) {
            Schema::table('student_sanction_records_tbl', function (Blueprint $table): void {
                $table->unsignedInteger('cumulative_service_hours')->nullable();
            });
        }

        if (Schema::hasTable('sanction_proofs_tbl')
            && ! Schema::hasColumn('sanction_proofs_tbl', 'service_hours')) {
            Schema::table('sanction_proofs_tbl', function (Blueprint $table): void {
                $table->unsignedInteger('service_hours')->nullable();
            });
        }


        if (! Schema::hasTable('prohibited_clothing_service_obligations')) {
            Schema::create('prohibited_clothing_service_obligations', function (Blueprint $table): void {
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
                $table->index('merged_into_obligation_id', 'pcs_obl_merged_idx');
                $table->unsignedInteger('merged_hours')->default(0);
                $table->timestamps();
            });
        }

        if (
            Schema::hasTable('prohibited_clothing_service_obligations')
            && ! Schema::hasColumn('prohibited_clothing_service_obligations', 'merged_into_obligation_id')
        ) {
            Schema::table('prohibited_clothing_service_obligations', function (Blueprint $table): void {
                $table->unsignedBigInteger('merged_into_obligation_id')->nullable();
            });
        }

        if (
            Schema::hasTable('prohibited_clothing_service_obligations')
            && ! Schema::hasColumn('prohibited_clothing_service_obligations', 'merged_hours')
        ) {
            Schema::table('prohibited_clothing_service_obligations', function (Blueprint $table): void {
                $table->unsignedInteger('merged_hours')->default(0);
            });
        }

        $mergedIndexExists = collect(Schema::getIndexes('prohibited_clothing_service_obligations'))
            ->contains(fn (array $index): bool => in_array(
                'merged_into_obligation_id',
                array_map('strtolower', (array) ($index['columns'] ?? [])),
                true
            ));

        if (! $mergedIndexExists) {
            Schema::table('prohibited_clothing_service_obligations', function (Blueprint $table): void {
                $table->index(
                    'merged_into_obligation_id',
                    'pcs_obl_merged_idx'
                );
            });
        }

        if (! Schema::hasTable('prohibited_clothing_service_offenses')) {
            Schema::create('prohibited_clothing_service_offenses', function (Blueprint $table): void {
                $table->bigIncrements('event_id');
                $table->unsignedBigInteger('violation_id')->unique();
                $table->unsignedBigInteger('user_id')->index();
                $table->unsignedBigInteger('obligation_id');
$table->index('obligation_id', 'pcs_evt_obligation_idx');
                $table->unsignedInteger('offense_number');
                $table->unsignedInteger('hours_added');
                $table->unsignedInteger('balance_after');
                $table->timestamp('created_at')->nullable();
            });
        }

        if (! Schema::hasTable('prohibited_clothing_service_obligation_events')) {
            Schema::create('prohibited_clothing_service_obligation_events', function (Blueprint $table): void {
                $table->bigIncrements('event_id');
                $table->unsignedBigInteger('obligation_id');
$table->index('obligation_id', 'pcs_evt_obligation_idx');
                $table->unsignedBigInteger('user_id')->index();
                $table->string('event_type', 32);
                $table->unsignedInteger('hours')->default(0);
                $table->unsignedBigInteger('related_obligation_id')->nullable();
                $table->unsignedBigInteger('admin_id')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        $this->normalizeSanctionConfiguration();
        $this->backfillExistingOutstandingObligations();
    }

    public function down(): void
    {
        $this->restoreSanctionConfiguration();

        Schema::dropIfExists('prohibited_clothing_service_obligation_events');
        Schema::dropIfExists('prohibited_clothing_service_offenses');
        Schema::dropIfExists('prohibited_clothing_service_obligations');

        if (Schema::hasTable('student_sanction_records_tbl')
            && Schema::hasColumn('student_sanction_records_tbl', 'cumulative_service_hours')) {
            Schema::table('student_sanction_records_tbl', function (Blueprint $table): void {
                $table->dropColumn('cumulative_service_hours');
            });
        }

        if (Schema::hasTable('sanction_proofs_tbl')
            && Schema::hasColumn('sanction_proofs_tbl', 'service_hours')) {
            Schema::table('sanction_proofs_tbl', function (Blueprint $table): void {
                $table->dropColumn('service_hours');
            });
        }
    }

    private function normalizeSanctionConfiguration(): void
    {
        if (! Schema::hasTable('violation_type_tbl')
            || ! Schema::hasTable('disciplinary_sanctions')) {
            return;
        }

        $typeId = DB::table('violation_type_tbl')
            ->whereRaw('LOWER(TRIM(violation_type)) = ?', ['prohibited clothing'])
            ->value('violation_type_id');

        if ($typeId === null) {
            return;
        }

        if (! Schema::hasTable('prohibited_clothing_sanction_config_backup')) {
            Schema::create('prohibited_clothing_sanction_config_backup', function (Blueprint $table): void {
                $table->unsignedBigInteger('original_id')->nullable();
                $table->unsignedBigInteger('violation_type_id');
                $table->string('offense_level')->nullable();
                $table->text('disciplinary_sanction')->nullable();
                $table->boolean('inserted_by_migration')->default(false);
            });
        }

        if (DB::table('prohibited_clothing_sanction_config_backup')->exists()) {
            return;
        }

        $existing = DB::table('disciplinary_sanctions')
            ->where('violation_type_id', $typeId)
            ->get(['disciplinary_sanction_id', 'violation_type_id', 'offense_level', 'disciplinary_sanction']);

        foreach ($existing as $sanction) {
            DB::table('prohibited_clothing_sanction_config_backup')->insert([
                'original_id' => $sanction->disciplinary_sanction_id,
                'violation_type_id' => $sanction->violation_type_id,
                'offense_level' => $sanction->offense_level,
                'disciplinary_sanction' => $sanction->disciplinary_sanction,
                'inserted_by_migration' => false,
            ]);
        }

        foreach ($existing as $sanction) {
            $isFirstOffense = strtolower(trim((string) $sanction->offense_level)) === '1st offense';
            DB::table('disciplinary_sanctions')
                ->where('disciplinary_sanction_id', $sanction->disciplinary_sanction_id)
                ->update([
                    'disciplinary_sanction' => $isFirstOffense
                        ? 'Warning'
                        : 'Community service 3 hours',
                ]);
        }

        foreach ([
            ['1st Offense', 'Warning'],
            ['2nd Offense', 'Community service 3 hours'],
        ] as [$offense, $text]) {
            $exists = DB::table('disciplinary_sanctions')
                ->where('violation_type_id', $typeId)
                ->whereRaw('LOWER(TRIM(offense_level)) = ?', [strtolower($offense)])
                ->exists();

            if (! $exists) {
                $id = DB::table('disciplinary_sanctions')->insertGetId([
                    'violation_type_id' => $typeId,
                    'offense_level' => $offense,
                    'disciplinary_sanction' => $text,
                ]);

                DB::table('prohibited_clothing_sanction_config_backup')->insert([
                    'original_id' => $id,
                    'violation_type_id' => $typeId,
                    'offense_level' => $offense,
                    'disciplinary_sanction' => null,
                    'inserted_by_migration' => true,
                ]);
            }
        }
    }

    private function backfillExistingOutstandingObligations(): void
    {
        foreach ([
            'violation_tbl',
            'violation_type_tbl',
            'users_tbl',
            'student_sanction_records_tbl',
            'disciplinary_sanctions',
        ] as $table) {
            if (! Schema::hasTable($table)) {
                return;
            }
        }

        if (DB::table('prohibited_clothing_service_offenses')->exists()
            || DB::table('prohibited_clothing_service_obligations')->exists()) {
            return;
        }

        $typeId = DB::table('violation_type_tbl')
            ->whereRaw('LOWER(TRIM(violation_type)) = ?', ['prohibited clothing'])
            ->value('violation_type_id');
        if ($typeId === null) {
            return;
        }

        $violations = DB::table('violation_tbl as v')
            ->leftJoin('users_tbl as u', 'u.student_number', '=', 'v.student_number')
            ->where('v.violation_type_id', $typeId)
            ->where(function ($query): void {
                $query->whereNull('v.status')
                    ->orWhereRaw('LOWER(TRIM(v.status)) = ?', ['confirmed']);
            })
            ->selectRaw('v.violation_id, COALESCE(v.user_id, u.user_id) AS user_id, v.student_number, v.violation_date')
            ->orderBy('v.violation_date')
            ->orderBy('v.violation_id')
            ->get()
            ->filter(fn (object $row): bool => (int) $row->user_id > 0)
            ->groupBy(fn (object $row): int => (int) $row->user_id);

        if ($violations->isEmpty()) {
            return;
        }

        $hasAcceptedProofHistory = Schema::hasTable('sanction_proofs_tbl')
            && Schema::hasColumn('sanction_proofs_tbl', 'status');
        $hasAdminReviewField = Schema::hasColumn(
            'student_sanction_records_tbl',
            'completion_reviewed_by_admin_id'
        );
        $completions = collect();

        if (Schema::hasColumn('student_sanction_records_tbl', 'date_completed')
            && ($hasAcceptedProofHistory || $hasAdminReviewField)) {
            $query = DB::table('student_sanction_records_tbl as ssr')
                ->join('violation_tbl as v', 'v.violation_id', '=', 'ssr.violation_id')
                ->join('disciplinary_sanctions as ds', 'ds.disciplinary_sanction_id', '=', 'ssr.assigned_sanction_id')
                ->leftJoin('users_tbl as u', 'u.student_number', '=', 'ssr.student_number')
                ->where('v.violation_type_id', $typeId)
                ->whereRaw('LOWER(TRIM(ssr.status)) = ?', ['completed'])
                ->whereNotNull('ssr.date_completed')
                ->where(function ($builder): void {
                    $builder->whereRaw("LOWER(ds.disciplinary_sanction) LIKE '%community service%'")
                        ->orWhereRaw("LOWER(ds.disciplinary_sanction) LIKE '%campus service%'");
                })
                ->where(function ($builder) use ($hasAcceptedProofHistory, $hasAdminReviewField): void {
                    if ($hasAcceptedProofHistory) {
                        $builder->whereExists(function ($proofQuery): void {
                            $proofQuery->selectRaw('1')
                                ->from('sanction_proofs_tbl as proof')
                                ->whereColumn('proof.record_id', 'ssr.record_id')
                                ->whereRaw('LOWER(TRIM(proof.status)) = ?', ['accepted']);
                        });
                    }

                    if ($hasAdminReviewField) {
                        $builder->orWhereNotNull('ssr.completion_reviewed_by_admin_id');
                    }
                })
                ->selectRaw('COALESCE(v.user_id, u.user_id) AS user_id, ssr.record_id, ssr.student_number, ssr.violation_id, ssr.date_completed');

            if ($hasAdminReviewField) {
                $query->addSelect('ssr.completion_reviewed_by_admin_id as admin_id');
            } else {
                $query->selectRaw('NULL AS admin_id');
            }

            $completions = $query->get()
                ->filter(fn (object $row): bool => (int) $row->user_id > 0)
                ->groupBy(fn (object $row): int => (int) $row->user_id);
        }

        foreach ($violations as $userId => $studentViolations) {
            $userId = (int) $userId;
            $studentNumber = (string) ($studentViolations->last()->student_number ?? '');
            $timeline = [];
            $offenseNumber = 0;

            foreach ($studentViolations as $violation) {
                $offenseNumber++;
                if ($offenseNumber < 2) {
                    continue;
                }

                $timeline[] = [
                    'type' => 'offense',
                    'at' => (string) $violation->violation_date,
                    'sort' => strtotime((string) $violation->violation_date) ?: 0,
                    'violation_id' => (int) $violation->violation_id,
                    'offense_number' => $offenseNumber,
                ];
            }

            foreach ($completions->get($userId, collect()) as $completion) {
                $timeline[] = [
                    'type' => 'completion',
                    'at' => (string) $completion->date_completed,
                    'sort' => strtotime((string) $completion->date_completed) ?: 0,
                    'record_id' => (int) $completion->record_id,
                    'admin_id' => isset($completion->admin_id) ? (int) $completion->admin_id : null,
                    'student_number' => (string) $completion->student_number,
                ];
            }

            usort($timeline, static function (array $left, array $right): int {
                return ($left['sort'] <=> $right['sort'])
                    ?: (($left['type'] === 'offense' ? 0 : 1) <=> ($right['type'] === 'offense' ? 0 : 1));
            });

            $obligationId = null;
            $balance = 0;
            $openViolationIds = [];

            foreach ($timeline as $event) {
                if ($event['type'] === 'offense') {
                    if ($obligationId === null) {
                        $obligationId = DB::table('prohibited_clothing_service_obligations')->insertGetId([
                            'user_id' => $userId,
                            'student_number' => $studentNumber,
                            'hours_outstanding' => 0,
                            'status' => 'open',
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }

                    $balance += 3;
                    $openViolationIds[] = $event['violation_id'];
                    DB::table('prohibited_clothing_service_offenses')->insert([
                        'violation_id' => $event['violation_id'],
                        'user_id' => $userId,
                        'obligation_id' => $obligationId,
                        'offense_number' => $event['offense_number'],
                        'hours_added' => 3,
                        'balance_after' => $balance,
                        'created_at' => now(),
                    ]);
                    DB::table('prohibited_clothing_service_obligations')
                        ->where('obligation_id', $obligationId)
                        ->update(['hours_outstanding' => $balance, 'updated_at' => now()]);

                    continue;
                }

                if ($obligationId === null || $balance === 0) {
                    continue;
                }

                DB::table('prohibited_clothing_service_obligations')
                    ->where('obligation_id', $obligationId)
                    ->update([
                        'hours_outstanding' => 0,
                        'status' => 'completed',
                        'record_id' => $event['record_id'],
                        'completed_at' => $event['at'],
                        'completed_by_admin_id' => $event['admin_id'],
                        'updated_at' => now(),
                    ]);
                DB::table('student_sanction_records_tbl')
                    ->where('record_id', $event['record_id'])
                    ->update(['cumulative_service_hours' => $balance]);
                DB::table('prohibited_clothing_service_obligation_events')->insert([
                    'obligation_id' => $obligationId,
                    'user_id' => $userId,
                    'event_type' => 'completed',
                    'hours' => $balance,
                    'admin_id' => $event['admin_id'],
                    'created_at' => $event['at'],
                ]);

                $obligationId = null;
                $balance = 0;
                $openViolationIds = [];
            }

            if ($obligationId === null || $balance === 0 || $openViolationIds === []) {
                continue;
            }

            $recordId = DB::table('student_sanction_records_tbl as ssr')
                ->join('violation_tbl as v', 'v.violation_id', '=', 'ssr.violation_id')
                ->join('disciplinary_sanctions as ds', 'ds.disciplinary_sanction_id', '=', 'ssr.assigned_sanction_id')
                ->leftJoin('users_tbl as u', 'u.student_number', '=', 'ssr.student_number')
                ->whereIn('ssr.violation_id', $openViolationIds)
                ->whereRaw('COALESCE(v.user_id, u.user_id) = ?', [$userId])
                ->where(function ($builder): void {
                    $builder->whereNull('ssr.status')
                        ->orWhereRaw('LOWER(TRIM(ssr.status)) <> ?', ['completed']);
                })
                ->where(function ($builder): void {
                    $builder->whereRaw("LOWER(ds.disciplinary_sanction) LIKE '%community service%'")
                        ->orWhereRaw("LOWER(ds.disciplinary_sanction) LIKE '%campus service%'");
                })
                ->orderByDesc('ssr.record_id')
                ->value('ssr.record_id');

            DB::table('prohibited_clothing_service_obligations')
                ->where('obligation_id', $obligationId)
                ->update([
                    'record_id' => $recordId,
                    'updated_at' => now(),
                ]);

            if ($recordId !== null) {
                DB::table('student_sanction_records_tbl')
                    ->where('record_id', $recordId)
                    ->update(['cumulative_service_hours' => $balance]);
            }
        }
    }

    private function restoreSanctionConfiguration(): void
    {
        if (! Schema::hasTable('prohibited_clothing_sanction_config_backup')
            || ! Schema::hasTable('disciplinary_sanctions')) {
            return;
        }

        $backups = DB::table('prohibited_clothing_sanction_config_backup')->get();
        $insertedIds = $backups
            ->where('inserted_by_migration', true)
            ->pluck('original_id')
            ->filter()
            ->all();

        if ($insertedIds !== []) {
            DB::table('disciplinary_sanctions')
                ->whereIn('disciplinary_sanction_id', $insertedIds)
                ->delete();
        }

        foreach ($backups->where('inserted_by_migration', false) as $backup) {
            if ($backup->original_id === null) {
                continue;
            }

            DB::table('disciplinary_sanctions')
                ->where('disciplinary_sanction_id', $backup->original_id)
                ->update([
                    'offense_level' => $backup->offense_level,
                    'disciplinary_sanction' => $backup->disciplinary_sanction,
                ]);
        }

        Schema::dropIfExists('prohibited_clothing_sanction_config_backup');
    }
};
