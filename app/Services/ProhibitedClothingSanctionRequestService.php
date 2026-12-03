<?php

namespace App\Services;

use App\Models\SanctionRequest;
use App\Models\User;
use App\Models\Violation;
use App\Models\ViolationType;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Consolidated sanction requests for the Prohibited Clothing / Dress Code
 * policy (violation type 8).
 *
 * WHY THIS EXISTS
 * ---------------
 * A student can accumulate many Prohibited Clothing violations. The policy is
 * cumulative (each effective offense beyond the first adds community service
 * hours), so generating one sanction request per violation fragments a single
 * obligation into several and lets a student hold several open requests at
 * once.
 *
 * This service is the single place that answers "which violations belong to
 * the student's consolidated request" and keeps the request <-> violation pivot
 * in sync. The individual violation rows are never merged, edited or deleted:
 * every one keeps its own date, description, evidence and status for audit.
 *
 * Only Prohibited Clothing is consolidated. Every other violation type keeps
 * the existing one-request-per-type workflow.
 *
 * IDENTITY
 * --------
 * `users_tbl.user_id` is authoritative. `student_number` is legacy display data
 * and may be NULL, so it is only used as a fallback for rows written before the
 * identity column existed.
 */
class ProhibitedClothingSanctionRequestService
{
    /** Violation type id of the Prohibited Clothing / Dress Code policy. */
    public const VIOLATION_TYPE_ID = 8;

    public function __construct(
        private readonly ProhibitedClothingServiceBalanceService $policy
    ) {
    }

    /**
     * Is this type handled by the consolidated workflow?
     *
     * The policy is keyed by the canonical type name as well as the documented
     * id, matching how ProhibitedClothingServiceBalanceService decides whether
     * a violation carries a cumulative service obligation. No other violation
     * type can match.
     */
    public function supports(?ViolationType $type): bool
    {
        if ($type === null) {
            return false;
        }

        if ((int) $type->violation_type_id === self::VIOLATION_TYPE_ID) {
            return true;
        }

        return $this->policy->appliesToType($type);
    }

    public function supportsRequest(SanctionRequest $request): bool
    {
        return $this->supports($request->violationType);
    }

    /**
     * Confirmed (effective) violations of the type owned by the student, in
     * chronological order.
     *
     * Pending, denied and deleted rows are deliberately excluded: they must not
     * enter a sanction request, create an obligation, or shift the offense
     * sequence.
     *
     * @return Collection<int, Violation>
     */
    public function confirmedViolations(User $student, int $violationTypeId): Collection
    {
        if ((int) $student->user_id <= 0 || $violationTypeId <= 0) {
            return new Collection();
        }

        return $this->studentViolationQuery($student)
            ->with('violationType')
            ->effective()
            ->orderBy('violation_date')
            ->orderBy('violation_id')
            ->get()
            ->filter(
                fn (Violation $violation): bool => (int) (
                    $violation->resolvedViolationType()?->violation_type_id ?? 0
                ) === $violationTypeId
            )
            ->values();
    }

    /**
     * Pending violations of the type, exposed so the student-facing record can
     * list them without ever treating them as sanctionable.
     *
     * @return Collection<int, Violation>
     */
    public function pendingViolations(User $student, int $violationTypeId): Collection
    {
        if ((int) $student->user_id <= 0 || $violationTypeId <= 0) {
            return new Collection();
        }

        return $this->studentViolationQuery($student)
            ->with('violationType')
            ->where('status', Violation::STATUS_PENDING)
            ->orderBy('violation_date')
            ->orderBy('violation_id')
            ->get()
            ->filter(
                fn (Violation $violation): bool => (int) (
                    $violation->resolvedViolationType()?->violation_type_id ?? 0
                ) === $violationTypeId
            )
            ->values();
    }

    /**
     * Confirmed violations that have not already been carried by an APPROVED
     * request — i.e. the rows a new consolidated request must contain.
     *
     * A declined request stays eligible (the student may resubmit), which is
     * why only approved requests are excluded.
     *
     * @return Collection<int, Violation>
     */
    public function groupableViolations(User $student, int $violationTypeId): Collection
    {
        $processed = $this->approvedViolationIds($student, $violationTypeId);

        return $this->confirmedViolations($student, $violationTypeId)
            ->reject(fn (Violation $violation): bool => in_array(
                (int) $violation->violation_id,
                $processed,
                true
            ))
            ->values();
    }

    /**
     * The student's active consolidated request for the type, if any.
     */
    public function activeRequest(User $student, int $violationTypeId, bool $lock = false): ?SanctionRequest
    {
        $query = SanctionRequest::query()
            ->where('violation_type_id', $violationTypeId)
            ->where('is_active', true)
            ->ownedBy($student)
            ->orderByDesc('request_id');

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    /**
     * Link every currently eligible violation to the request.
     *
     * `syncWithoutDetaching` keeps violations that were linked earlier (for
     * audit and for rejection/resubmission history) and the pivot's composite
     * primary key makes a duplicate association impossible.
     *
     * @return list<int> the linked violation ids
     */
    public function syncEligibleViolations(SanctionRequest $request, User $student, int $violationTypeId): array
    {
        $violationIds = $this->groupableViolations($student, $violationTypeId)
            ->pluck('violation_id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();

        if ($violationIds !== [] && SanctionRequest::supportsViolationLinks()) {
            $request->violations()->syncWithoutDetaching($violationIds);
        }

        return $violationIds;
    }

    /**
     * A Prohibited Clothing violation just became effective.
     *
     * When the student already has an active consolidated request the new
     * violation joins it — a second request is never created. Without an active
     * request nothing happens here: the student (or the existing UI action)
     * still decides when to open the request.
     */
    public function attachNewlyConfirmedViolation(Violation $violation): ?SanctionRequest
    {
        if (! SanctionRequest::supportsViolationLinks()) {
            return null;
        }

        $type = $violation->resolvedViolationType();

        if (! $this->supports($type)) {
            return null;
        }

        $student = $this->resolveStudent($violation);

        if ($student === null) {
            return null;
        }

        return DB::transaction(function () use ($student, $type): ?SanctionRequest {
            app(OffenseNumberService::class)->lockStudent((int) $student->user_id);

            $request = $this->activeRequest($student, (int) $type->violation_type_id, true);

            if ($request === null) {
                return null;
            }

            $this->syncEligibleViolations($request, $student, (int) $type->violation_type_id);

            return $request;
        });
    }

    /**
     * Resolve the account behind a violation: identity column first, student
     * number only as a legacy fallback.
     */
    public function resolveStudent(Violation $violation): ?User
    {
        if ((int) ($violation->user_id ?? 0) > 0) {
            $student = $violation->student;

            if ($student !== null) {
                return $student;
            }
        }

        $number = $violation->student_number;

        if ($number === null || trim((string) $number) === '') {
            return null;
        }

        return User::query()
            ->where('student_number', $number)
            ->orderBy('user_id')
            ->first();
    }

    /**
     * Violation ids already carried by an APPROVED request for this type.
     *
     * @return list<int>
     */
    public function approvedViolationIds(User $student, int $violationTypeId): array
    {
        if (! SanctionRequest::supportsViolationLinks()) {
            return [];
        }

        $requestIds = SanctionRequest::query()
            ->where('violation_type_id', $violationTypeId)
            ->where('status', 'Approved')
            ->ownedBy($student)
            ->pluck('request_id');

        if ($requestIds->isEmpty()) {
            return [];
        }

        return DB::table('sanction_request_violations_tbl')
            ->whereIn('request_id', $requestIds)
            ->pluck('violation_id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Violations owned by the student, tolerating legacy rows that were written
     * before the identity column existed (they only carry a student number).
     *
     * @return \Illuminate\Database\Eloquent\Builder<Violation>
     */
    private function studentViolationQuery(User $student)
    {
        $hasUserId = Schema::hasColumn('violation_tbl', 'user_id');

        return Violation::query()->where(function ($owned) use ($student, $hasUserId): void {
            if ($hasUserId) {
                $owned->where('user_id', (int) $student->user_id);
            }

            if ($student->student_number !== null && $student->student_number !== '') {
                if ($hasUserId) {
                    $owned->orWhere(function ($legacy) use ($student): void {
                        $legacy->whereNull('user_id')
                            ->where('student_number', $student->student_number);
                    });
                } else {
                    $owned->where('student_number', $student->student_number);
                }
            } elseif (! $hasUserId) {
                $owned->whereRaw('1 = 0');
            }
        });
    }
}
