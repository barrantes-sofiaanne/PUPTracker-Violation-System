<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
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

public function student(): BelongsTo
{
    return $this->belongsTo(User::class, 'user_id', 'user_id');
}

public function studentByNumber(): BelongsTo
{
    return $this->belongsTo(User::class, 'student_number', 'student_number');
}

public function violations(): BelongsToMany
{
    return $this->belongsToMany(
        Violation::class,
        'sanction_request_violations_tbl',
        'request_id',
        'violation_id',
        'request_id',
        'violation_id'
    );
}

/*
|--------------------------------------------------------------------------
| Student identity
|--------------------------------------------------------------------------
|
| `users_tbl.user_id` is the authoritative identity. The student number is
| legacy/display data and may be NULL (accounts created through the identity
| provider), so every lookup falls back to it only when `user_id` cannot be
| resolved.
|--------------------------------------------------------------------------
*/

/**
 * Whether this deployment's table already carries the identity column.
 * Older/partial schemas (and the legacy test fixtures) do not.
 */
public static function supportsUserId(): bool
{
    return Schema::hasColumn((new static)->getTable(), 'user_id');
}

/**
 * Whether the grouped-violation pivot exists.
 */
public static function supportsViolationLinks(): bool
{
    return Schema::hasTable('sanction_request_violations_tbl');
}

/**
 * Create a request, stamping the owning account id when the schema supports
 * it. A student without a student number still gets a fully usable request.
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