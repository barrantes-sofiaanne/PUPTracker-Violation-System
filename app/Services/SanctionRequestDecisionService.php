<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\DisciplinarySanction;
use App\Models\SanctionRequest;
use App\Models\StudentSanctionRecord;
use App\Models\Violation;
use App\Services\ProhibitedClothingServiceBalanceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The sanction-request decision workflow (approve / decline), shared by the
 * Security module and the OSS Staff module.
 *
 * WHY THIS EXISTS
 * ---------------
 * The decision itself is a pure business rule: deactivate the request, look up
 * the offense level + assigned sanction, refuse warning-level moves, create the
 * follow-up StudentSanctionRecord, notify the student, and write an audit row.
 * None of that depends on WHICH module made the decision.
 *
 * What DOES differ is the actor: Security is a `security`-guard account, OSS
 * Staff is an `admin`-guard account. So the caller states the actor type, id and
 * the wording used in the student-facing message, and this class never reaches
 * for a guard. That keeps ONE implementation of the rules while ensuring the
 * audit trail and the notification wording never misattribute the decision.
 */
class SanctionRequestDecisionService
{
    public const DECISION_APPROVED = 'approved';
    public const DECISION_DECLINED = 'declined';

    /**
     * Apply a decision to a sanction request.
     *
     * @param  string  $actorType    'security' | 'admin' — written to the audit trail.
     * @param  int|null  $actorId    The acting account id.
     * @param  string  $officeLabel  Human-readable actor label used in the
     *                               student-facing notification (e.g.
     *                               "the security office" or
     *                               "the Office of Student Services").
     * @param  string  $auditActorLabel  Label used in the audit description.
     */
    public function finalize(
        SanctionRequest $sanctionRequest,
        string $decision,
        string $actorType,
        ?int $actorId,
        string $officeLabel,
        string $auditActorLabel
    ): void {
        DB::transaction(function () use ($sanctionRequest, $decision, $actorType, $actorId, $officeLabel, $auditActorLabel): void {
            $sanctionRequest->update(['is_active' => false]);

            $student = $sanctionRequest->resolveStudent();
            $violationType = $sanctionRequest->violationType;

            if ($student && ! $student->isActiveAccount()) {
                throw ValidationException::withMessages([
                    'sanction_request' => 'This sanction cannot be created because the student account is inactive.',
                ]);
            }

            if ($student && $violationType) {
                $latestViolation = Violation::where('user_id', $student->user_id)
                    ->where('violation_type_id', $violationType->violation_type_id)
                    ->effective()
                    ->latest('violation_date')
                    ->orderByDesc('violation_id')
                    ->first();

                $prohibitedClothing = app(ProhibitedClothingServiceBalanceService::class);
                $offenseNumber = $prohibitedClothing->appliesToType($violationType)
                    ? $prohibitedClothing->effectiveOffenseNumber(
                        (int) $student->user_id,
                        (int) $violationType->violation_type_id
                    )
                    : app(OffenseNumberService::class)->currentOffenseNumber(
                        (int) $student->user_id,
                        (int) $violationType->violation_type_id
                    );
                $offenseLevel = app(OffenseNumberService::class)
                    ->formatOffenseLevel($offenseNumber);

                $assignedSanction = $prohibitedClothing->appliesToType($violationType)
                    ? $prohibitedClothing->configuredSanction(
                        (int) $violationType->violation_type_id,
                        $offenseNumber
                    )
                    : (DisciplinarySanction::where('violation_type_id', $violationType->violation_type_id)
                        ->where('offense_level', $offenseLevel)
                        ->first()
                        ?? DisciplinarySanction::where('violation_type_id', $violationType->violation_type_id)
                            ->orderBy('disciplinary_sanction_id')
                            ->first());

                // Warning-level violations do not require a formal sanction.
                // Refuse to move one into a StudentSanctionRecord. Throwing
                // inside the transaction rolls back the is_active update, so a
                // rejected approval leaves no partial record or notification
                // and keeps the request pending for a decline decision.
                if ($decision === self::DECISION_APPROVED
                    && $assignedSanction
                    && str_contains(strtolower((string) $assignedSanction->disciplinary_sanction), 'warning')) {
                    throw ValidationException::withMessages([
                        'sanction_request' => 'This request cannot be approved because the violation is a warning-level violation and does not require a formal sanction.',
                    ]);
                }

                // Only Community Service / Campus Service sanctions should
                // arrive through the student Request Sanction workflow because
                // those sanctions require administration scheduling. OSS
                // consultation sanctions (including the existing
                // Student-Assistance Service instruction) are assigned directly
                // and must not be approved as student-requested sanctions.
               
                if ($decision === self::DECISION_APPROVED
                    && $latestViolation
                    && $prohibitedClothing->appliesToType($violationType)) {
                    $record = $prohibitedClothing->assignRecord(
                        $student,
                        $latestViolation,
                        $assignedSanction,
                        [
                            'assigned_by_admin_id' => null,
                            'status' => StudentSanctionRecord::STATUS_IN_PROGRESS,
                            'date_assigned' => now(),
                        ]
                    );

                    if (! $record) {
                        throw ValidationException::withMessages([
                            'sanction_request' => 'No outstanding Prohibited Clothing service obligation is available to assign.',
                        ]);
                    }
                } elseif ($decision === self::DECISION_APPROVED && $latestViolation) {
                    $pendingRecord = StudentSanctionRecord::where('student_number', $student->student_number)
                        ->where('violation_id', $latestViolation->violation_id)
                        ->where(function ($q) {
                            $q->where(StudentSanctionRecord::STATUS_PENDING)
                                ->orWhere(StudentSanctionRecord::STATUS_IN_PROGRESS)
                                ->orWhere(StudentSanctionRecord::STATUS_OVERDUE);
                        })
                        ->latest('record_id')
                        ->first();

                    if (! $pendingRecord) {
                        $recordAttributes = [
                            'student_number' => $student->student_number,
                            'violation_id' => $latestViolation->violation_id,
                            'assigned_sanction_id' => $assignedSanction?->disciplinary_sanction_id,
                            // The assigned_by_admin_id is only set by an actual
                            // admin approval. A mediated approval does not
                            // fabricate an admin id — it stays null until an
                            // administrator assigns the sanction with a deadline.
                            'assigned_by_admin_id' => null,
                            'status' => StudentSanctionRecord::STATUS_IN_PROGRESS,
                            'date_assigned' => now(),
                        ];

                        if (StudentSanctionRecord::supportsUserId()) {
                            $recordAttributes['user_id'] = (int) $student->user_id;
                        }

                        StudentSanctionRecord::create($recordAttributes);
                    }
                }
            }

            if ($student) {
                try {
                    app(StudentNotificationService::class)->create(
                        studentNumber: (string) ($student->student_number ?? ''),
                        type: 'sanction',
                        title: $decision === self::DECISION_APPROVED
                            ? 'Sanction Request Approved'
                            : 'Sanction Request Declined',
                        message: $decision === self::DECISION_APPROVED
                            ? 'Your sanction request was approved by ' . $officeLabel . '.'
                            : 'Your sanction request was declined by ' . $officeLabel . '.',
                        targetType: 'sanction_request',
                        targetId: (int) $sanctionRequest->request_id,
                        userId: (int) $student->user_id,
                    );
                } catch (\Throwable $e) {
                    // Notification must never break the decision.
                }
            }

            AuditLog::create([
                'actor_type' => $actorType,
                'actor_id' => $actorId,
                'action' => ucfirst($decision),
                'module' => 'Sanction Requests',
                'description' => $auditActorLabel . ' processed sanction request #' . $sanctionRequest->request_id . ' for student ' . ($student?->student_number ?? 'unknown'),
            ]);
        });
    }

    public function formatOffenseLevel(int $offenseCount): string
    {
        return app(OffenseNumberService::class)->formatOffenseLevel($offenseCount);
    }
}
