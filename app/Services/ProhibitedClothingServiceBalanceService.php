<?php

namespace App\Services;

use App\Models\DisciplinarySanction;
use App\Models\StudentSanctionRecord;
use App\Models\User;
use App\Models\Violation;
use App\Models\ViolationType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class ProhibitedClothingServiceBalanceService
{
    public const VIOLATION_TYPE_NAME = 'Prohibited Clothing';
    public const HOURS_PER_OFFENSE = 3;

    public function appliesToType(?ViolationType $type): bool
    {
        return $type !== null
            && mb_strtolower(trim((string) $type->violation_type)) === mb_strtolower(self::VIOLATION_TYPE_NAME);
    }

    /**
     * The canonical "Prohibited Clothing" violation type, matched by name so
     * the rule follows the reference data rather than assuming a fixed id.
     */
    public function prohibitedClothingType(): ?ViolationType
    {
        static $cached = null;

        if ($cached === null) {
            $cached = ViolationType::query()
                ->whereRaw('LOWER(TRIM(violation_type)) = ?', [mb_strtolower(self::VIOLATION_TYPE_NAME)])
                ->first();
        }

        return $cached;
    }

    public function appliesToViolation(?Violation $violation): bool
    {
        return $violation !== null
            && $this->appliesToType($violation->resolvedViolationType());
    }

    public function policySanctionText(int $offenseNumber): string
    {
        return $offenseNumber <= 1
            ? 'Warning Only'
            : 'Community Service 3 hours';
    }

    public function effectiveOffenseNumber(int $userId, int $violationTypeId): int
    {
        return app(OffenseNumberService::class)
            ->eligibleViolations($userId, $violationTypeId)
            ->filter(fn (Violation $row): bool => $row->status === null
                || strtolower(trim((string) $row->status)) === Violation::STATUS_CONFIRMED)
            ->count();
    }

    public function effectiveOffenseNumberForViolation(Violation $violation, ?int $userId = null): ?int
    {
        $typeId = (int) $violation->resolvedViolationType()?->violation_type_id;
        $userId = $userId ?? (int) $violation->user_id;

        if ($typeId <= 0 || $userId <= 0) {
            return null;
        }

        $eligible = app(OffenseNumberService::class)
            ->eligibleViolations($userId, $typeId)
            ->filter(fn (Violation $row): bool => $row->status === null
                || strtolower(trim((string) $row->status)) === Violation::STATUS_CONFIRMED)
            ->values();
        $index = $eligible->search(
            fn (Violation $row): bool => (int) $row->violation_id === (int) $violation->violation_id
        );

        return $index === false ? null : $index + 1;
    }

    public function configuredSanction(int $violationTypeId, int $offenseNumber): ?DisciplinarySanction
    {
        $type = ViolationType::query()->find($violationTypeId);

        if (! $this->appliesToType($type)) {
            return null;
        }

        $offenseLevel = app(OffenseNumberService::class)->formatOffenseLevel(
            max(1, $offenseNumber)
        );

        return DisciplinarySanction::query()
            ->where('violation_type_id', $violationTypeId)
            ->whereRaw('LOWER(TRIM(offense_level)) = ?', [mb_strtolower($offenseLevel)])
            ->first()
            ?? DisciplinarySanction::query()
                ->where('violation_type_id', $violationTypeId)
                ->whereRaw("LOWER(disciplinary_sanction) LIKE '%community service%'")
                ->orderBy('disciplinary_sanction_id')
                ->first();
    }

    /**
     * Repair a missed service-balance event when a new confirmed violation is
     * recorded after the student's previous obligation was completed.
     *
     * This is intentionally limited to the latest post-completion violation.
     * It does not replay old violations from a completed cycle.
     */
    public function ensureLatestPostCompletionViolationProcessed(User $student): void
    {
        if ((int) $student->user_id <= 0 || ! $this->tablesAvailable()) {
            return;
        }

        $type = $this->prohibitedClothingType();

        if (! $type) {
            return;
        }

        DB::transaction(function () use ($student, $type): void {
            app(OffenseNumberService::class)->lockStudent((int) $student->user_id);

            $latestCompletedAt = DB::table('prohibited_clothing_service_obligations')
                ->where('user_id', (int) $student->user_id)
                ->where('status', 'completed')
                ->max('completed_at');

            if (! $latestCompletedAt) {
                return;
            }

            $query = Violation::query()
                ->where('violation_type_id', (int) $type->violation_type_id)
                ->where(function ($owned) use ($student): void {
                    $owned->where('user_id', (int) $student->user_id);

                    if ($student->student_number) {
                        $owned->orWhere(function ($legacy) use ($student): void {
                            $legacy->whereNull('user_id')
                                ->where('student_number', $student->student_number);
                        });
                    }
                })
                ->where(function ($effective): void {
                    $effective->whereNull('status')
                        ->orWhere('status', Violation::STATUS_CONFIRMED);
                })
                ->where('violation_date', '>', $latestCompletedAt)
                ->orderByDesc('violation_date')
                ->orderByDesc('violation_id');

            $latest = $query->lockForUpdate()->first();

            if (! $latest) {
                return;
            }

            $alreadyProcessed = DB::table('prohibited_clothing_service_offenses')
                ->where('violation_id', (int) $latest->violation_id)
                ->exists();

            if (! $alreadyProcessed) {
                $this->processEffectiveViolation($latest);
            }
        });
    }

    public function outstandingHours(int $userId): int
    {
        if ($userId <= 0 || ! $this->tablesAvailable()) {
            return 0;
        }

        return (int) (DB::table('prohibited_clothing_service_obligations')
            ->where('user_id', $userId)
            ->where('status', 'open')
            ->sum('hours_outstanding'));
    }

    public function outstandingHoursForRecord(int $recordId): int
    {
        if ($recordId <= 0 || ! $this->tablesAvailable()) {
            return 0;
        }

        return (int) (DB::table('prohibited_clothing_service_obligations')
            ->where('record_id', $recordId)
            ->where('status', 'open')
            ->value('hours_outstanding') ?? 0);
    }

    public function openObligation(int $userId, bool $lock = false): ?object
    {
        if ($userId <= 0 || ! $this->tablesAvailable()) {
            return null;
        }

        $query = DB::table('prohibited_clothing_service_obligations')
            ->where('user_id', $userId)
            ->where('status', 'open')
            ->orderByDesc('obligation_id');

        if ($lock) {
            $query->lockForUpdate();
        }

        $obligation = $query->first();

        return $obligation ?: null;
    }

    /**
     * Add the 3-hour increment once the violation is effective. The student row
     * lock serializes confirmations and the unique event key is the final
     * idempotency guard.
     */
    public function processEffectiveViolation(Violation $violation): void
    {
        if (! $this->appliesToViolation($violation) || ! $this->tablesAvailable()) {
            return;
        }

        $userId = (int) ($violation->user_id ?: User::query()
            ->where('student_number', $violation->student_number)
            ->value('user_id'));

        if ($userId <= 0) {
            return;
        }

        DB::transaction(function () use ($violation, $userId): void {
            app(OffenseNumberService::class)->lockStudent($userId);

            $lockedViolation = Violation::query()
                ->whereKey($violation->violation_id)
                ->lockForUpdate()
                ->first();

            if (! $lockedViolation || ! $lockedViolation->is_effective) {
                return;
            }

            $offenseNumber = $this->effectiveOffenseNumberForViolation($lockedViolation, $userId);
            if ($offenseNumber === null) {
                return;
            }
            if ($offenseNumber < 2) {
                return;
            }

            $alreadyProcessed = DB::table('prohibited_clothing_service_offenses')
                ->where('violation_id', $lockedViolation->violation_id)
                ->exists();

            if ($alreadyProcessed) {
                return;
            }

            $obligation = $this->openObligation($userId, true);

            if (! $obligation) {
                $obligationId = DB::table('prohibited_clothing_service_obligations')->insertGetId([
                    'user_id' => $userId,
                    'student_number' => $lockedViolation->student_number,
                    'hours_outstanding' => 0,
                    'status' => 'open',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $obligation = DB::table('prohibited_clothing_service_obligations')
                    ->where('obligation_id', $obligationId)
                    ->lockForUpdate()
                    ->first();
            }

            $newBalance = (int) $obligation->hours_outstanding + self::HOURS_PER_OFFENSE;

            DB::table('prohibited_clothing_service_offenses')->insert([
                'violation_id' => $lockedViolation->violation_id,
                'user_id' => $userId,
                'obligation_id' => $obligation->obligation_id,
                'offense_number' => $offenseNumber,
                'hours_added' => self::HOURS_PER_OFFENSE,
                'balance_after' => $newBalance,
                'created_at' => now(),
            ]);

            DB::table('prohibited_clothing_service_obligations')
                ->where('obligation_id', $obligation->obligation_id)
                ->update([
                    'hours_outstanding' => $newBalance,
                    'updated_at' => now(),
                ]);

            if ($obligation->record_id) {
                $this->syncAssignedRecordBalance((int) $obligation->record_id, $newBalance);
            }
        });
    }

    /**
     * Reuse the one sanction record for an open cumulative obligation.
     */
    public function assignRecord(
        User $student,
        Violation $violation,
        ?DisciplinarySanction $sanction,
        array $attributes
    ): ?StudentSanctionRecord {
        if (! $this->tablesAvailable()) {
            return null;
        }

        app(OffenseNumberService::class)->lockStudent((int) $student->user_id);
        $obligation = $this->openObligation((int) $student->user_id, true);

        if (! $obligation || (int) $obligation->hours_outstanding < self::HOURS_PER_OFFENSE) {
            return null;
        }

        $record = $obligation->record_id
            ? StudentSanctionRecord::query()->whereKey($obligation->record_id)->lockForUpdate()->first()
            : null;

        $values = array_merge($attributes, [
            'student_number' => $student->student_number,
            'assigned_sanction_id' => $sanction?->disciplinary_sanction_id,
            'cumulative_service_hours' => (int) $obligation->hours_outstanding,
        ]);

        // Identity is users_tbl.user_id; never rely on a possibly-NULL
        // student_number. Stamp the owning account so the record stays linked
        // to the student even when the number has not been assigned yet.
        if (StudentSanctionRecord::supportsUserId()) {
            $values['user_id'] = (int) $student->user_id;
        }

        if ($record) {
            $record->update($values);
        } else {
            $values['violation_id'] = $violation->violation_id;
            $record = StudentSanctionRecord::query()->create($values);
            DB::table('prohibited_clothing_service_obligations')
                ->where('obligation_id', $obligation->obligation_id)
                ->update([
                    'record_id' => $record->record_id,
                    'updated_at' => now(),
                ]);
        }

        return $record->refresh();
    }

    public function completeRecord(StudentSanctionRecord $record, int $adminId): void
    {
        if (! $this->tablesAvailable()) {
            return;
        }

        $obligation = DB::table('prohibited_clothing_service_obligations')
            ->where('record_id', $record->record_id)
            ->where('status', 'open')
            ->lockForUpdate()
            ->first();

        if (! $obligation) {
            throw ValidationException::withMessages([
                'sanction_record' => 'This sanction record is not linked to the active Prohibited Clothing service obligation.',
            ]);
        }

        if ($obligation->status !== 'open'
            || (int) $obligation->hours_outstanding !== (int) $record->cumulative_service_hours) {
            throw ValidationException::withMessages([
                'sanction_record' => 'The submitted proof does not cover the entire outstanding Prohibited Clothing service obligation.',
            ]);
        }

        $proofHours = Schema::hasTable('sanction_proofs_tbl')
            && Schema::hasColumn('sanction_proofs_tbl', 'service_hours')
            ? DB::table('sanction_proofs_tbl')
                ->where('record_id', $record->record_id)
                ->where('status', 'submitted')
                ->orderByDesc('submitted_at')
                ->orderByDesc('proof_id')
                ->value('service_hours')
            : null;

        if ($proofHours === null || (int) $proofHours !== (int) $obligation->hours_outstanding) {
            throw ValidationException::withMessages([
                'sanction_record' => 'This proof was not submitted for the entire current service balance. Ask the student to submit proof for the complete outstanding obligation.',
            ]);
        }

        DB::table('prohibited_clothing_service_obligations')
            ->where('obligation_id', $obligation->obligation_id)
            ->update([
                'hours_outstanding' => 0,
                'status' => 'completed',
                'completed_at' => now(),
                'completed_by_admin_id' => $adminId,
                'updated_at' => now(),
            ]);

        $this->recordObligationEvent(
            (int) $obligation->obligation_id,
            (int) $obligation->user_id,
            'completed',
            (int) $obligation->hours_outstanding,
            null,
            $adminId
        );
    }

    public function reopenRecord(StudentSanctionRecord $record, int $adminId): bool
    {
        if (! $this->tablesAvailable()) {
            return false;
        }

        $userId = (int) User::query()
            ->where('student_number', $record->student_number)
            ->value('user_id');
        if ($userId > 0) {
            app(OffenseNumberService::class)->lockStudent($userId);
        }

        $obligation = DB::table('prohibited_clothing_service_obligations')
            ->where('record_id', $record->record_id)
            ->where('status', 'completed')
            ->orderByDesc('obligation_id')
            ->lockForUpdate()
            ->first();

        if (! $obligation || $obligation->status !== 'completed') {
            return false;
        }

        $openObligation = $this->openObligation((int) $obligation->user_id, true);
        $restoredHours = max(0, (int) $record->cumulative_service_hours);

        if ($openObligation && (int) $openObligation->obligation_id !== (int) $obligation->obligation_id) {
            $newBalance = (int) $openObligation->hours_outstanding + $restoredHours;

            DB::table('prohibited_clothing_service_obligations')
                ->where('obligation_id', $openObligation->obligation_id)
                ->update([
                    'hours_outstanding' => $newBalance,
                    'updated_at' => now(),
                ]);

            if ($openObligation->record_id) {
                $this->syncAssignedRecordBalance((int) $openObligation->record_id, $newBalance);
            }

            DB::table('prohibited_clothing_service_obligations')
                ->where('obligation_id', $obligation->obligation_id)
                ->update([
                    'status' => 'reopened_merged',
                    'merged_into_obligation_id' => $openObligation->obligation_id,
                    'merged_hours' => $restoredHours,
                    'reopened_at' => now(),
                    'reopened_by_admin_id' => $adminId,
                    'updated_at' => now(),
                ]);

            $this->recordObligationEvent(
                (int) $obligation->obligation_id,
                (int) $obligation->user_id,
                'reopened_merged',
                $restoredHours,
                (int) $openObligation->obligation_id,
                $adminId
            );
            $this->recordObligationEvent(
                (int) $openObligation->obligation_id,
                (int) $obligation->user_id,
                'balance_merged',
                $newBalance,
                (int) $obligation->obligation_id,
                $adminId
            );

            return true;
        }

        DB::table('prohibited_clothing_service_obligations')
            ->where('obligation_id', $obligation->obligation_id)
            ->update([
                'hours_outstanding' => $restoredHours,
                'status' => 'open',
                'reopened_at' => now(),
                'reopened_by_admin_id' => $adminId,
                'updated_at' => now(),
            ]);

        $this->recordObligationEvent(
            (int) $obligation->obligation_id,
            (int) $obligation->user_id,
            'reopened',
            $restoredHours,
            null,
            $adminId
        );

        return false;
    }

    public function offenseNumberForRecord(StudentSanctionRecord $record): ?int
    {
        if (! $this->tablesAvailable()) {
            return null;
        }

        $obligationId = DB::table('prohibited_clothing_service_obligations')
            ->where('record_id', $record->record_id)
            ->orderByDesc('obligation_id')
            ->value('obligation_id');

        if (! $obligationId) {
            return null;
        }

        $number = DB::table('prohibited_clothing_service_offenses')
            ->where('obligation_id', $obligationId)
            ->orderByDesc('offense_number')
            ->value('offense_number');

        return $number !== null ? (int) $number : null;
    }

    public function isObligationRecord(int $recordId): bool
    {
        return $recordId > 0
            && $this->tablesAvailable()
            && DB::table('prohibited_clothing_service_obligations')
                ->where('record_id', $recordId)
                ->exists();
    }

    private function tablesAvailable(): bool
    {
        $available = Schema::hasTable('prohibited_clothing_service_obligations')
            && Schema::hasTable('prohibited_clothing_service_offenses');

        if (! $available && ! app()->environment('testing')) {
            throw new \RuntimeException(
                'Run the Prohibited Clothing cumulative service migration before processing violations.'
            );
        }

        return $available;
    }

    private function syncAssignedRecordBalance(int $recordId, int $newBalance): void
    {
        $record = StudentSanctionRecord::query()
            ->whereKey($recordId)
            ->lockForUpdate()
            ->first();

        if (! $record) {
            return;
        }

        $updates = ['cumulative_service_hours' => $newBalance];

        if ($record->proof_path) {
            if (Schema::hasTable('sanction_proofs_tbl')) {
                DB::table('sanction_proofs_tbl')
                    ->where('record_id', $recordId)
                    ->where('status', 'submitted')
                    ->where(function ($query) use ($newBalance): void {
                        $query->whereNull('service_hours')
                            ->orWhere('service_hours', '<', $newBalance);
                    })
                    ->update([
                        'status' => 'superseded',
                        'reviewed_at' => now(),
                        'review_remarks' => 'The outstanding service balance increased. Submit proof for the complete current obligation.',
                    ]);
            }

            $updates = array_merge($updates, [
                'proof_path' => null,
                'proof_access_key' => null,
                'proof_original_name' => null,
                'proof_submitted_at' => null,
                'proof_notes' => null,
                'completion_reviewed_by_admin_id' => null,
                'completion_reviewed_at' => null,
                'completion_remarks' => null,
            ]);
        }

        $record->update($updates);
    }

    private function recordObligationEvent(
        int $obligationId,
        int $userId,
        string $eventType,
        int $hours,
        ?int $relatedObligationId,
        ?int $adminId
    ): void {
        if (! Schema::hasTable('prohibited_clothing_service_obligation_events')) {
            return;
        }

        DB::table('prohibited_clothing_service_obligation_events')->insert([
            'obligation_id' => $obligationId,
            'user_id' => $userId,
            'event_type' => $eventType,
            'hours' => $hours,
            'related_obligation_id' => $relatedObligationId,
            'admin_id' => $adminId,
            'created_at' => now(),
        ]);
    }
}
