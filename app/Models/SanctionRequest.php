<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

/**
 * @property int $request_id
 * @property string $student_number
 * @property int $violation_type_id
 * @property \Illuminate\Support\Carbon|null $request_date
 * @property bool $is_active
 * @property string|null $status            Pending | Approved | Declined
 * @property int|null $approved_by_admin_id
 * @property \Illuminate\Support\Carbon|null $approved_at
 */
class SanctionRequest extends Model
{
    use HasFactory;

    protected $table = 'sanction_requests_tbl';

    protected $primaryKey = 'request_id';

    public $timestamps = false;

  protected $fillable = [
    'user_id',
    'student_number',
    'violation_type_id',
    'request_date',
    'is_active',
    'status',
    'approved_by_admin_id',
    'approved_at',
    'decline_reason',
'is_resubmission',
];

    protected $casts = [
        'is_active' => 'boolean',
        'request_date' => 'datetime',
        'approved_at' => 'datetime',
        'is_resubmission' => 'boolean',
    ];

    /*
    |--------------------------------------------------------------------------
    | Relationships
    |--------------------------------------------------------------------------
    */

    public function violationType(): BelongsTo
    {
        return $this->belongsTo(
            ViolationType::class,
            'violation_type_id',
            'violation_type_id'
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
     * The student behind this request: the account id first, the legacy student
     * number only as a fallback.
     */
    public function resolveStudent(): ?User
    {
        return $this->student ?? $this->studentByNumber;
    }

    /**
     * Scope to requests owned by the given student account.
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

    return static::query()->create($attributes);
}

/**
 * The student behind this request: the account id first, the legacy student
 * number only as a fallback.
 */
public function resolveStudent(): ?User
{
    return $this->student ?? $this->studentByNumber;
}

/**
 * Scope to active requests owned by the given student.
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
}