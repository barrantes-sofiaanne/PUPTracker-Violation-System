<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

class ViolationCorrectionRequest extends Model
{
    protected $table = 'violation_correction_requests';

    protected $primaryKey = 'request_id';

    protected $fillable = [
        'user_id',
        'violation_id',
        'student_number',

        'requested_violation_type_id',
        'requested_violation_date',
        'requested_description',

        'reason',

        'status',

        'reviewed_by_admin_id',
        'reviewed_at',
        'review_remarks',
        'request_type',
        'deletion_evidence',
        'original_violation_id',
    ];

    protected $casts = [
        'requested_violation_date' => 'datetime',
        'reviewed_at' => 'datetime',
        'deletion_evidence' => 'array',
    ];

    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';

    public const TYPE_CORRECTION = 'correction';
    public const TYPE_DELETION = 'deletion';

    public function isDeletionRequest(): bool
    {
        return ($this->request_type ?? self::TYPE_CORRECTION) === self::TYPE_DELETION;
    }

    public function violation(): BelongsTo
    {
        return $this->belongsTo(
            Violation::class,
            'violation_id',
            'violation_id'
        );
    }

    /**
     * The owning student account, resolved by `user_id` first with the student
     * number as a legacy fallback.
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'user_id',
            'user_id'
        );
    }

    public function resolveStudent(): ?User
    {
        if ($this->student !== null) {
            return $this->student;
        }

        $number = $this->student_number;

        if ($number === null || trim((string) $number) === '') {
            return null;
        }

        return User::query()
            ->where('student_number', $number)
            ->orderBy('user_id')
            ->first();
    }

    /**
     * Whether this deployment's table already carries the identity column.
     */
    public static function supportsUserId(): bool
    {
        return Schema::hasColumn((new static)->getTable(), 'user_id');
    }

    /**
     * Scope to correction/deletion requests owned by the given student account.
     *
     * Identity is `users_tbl.user_id`; the student number is legacy display
     * data and may be NULL.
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
                $owned->whereRaw('1 = 0');
            }
        });
    }

    public function requestedViolationType(): BelongsTo
    {
        return $this->belongsTo(
            ViolationType::class,
            'requested_violation_type_id',
            'violation_type_id'
        );
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(
            Admin::class,
            'reviewed_by_admin_id',
            'id'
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
     * Scope to correction/deletion requests owned by the given student account.
     *
     * Identity is `users_tbl.user_id`; the student number is legacy display
     * data and may be NULL.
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
                $owned->whereRaw('1 = 0');
            }
        });
    }
}