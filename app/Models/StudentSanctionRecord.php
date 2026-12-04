<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Schema;

/**
 * @property int $record_id
 * @property string|null $student_number
 * @property int|null $violation_id
 * @property int|null $assigned_sanction_id
 * @property int|null $assigned_by_admin_id
 * @property string|null $status            Pending | In Progress | Overdue | Completed | Merged
 * @property \Illuminate\Support\Carbon|null $deadline_date
 * @property string|null $designated_office Office where Community/Campus Service is rendered (service sanctions only)
 * @property \Illuminate\Support\Carbon|null $starting_date   Date the student is authorized to start the service (service sanctions only)
 * @property \Illuminate\Support\Carbon|null $date_assigned
 * @property \Illuminate\Support\Carbon|null $date_completed
 * @property string|null $proof_path
 * @property string|null $proof_original_name
 * @property \Illuminate\Support\Carbon|null $proof_submitted_at
 * @property string|null $proof_notes
 * @property int|null $completion_reviewed_by_admin_id
 * @property \Illuminate\Support\Carbon|null $completion_reviewed_at
 * @property string|null $completion_remarks
 * @property string|null $reopen_reason
 * @property \Illuminate\Support\Carbon|null $reopened_at
 * @property int|null $reopened_by_admin_id
 */
class StudentSanctionRecord extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'Pending';
    public const STATUS_IN_PROGRESS = 'In Progress';
    public const STATUS_OVERDUE = 'Overdue';
    public const STATUS_COMPLETED = 'Completed';
    public const STATUS_MERGED = 'Merged';

    /**
     * Shown to the student IN PLACE of the Proof of Completion upload for
     * every sanction that is NOT a Community Service / Campus Service
     * sanction. Those sanctions are settled through a personal consultation
     * with the head of the Office of Student Services, so no document upload
     * is required from the student.
     */
    public const CONSULTATION_NOTICE = 'Please proceed to the Office of Student Services '
        . 'to process this disciplinary sanction as it is required to have a personal consultation '
        . 'with the head of the office.';

    protected $table = 'student_sanction_records_tbl';

    protected $primaryKey = 'record_id';

    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'student_number',
        'violation_id',
        'assigned_sanction_id',
        'assigned_by_admin_id',
        'status',
        'deadline_date',
        'designated_office',
        'starting_date',
        'date_assigned',
        'date_completed',
        'cumulative_service_hours',
        'proof_path',
        'proof_access_key',
        'proof_original_name',
        'proof_submitted_at',
        'proof_notes',
        'completion_reviewed_by_admin_id',
        'completion_reviewed_at',
        'completion_remarks',
        // Why a completed sanction was reopened (required by validation).
        'reopen_reason',
        'reopened_at',
        'reopened_by_admin_id',
    ];

    protected $casts = [
        'deadline_date' => 'datetime',
        'starting_date' => 'date',
        'date_assigned' => 'datetime',
        'date_completed' => 'datetime',
        'proof_submitted_at' => 'datetime',
        'completion_reviewed_at' => 'datetime',
        'reopened_at' => 'datetime',
    ];

    /**
     * Whether this deployment's table already carries the identity column.
     */
    public static function supportsUserId(): bool
    {
        return Schema::hasColumn((new static)->getTable(), 'user_id');
    }

    /**
     * Create a sanction record, stamping the owning account id when the schema
     * supports it. Sanctions for a student without a student number must still
     * be assignable.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function createWithIdentity(array $attributes, ?User $student = null): static
    {
        if ($student !== null) {
            $attributes['student_number'] = array_key_exists('student_number', $attributes)
                ? $attributes['student_number']
                : $student->student_number;

            if (! array_key_exists('user_id', $attributes) && static::supportsUserId()) {
                $attributes['user_id'] = (int) $student->user_id;
            }
        }

        return static::query()->create($attributes);
    }

    /**
     * The student behind this record: the account id first, the legacy student
     * number only as a fallback.
     */
    public function resolveStudent(): ?User
    {
        return $this->student ?? $this->studentByNumber;
    }

    /**
     * Scope to sanction records owned by the given student account.
     *
     * Identity is `users_tbl.user_id`; the student number is legacy display
     * data and may be NULL. A NULL-numbered account never matches by number,
     * so two such accounts can never see each other's records.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeOwnedBy($query, User $student)
    {
        return $query->where(function ($owned) use ($student): void {
            $hasUserId = static::supportsUserId();

            if ($hasUserId) {
                $owned->where('user_id', (int) $student->user_id);
            }

            if ($student->student_number !== null && $student->student_number !== '') {
                $hasUserId
                    ? $owned->orWhere('student_number', $student->student_number)
                    : $owned->where('student_number', $student->student_number);
            } elseif (! $hasUserId) {
                // No identity column and no student number: match nothing.
                $owned->whereRaw('1 = 0');
            }
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Proof-of-completion workflow
    |--------------------------------------------------------------------------
    |
    | A student who has satisfied a Community Service / Campus Service sanction
    | may upload a proof of completion. The admin then accepts it (record →
    | Completed) or rejects it with a reason (record stays open for the student
    | to resubmit).
    |
    | Sanctions that are NOT Community/Campus Service do NOT take a proof:
    | the student is instead directed to the Office of Student Services for a
    | personal consultation and the administrator closes the record afterwards.
    |--------------------------------------------------------------------------
    */

    /**
     * Whether the sanction is still open (not yet completed). A student may
     * submit a proof for any open sanction (Pending, In Progress, Overdue).
     */
    public function getIsOpenAttribute(): bool
    {
        return ! in_array(strtolower(trim((string) $this->status)), [
            strtolower(self::STATUS_COMPLETED),
            strtolower(self::STATUS_MERGED),
        ], true);
    }

    /**
     * Whether a proof has been submitted and is awaiting admin review on an
     * open (non-completed) sanction.
     */
    public function getHasPendingProofAttribute(): bool
    {
        return $this->proof_path !== null
            && $this->proof_path !== ''
            && $this->is_open;
    }

    public function getProofReviewerAttribute()
    {
        if (! $this->relationLoaded('completionReviewer') && $this->completion_reviewed_by_admin_id) {
            $this->load('completionReviewer');
        }

        return $this->completionReviewer;
    }

    /*
    |--------------------------------------------------------------------------
    | Community Service / Campus Service assignment
    |--------------------------------------------------------------------------
    |
    | Community Service and Campus Service sanctions additionally carry a
    | designated office and a starting date (both set by the administrator at
    | approval time and read-only to the student). These helpers centralize the
    | "is this a service sanction?" decision so the controllers, the student
    | views, and the Proof of Completion table all agree.
    |--------------------------------------------------------------------------
    */

    /**
     * The sanction description text (e.g. "Community service 40 hours").
     */
    public function getSanctionTextAttribute(): string
    {
        if ($this->cumulative_service_hours !== null
            && $this->is_prohibited_clothing_service
            && (int) $this->cumulative_service_hours > 0) {
            return 'Community service ' . (int) $this->cumulative_service_hours . ' hours';
        }

        return (string) optional($this->assignedSanction)->disciplinary_sanction;
    }

    public function getIsProhibitedClothingServiceAttribute(): bool
    {
        return app(\App\Services\ProhibitedClothingServiceBalanceService::class)
            ->appliesToViolation($this->violation);
    }

    public function getProhibitedClothingOffenseNumberAttribute(): ?int
    {
        return app(\App\Services\ProhibitedClothingServiceBalanceService::class)
            ->offenseNumberForRecord($this);
    }

    public function getOutstandingServiceHoursAttribute(): int
    {
        return app(\App\Services\ProhibitedClothingServiceBalanceService::class)
            ->outstandingHoursForRecord((int) $this->record_id);
    }

    /**
     * Whether this record is a Community Service sanction.
     */
    public function getIsCommunityServiceAttribute(): bool
    {
        return str_contains(strtolower($this->sanction_text), 'community');
    }

    /**
     * Whether this record is a Campus Service sanction.
     */
    public function getIsCampusServiceAttribute(): bool
    {
        return str_contains(strtolower($this->sanction_text), 'campus service');
    }

    /**
     * Whether this record is either a Community Service or Campus Service
     * sanction — the only types that use designated_office/starting_date.
     */
    public function getIsServiceSanctionAttribute(): bool
    {
        // Only Community Service and Campus Service require the student to
        // submit proof and use the sanction-request/scheduling workflow.
        // Student-Assistance Service is handled through the existing OSS
        // consultation notice and must NOT show Submit Proof or Request Sanction.
        return $this->is_community_service
            || $this->is_campus_service;
    }

    /**
     * Whether a configured sanction requires the student to request the
     * sanction so the administration can schedule/assign the service.
     *
     * Keep this rule text-based because the current disciplinary-sanction table
     * stores the sanction description and does not have a separate workflow
     * type column. The actual configured note is intentionally unchanged.
     */
    public static function requiresStudentSanctionRequest(?string $sanctionText): bool
    {
        $text = strtolower(trim((string) $sanctionText));

        return str_contains($text, 'community service')
            || str_contains($text, 'campus service');
    }

    /**
     * Whether the student must submit a Proof of Completion for this sanction.
     *
     * ONLY Community Service and Campus Service sanctions require a proof
     * upload. Student-Assistance Service and every other sanction that uses the
     * OSS consultation workflow must NOT offer the student a proof submission.
     */
    public function getRequiresProofOfCompletionAttribute(): bool
    {
        return $this->is_service_sanction;
    }

    /**
     * Required service hours parsed from the sanction text, when stated
     * (e.g. "Community service 40 hours" -> 40). Null when not stated.
     */
    public function getRequiredHoursAttribute(): ?int
    {
        if ($this->cumulative_service_hours !== null
            && $this->is_prohibited_clothing_service) {
            $hours = (int) $this->cumulative_service_hours;

            return $hours > 0 ? $hours : null;
        }

        if (! preg_match('/\b(\d{1,3})\s*(?:hours?|hrs?)\b/i', $this->sanction_text, $matches)) {
            return null;
        }

        $hours = (int) $matches[1];

        return $hours > 0 ? $hours : null;
    }

    /*
    |--------------------------------------------------------------------------
    | Relationships
    |--------------------------------------------------------------------------
    */

    public function violation(): BelongsTo
    {
        return $this->belongsTo(
            Violation::class,
            'violation_id',
            'violation_id'
        );
    }

    public function assignedSanction(): BelongsTo
    {
        return $this->belongsTo(
            DisciplinarySanction::class,
            'assigned_sanction_id',
            'disciplinary_sanction_id'
        );
    }

    /**
     * Whether this deployment's table already carries the identity column.
     */
    public static function supportsUserId(): bool
    {
        return Schema::hasColumn((new static)->getTable(), 'user_id');
    }

    /**
     * The owning student account. `users_tbl.user_id` is authoritative; the
     * student number is legacy display data and may be NULL.
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'user_id');
    }

    /**
     * Legacy lookup by student number, for rows written before the identity
     * column existed.
     */
    public function studentByNumber(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_number', 'student_number');
    }

    /**
     * The student behind this record: the account id first, the legacy student
     * number only as a fallback.
     */
    public function resolveStudent(): ?User
    {
        return $this->student ?? $this->studentByNumber;
    }

    /**
     * Scope to sanction records owned by the given student account.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeOwnedBy($query, User $student)
    {
        return $query->where(function ($owned) use ($student): void {
            $hasUserId = static::supportsUserId();

            if ($hasUserId) {
                $owned->where('user_id', (int) $student->user_id);
            }

            if ($student->student_number !== null && $student->student_number !== '') {
                $hasUserId
                    ? $owned->orWhere('student_number', $student->student_number)
                    : $owned->where('student_number', $student->student_number);
            } elseif (! $hasUserId) {
                // No identity column and no student number: match nothing.
                $owned->whereRaw('1 = 0');
            }
        });
    }

    /**
     * Resolve the violation type for this sanction record using the
     * established priority:
     *
     *   1. the linked violation (including its legacy raw `violation_type`
     *      resolution), then
     *   2. the assigned disciplinary sanction's violation type, then
     *   3. "Prohibited Clothing" only when the record is positively identified
     *      as a consolidated Prohibited Clothing service sanction, then
     *   4. null (caller falls back to a neutral label).
     */
    public function resolveViolationType(): ?ViolationType
    {
        if ($this->violation && ($type = $this->violation->resolvedViolationType())) {
            return $type;
        }

        if ($this->assignedSanction?->violationType) {
            return $this->assignedSanction->violationType;
        }

        if ($this->is_prohibited_clothing_service) {
            return app(\App\Services\ProhibitedClothingServiceBalanceService::class)
                ->prohibitedClothingType();
        }

        return null;
    }

    /**
     * Human-readable violation type name for this record.
     */
    public function getViolationTypeDisplayAttribute(): string
    {
        $type = $this->resolveViolationType();

        return $type?->violation_type ?: 'N/A';
    }

    /**
     * Resolved violation type id for this record, or null when unknown.
     */
    public function getViolationTypeIdAttribute(): ?int
    {
        $type = $this->resolveViolationType();

        return $type ? (int) $type->violation_type_id : null;
    }

    public function completionReviewer(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'completion_reviewed_by_admin_id', 'id');
    }

    /**
     * Full history of proof-of-completion submissions (newest first).
     */
    public function proofs(): HasMany
    {
        return $this->hasMany(SanctionProof::class, 'record_id', 'record_id')
            ->orderByDesc('submitted_at')
            ->orderByDesc('proof_id');
    }

    public function getIsStudentAssistanceServiceAttribute(): bool
{
    $text = strtolower(trim((string) ($this->sanction ?? '')));

    return str_contains($text, 'student-assistance service')
        || str_contains($text, 'student assistance service');
}
}