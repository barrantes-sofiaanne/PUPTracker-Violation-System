<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\DisciplinarySanction;
use App\Models\SanctionRequest;
use App\Models\StudentSanctionRecord;
use App\Models\User;
use App\Models\Violation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The sanction-request decision workflow (approve / decline), shared by the
 * Security module, the OSS Staff module and the Admin module.
 *
 * WHY THIS EXISTS
 * ---------------
 * The decision is a pure business rule: deactivate the request, resolve the
 * eligible violations, work out each offense number, assign the configured
 * sanction, notify the student, and write an audit row. None of that depends
 * on WHICH module made the decision.
 *
 * What DOES differ is the actor: Security is a `security`-guard account, OSS
 * Staff and Admin are `admin`-guard accounts. So the caller states the actor
 * type, id and the wording used in the student-facing message, and this class
 * never reaches for a guard.
 *
 * CONSOLIDATED REQUESTS
 * ---------------------
 * A Prohibited Clothing request carries every eligible violation in
 * `sanction_request_violations_tbl`. Approving it must process that WHOLE set,
 * not just the newest row. Because the policy is cumulative, the whole set is
 * settled by ONE StudentSanctionRecord attached to the single open service
 * obligation — never one record per violation. Every other violation type
 * keeps its existing individual (one record per violation) behaviour.
 */
class SanctionRequestDecisionService
{
    public const DECISION_APPROVED = 'approved';
    public const DECISION_DECLINED = 'declined';

    public function __construct(
        private readonly ProhibitedClothingSanctionRequestService $consolidation,
        private readonly ProhibitedClothingServiceBalanceService $policy
    ) {
    }

    /**
     * Apply a decision to a sanction request.
     *
     * @param  string  $actorType    'security' | 'admin' — written to the audit trail.
     * @param  int|null  $actorId    The acting account id.
     * @param  string  $officeLabel  Human-readable actor label used in the
     *                               student-facing notification.
     * @param  string  $auditActorLabel  Label used in the audit description.
     * @param  array<string, mixed>  $assignment  Administrative assignment fields applied to
     *                               the created sanction record(s): `date_assigned`,
     *                               `deadline_date`, `designated_office`, `starting_date`,
     *                               `assigned_by_admin_id`.
     * @param  string|null  $notificationMessage  Overrides the default student wording.
     */
    public function finalize(
        SanctionRequest $sanctionRequest,
        string $decision,
        string $actorType,
        ?int $actorId,
        string $officeLabel,
        string $auditActorLabel,
        array $assignment = [],
        ?string $notificationMessage = null
    ): void {
        if (! in_array($decision, [
            self::DECISION_APPROVED,
            self::DECISION_DECLINED,
        ], true)) {
            throw ValidationException::withMessages([
                'sanction_request' => 'Invalid sanction request decision.',
            ]);
        }

        $linksSupported = SanctionRequest::supportsViolationLinks();

        DB::transaction(function () use (
            $sanctionRequest,
            $decision,
            $actorType,
            $actorId,
            $officeLabel,
            $auditActorLabel,
            $assignment,
            $notificationMessage,
            $linksSupported
        ): void {
            $relations = ['student', 'studentByNumber', 'violationType'];

            if ($linksSupported) {
                $relations[] = 'violations';
            }

            $student = $sanctionRequest->resolveStudent();
            $violationType = $sanctionRequest->violationType;

            if (! $sanctionRequest->is_active) {
                throw ValidationException::withMessages([
                    'sanction_request' => 'This request has already been processed.',
                ]);
            }

            $student = $sanctionRequest->resolveStudent();

            if (! $student) {
                throw ValidationException::withMessages([
                    'sanction_request' => 'The student account associated with this request could not be found.',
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
                        array_merge($assignment, [
                            'assigned_by_admin_id' => $actorType === 'admin' ? $actorId : ($assignment['assigned_by_admin_id'] ?? null),
                            'status' => StudentSanctionRecord::STATUS_IN_PROGRESS,
                            'date_assigned' => $assignment['date_assigned'] ?? now(),
                        ])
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

            $sanctionRequest->update([
                'is_active' => false,
                'status' => $decision === self::DECISION_APPROVED
                    ? 'Approved'
                    : 'Declined',
                'approved_by_admin_id' => $decision === self::DECISION_APPROVED
                    && $actorType === 'admin'
                    ? $actorId
                    : null,
                'approved_at' => $decision === self::DECISION_APPROVED
                    ? now()
                    : null,
            ]);

            $this->notifyStudent(
                $student,
                $sanctionRequest,
                $decision,
                $officeLabel,
                $notificationMessage
            );

            AuditLog::create([
                'actor_type' => $actorType,
                'actor_id' => $actorId,
                'action' => ucfirst($decision),
                'module' => 'Sanction Requests',
                'description' => $auditActorLabel
                    . ' processed sanction request #'
                    . $sanctionRequest->request_id
                    . ' for student '
                    . ($student->student_number ?? 'User ID ' . $student->user_id),
            ]);
        });
    }

    /**
     * Process every eligible violation carried by the request.
     *
     * @param  Collection<int, Violation>  $linkedViolations
     * @param  array<string, mixed>  $assignment
     */
    private function assignSanctions(
        SanctionRequest $sanctionRequest,
        User $student,
        Collection $linkedViolations,
        array $assignment
    ): void {
        $violationType = $sanctionRequest->violationType;

        if (! $violationType) {
            throw ValidationException::withMessages([
                'sanction_request' => 'The violation type associated with this request could not be found.',
            ]);
        }

        $typeId = (int) $violationType->violation_type_id;

        // Re-check eligibility at approval time: a violation that has since
        // been denied or deleted must never receive a sanction, and a still
        // pending row is never sanctionable.
        $eligibleViolations = $this->eligibleViolations(
            $student,
            $typeId,
            $linkedViolations
        );

        if ($eligibleViolations->isEmpty()) {
            throw ValidationException::withMessages([
                'sanction_request' => 'There are no confirmed violations eligible for this sanction request.',
            ]);
        }

        if ($this->consolidation->supports($violationType)) {
            $this->assignConsolidatedSanction($student, $typeId, $eligibleViolations, $assignment);

            return;
        }

        $this->assignIndividualSanctions($student, $typeId, $eligibleViolations, $assignment);
    }

    /**
     * The violations this request may act on.
     *
     * Linked violations win. A legacy request without association rows falls
     * back to every effective violation of the requested type.
     *
     * @param  Collection<int, Violation>  $linkedViolations
     * @return Collection<int, Violation>
     */
    private function eligibleViolations(
        User $student,
        int $typeId,
        Collection $linkedViolations
    ): Collection {
        $candidates = $linkedViolations;

        if ($candidates->isEmpty()) {
            $candidates = Violation::query()
                ->with('violationType')
                ->where('user_id', (int) $student->user_id)
                ->effective()
                ->get();
        }

        return $candidates
            ->filter(function (Violation $violation) use ($typeId): bool {
                return $violation->is_effective
                    && (int) (
                        $violation->resolvedViolationType()?->violation_type_id ?? 0
                    ) === $typeId;
            })
            ->sortBy([
                ['violation_date', 'asc'],
                ['violation_id', 'asc'],
            ])
            ->values();
    }

    /**
     * Prohibited Clothing: settle the whole consolidated set with ONE record
     * attached to the single cumulative service obligation.
     *
     * @param  Collection<int, Violation>  $eligibleViolations
     * @param  array<string, mixed>  $assignment
     */
    private function assignConsolidatedSanction(
        User $student,
        int $typeId,
        Collection $eligibleViolations,
        array $assignment
    ): void {
        $latestViolation = $eligibleViolations->last();

        $offenseNumber = $this->policy->effectiveOffenseNumberForViolation(
            $latestViolation,
            (int) $student->user_id
        ) ?? max(1, $eligibleViolations->count());

        $assignedSanction = $this->policy->configuredSanction($typeId, $offenseNumber)
            ?? $this->fallbackSanction($typeId);

        if (! $assignedSanction) {
            throw ValidationException::withMessages([
                'sanction_request' => 'No disciplinary sanction is configured for this violation type.',
            ]);
        }

        /*
         * The cumulative balance counts each effective violation exactly once
         * (processEffectiveViolation is idempotent per violation). Running it
         * here also covers violations confirmed before the balance migration.
         */
        foreach ($eligibleViolations as $violation) {
            $this->policy->processEffectiveViolation($violation);
        }

        $record = $this->policy->assignRecord(
            $student,
            $latestViolation,
            $assignedSanction,
            $this->recordAttributes($assignment)
        );

        if (! $record) {
            throw ValidationException::withMessages([
                'sanction_request' => 'No outstanding Prohibited Clothing service obligation is available to assign.',
            ]);
        }
    }

    /**
     * Every other violation type: one sanction record per eligible violation,
     * exactly as before. Offense numbers come from confirmed violations only.
     *
     * @param  Collection<int, Violation>  $eligibleViolations
     * @param  array<string, mixed>  $assignment
     */
    private function assignIndividualSanctions(
        User $student,
        int $typeId,
        Collection $eligibleViolations,
        array $assignment
    ): void {
        $offenseNumbers = [];

        foreach ($this->confirmedHistory($student, $typeId) as $index => $violation) {
            $offenseNumbers[(int) $violation->violation_id] = $index + 1;
        }

        $assignedCount = 0;
        $warningCount = 0;

        foreach ($eligibleViolations as $violation) {
            $violationId = (int) $violation->violation_id;
            $offenseNumber = $offenseNumbers[$violationId] ?? null;

            if (! $offenseNumber) {
                continue;
            }

            $offenseLevel = app(OffenseNumberService::class)
                ->formatOffenseLevel($offenseNumber);

            $assignedSanction = DisciplinarySanction::query()
                ->where('violation_type_id', $typeId)
                ->where('offense_level', $offenseLevel)
                ->first()
                ?? $this->fallbackSanction($typeId);

            if (! $assignedSanction) {
                throw ValidationException::withMessages([
                    'sanction_request' => 'No disciplinary sanction is configured for '
                        . $offenseLevel . '.',
                ]);
            }

            if (str_contains(
                strtolower((string) $assignedSanction->disciplinary_sanction),
                'warning'
            )) {
                $warningCount++;
                continue;
            }

            /*
             * Do not create a second open sanction record for the same
             * violation (duplicate approvals, resubmissions, or a record that
             * an administrator already assigned by hand).
             */
            $existingRecord = StudentSanctionRecord::query()
                ->where('violation_id', $violationId)
                ->whereIn('status', [
                    StudentSanctionRecord::STATUS_PENDING,
                    StudentSanctionRecord::STATUS_IN_PROGRESS,
                    StudentSanctionRecord::STATUS_OVERDUE,
                ])
                ->lockForUpdate()
                ->first();

            if ($existingRecord) {
                $assignedCount++;
                continue;
            }

            StudentSanctionRecord::createWithIdentity(
                array_merge($this->recordAttributes($assignment), [
                    'violation_id' => $violationId,
                    'assigned_sanction_id' => $assignedSanction->disciplinary_sanction_id,
                ]),
                $student
            );

            $assignedCount++;
        }

        if ($assignedCount === 0 && $warningCount > 0) {
            throw ValidationException::withMessages([
                'sanction_request' => 'The eligible violations only require warning-level sanctions and do not need a formal sanction request.',
            ]);
        }

        if ($assignedCount === 0) {
            throw ValidationException::withMessages([
                'sanction_request' => 'No eligible violation could be assigned a sanction.',
            ]);
        }
    }

    /**
     * Confirmed violations of one type, oldest first. Pending rows are
     * deliberately excluded from the sanction-assignment sequence.
     *
     * @return Collection<int, Violation>
     */
    private function confirmedHistory(User $student, int $typeId): Collection
    {
        return Violation::query()
            ->with('violationType')
            ->where('user_id', (int) $student->user_id)
            ->effective()
            ->get()
            ->filter(function (Violation $violation) use ($typeId): bool {
                return (int) (
                    $violation->resolvedViolationType()?->violation_type_id ?? 0
                ) === $typeId;
            })
            ->sortBy([
                ['violation_date', 'asc'],
                ['violation_id', 'asc'],
            ])
            ->values();
    }

    /**
     * Administrative assignment fields applied to a created/updated record.
     *
     * @param  array<string, mixed>  $assignment
     * @return array<string, mixed>
     */
    private function recordAttributes(array $assignment): array
    {
        $attributes = [
            'assigned_by_admin_id' => $assignment['assigned_by_admin_id'] ?? null,
            'status' => StudentSanctionRecord::STATUS_IN_PROGRESS,
            'date_assigned' => $assignment['date_assigned'] ?? now(),
        ];

        foreach (['deadline_date', 'designated_office', 'starting_date'] as $column) {
            if (array_key_exists($column, $assignment)) {
                $attributes[$column] = $assignment[$column];
            }
        }

        return $attributes;
    }

    private function fallbackSanction(int $typeId): ?DisciplinarySanction
    {
        return DisciplinarySanction::query()
            ->where('violation_type_id', $typeId)
            ->orderBy('disciplinary_sanction_id')
            ->first();
    }

    private function notifyStudent(
        User $student,
        SanctionRequest $sanctionRequest,
        string $decision,
        string $officeLabel,
        ?string $notificationMessage
    ): void {
        try {
            app(StudentNotificationService::class)->create(
                studentNumber: $student->student_number ?? '',
                type: 'sanction',
                title: $decision === self::DECISION_APPROVED
                    ? 'Sanction Request Approved'
                    : 'Sanction Request Declined',
                message: $notificationMessage ?? (
                    $decision === self::DECISION_APPROVED
                        ? 'Your sanction request was approved by ' . $officeLabel . '.'
                        : 'Your sanction request was declined by ' . $officeLabel . '.'
                ),
                targetType: 'sanction_request',
                targetId: (int) $sanctionRequest->request_id,
                userId: (int) $student->user_id,
            );
        } catch (\Throwable $e) {
            // A notification failure must never undo the decision.
            report($e);
        }
    }

    public function formatOffenseLevel(int $offenseCount): string
    {
        return app(OffenseNumberService::class)
            ->formatOffenseLevel($offenseCount);
    }
}
