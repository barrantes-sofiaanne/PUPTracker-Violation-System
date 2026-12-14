<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

use App\Models\User;
use App\Models\Student;
use App\Models\Violation;
use App\Models\ViolationEvidence;
use App\Models\ViolationType;
use App\Models\ViolationCategory;
use App\Models\DisciplinarySanction;
use App\Models\Program;
use App\Models\Year;
use App\Models\Section;
use App\Models\StudentStatus;
use App\Models\SanctionRequest;
use App\Models\StudentSanctionRecord;
use App\Models\AuditLog;
use App\Models\EvidenceSecurityEvent;
use App\Services\EvidenceSecurityService;
use App\Services\OffenseNumberService;
use App\Services\ProhibitedClothingServiceBalanceService;

class ViolationController extends Controller
{
public function create()
{
    return redirect()->route('admin.violations.index');
}

public function index(Request $request)
{
    /*
    |--------------------------------------------------------------------------
    | Management Tab
    |--------------------------------------------------------------------------
    */

 /*
|--------------------------------------------------------------------------
| Management Tab
|--------------------------------------------------------------------------
*/

$students = User::with([
    'studentInfo.program',
    'studentInfo.year',
    'studentInfo.section',
    'studentInfo.studentStatus',
    'violations' => function ($q) {
        $q->effective();
    },
    'role'
])
->whereHas('role', function ($query) {
    $query->where('roles_name', 'Student');
})
->when($request->filled('search'), function ($query) use ($request) {
    $search = '%' . trim($request->input('search')) . '%';
    $query->where(function ($q) use ($search) {
        $q->where('student_number', 'like', $search)
            ->orWhere('first_name', 'like', $search)
            ->orWhere('last_name', 'like', $search)
            ->orWhere('email', 'like', $search)
            ->orWhereHas('studentInfo.program', fn ($p) => $p->where('program_name', 'like', $search));
    });
})
->when($request->filled('program'), function ($query) use ($request) {
    $query->whereHas('studentInfo', fn ($q) => $q->where('program_id', $request->input('program')));
})
->when($request->filled('year'), function ($query) use ($request) {
    $query->whereHas('studentInfo', fn ($q) => $q->where('year_id', $request->input('year')));
})
->when($request->filled('section'), function ($query) use ($request) {
    $query->whereHas('studentInfo', fn ($q) => $q->where('section_id', $request->input('section')));
})
->when($request->filled('student_status'), function ($query) use ($request) {
    $query->whereHas('studentInfo', fn ($q) => $q->where('student_status_id', $request->input('student_status')));
})
->when($request->filled('from_date') || $request->filled('to_date'), function ($query) use ($request) {
    $query->whereHas('violations', function ($q) use ($request) {
        $q->effective();
        if ($request->filled('from_date')) {
            $q->whereDate('violation_date', '>=', $request->input('from_date'));
        }
        if ($request->filled('to_date')) {
            $q->whereDate('violation_date', '<=', $request->input('to_date'));
        }
    });
})
->orderBy('last_name')
->orderBy('first_name')
->paginate(10, ['*'], 'students_page')
->withQueryString();

    /*
    |--------------------------------------------------------------------------
    | Filters
    |--------------------------------------------------------------------------
    */

    $programs = Program::orderBy('program_name')->get();

    $years = Year::orderBy('year')->get();

    $sections = Section::orderBy('section_name')->get();

    $studentStatuses = StudentStatus::orderBy('status_name')->get();

    /*
    |--------------------------------------------------------------------------
    | Configuration
    |--------------------------------------------------------------------------
    */

    $categories = ViolationCategory::with([
    'violationTypes'
])
->orderBy('category_name')
->get();

    $violationTypes = ViolationType::with('violationCategory')
        ->orderBy('violation_type')
        ->get();

    $sanctions = DisciplinarySanction::with('violationType')
        ->orderBy('violation_type_id')
        ->get();

    /*
    |--------------------------------------------------------------------------
    | History
    |--------------------------------------------------------------------------
    */

    $violationHistory = Violation::with([
        'student.studentInfo.program',
        'violationType.violationCategory',
        'recorder.adminInfo',
        // Eager-loaded so the history table's Evidence column can render the
        // per-violation count without an N+1 query per row.
        'evidence',
    ])
    ->notDenied()
    ->latest('violation_date')
    ->when($request->filled('history_search'), function ($query) use ($request) {
        $search = '%' . trim($request->input('history_search')) . '%';
        $query->where(function ($q) use ($search) {
            $q->where('student_number', 'like', $search)
                ->orWhereHas('student', fn ($s) => $s->where('first_name', 'like', $search)->orWhere('last_name', 'like', $search))
                ->orWhereHas('violationType', fn ($v) => $v->where('violation_type', 'like', $search));
        });
    })
    ->when($request->filled('history_from'), fn ($query) => $query->whereDate('violation_date', '>=', $request->input('history_from')))
    ->when($request->filled('history_to'), fn ($query) => $query->whereDate('violation_date', '<=', $request->input('history_to')))
    ->paginate(15, ['*'], 'history_page')
    ->withQueryString();

    /*
    |--------------------------------------------------------------------------
    | Confirmations Tab
    |--------------------------------------------------------------------------
    | The former standalone "Violation Confirmations" page is now the FIRST tab
    | of this Violations page. The query below is the same one the standalone
    | action used — it is only evaluated when that tab is active, so the other
    | tabs do not pay for it.
    |--------------------------------------------------------------------------
    */
    $confirmations = null;

    if ($this->activeViolationsTab($request) === 'confirmations') {
        $confirmations = $this->buildConfirmationsPayload($request);
    }

    return view(
        'admin.violations.index',
        array_merge(
            compact(
                'students',
                'programs',
                'years',
                'sections',
                'studentStatuses',
                'categories',
                'violationTypes',
                'sanctions',
                'violationHistory'
            ),
            $confirmations ?? [],
            ['activeViolationsTab' => $this->activeViolationsTab($request)]
        )
    );
}

    /**
     * The tab keys this page understands. "confirmations" is FIRST by design.
     */
    protected const VIOLATION_TABS = ['confirmations', 'management', 'configuration', 'history'];

    protected function activeViolationsTab(Request $request): string
    {
        $tab = (string) $request->input('tab', '');

        return in_array($tab, self::VIOLATION_TABS, true) ? $tab : 'confirmations';
    }

    /**
     * Build the Violation Confirmations dataset.
     *
     * Body lifted unchanged from the former standalone `confirmations()` action —
     * same query, filters, ordering and pagination — so the tab behaves exactly
     * as the old page did.
     *
     * @return array{violations: \Illuminate\Contracts\Pagination\LengthAwarePaginator, pendingCount: int, highlightId: int}
     */
    protected function buildConfirmationsPayload(Request $request): array
    {
        $offenseFilter = trim((string) $request->input('offense', ''));
        $categoryFilter = trim((string) $request->input('category', ''));
        $typeFilter = trim((string) $request->input('violation_type', ''));

        $query = Violation::with([
                'student.studentInfo.program',
                'violationType.violationCategory',
                'recorder.adminInfo',
                'evidence',
                'resubmittedFrom',
            ])
            ->where('status', Violation::STATUS_PENDING)
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = '%' . trim($request->input('search')) . '%';
                $query->where(function ($q) use ($search) {
                    $q->where('student_number', 'like', $search)
                        ->orWhereHas('student', fn ($s) => $s
                            ->where('first_name', 'like', $search)
                            ->orWhere('last_name', 'like', $search))
                        ->orWhereHas('violationType', fn ($v) => $v
                            ->where('violation_type', 'like', $search));
                });
            })
            ->when($request->filled('from'), fn ($query) => $query
                ->whereDate('violation_date', '>=', $request->input('from')))
            ->when($request->filled('to'), fn ($query) => $query
                ->whereDate('violation_date', '<=', $request->input('to')));

        // Use the same chronological offense calculation as the model accessor.
        if ($offenseFilter !== '') {
            $offenseSql = app(OffenseNumberService::class)->offenseNumberSql('violation_tbl');
            if ($offenseFilter === '4plus') {
                $query->whereRaw("({$offenseSql}) >= 4");
            } elseif (in_array($offenseFilter, ['1', '2', '3'], true)) {
                $query->whereRaw("({$offenseSql}) = ?", [(int) $offenseFilter]);
            }
        }

        if ($typeFilter !== '' && ctype_digit($typeFilter)) {
            $typeId = (int) $typeFilter;
            $typeName = (string) (ViolationType::query()
                ->whereKey($typeId)
                ->value('violation_type') ?? '');

            $query->where(function ($q) use ($typeId, $typeName) {
                $q->where('violation_type_id', $typeId);
                if ($typeName !== '') {
                    $q->orWhere(function ($legacy) use ($typeId, $typeName) {
                        $legacy->whereNull('violation_type_id')
                            ->where(function ($raw) use ($typeId, $typeName) {
                                $raw->where('violation_type', (string) $typeId)
                                    ->orWhereRaw('LOWER(TRIM(violation_type)) = ?', [mb_strtolower($typeName)]);
                            });
                    });
                }
            });
        }

        if ($categoryFilter !== '' && ctype_digit($categoryFilter)) {
            $categoryId = (int) $categoryFilter;
            $categoryTypeIds = ViolationType::query()
                ->where('violation_category_id', $categoryId)
                ->pluck('violation_type_id');

            $query->where(function ($q) use ($categoryTypeIds) {
                if ($categoryTypeIds->isEmpty()) {
                    $q->whereRaw('1 = 0');
                    return;
                }

                $q->whereIn('violation_type_id', $categoryTypeIds);

                // Legacy raw type values are resolved by name/id against the
                // selected category's violation types.
                $legacyNames = ViolationType::query()
                    ->whereIn('violation_type_id', $categoryTypeIds)
                    ->pluck('violation_type');
                if ($legacyNames->isNotEmpty()) {
                    $q->orWhere(function ($legacy) use ($categoryTypeIds, $legacyNames) {
                        $legacy->whereNull('violation_type_id')
                            ->where(function ($raw) use ($categoryTypeIds, $legacyNames) {
                                $raw->whereIn('violation_type', $categoryTypeIds->map(fn ($id) => (string) $id))
                                    ->orWhereIn('violation_type', $legacyNames);
                            });
                    });
                }
            });
        }

        $violations = $query
            ->orderByDesc('violation_date')
            ->orderByDesc('violation_id')
            ->paginate(15, ['*'], 'confirmation_page')
            ->withQueryString();

        $pendingCount = Violation::where('status', Violation::STATUS_PENDING)->count();
        $highlightId = $request->integer('pending_id');

        return compact('violations', 'pendingCount', 'highlightId', 'offenseFilter');
    }

    /*
    |--------------------------------------------------------------------------
    | Violation Confirmation Queue
    |--------------------------------------------------------------------------
    |
    | Security-recorded violations start as 'pending' and are sent here for an
    | administrator to confirm or deny before they count toward the student's
    | record. Confirmations are surfaced to admins via the notification bell.
    |--------------------------------------------------------------------------
    */

    /**
     * Backward-compatible entry point for the former standalone
     * "Violation Confirmations" page.
     *
     * That page is now the FIRST tab of the Violations page. This redirects
     * (preserving the existing search/date filters and any notification
     * highlight) so bookmarks, the notification bell and any existing links keep
     * working. No separate implementation is kept alive behind this URL.
     */
    public function confirmations(Request $request)
    {
        $params = ['tab' => 'confirmations'];

        foreach (['search', 'offense', 'category', 'violation_type', 'from', 'to', 'pending_id'] as $key) {
            if ($request->filled($key)) {
                $params[$key] = $request->input($key);
            }
        }

        return redirect()->route('admin.violations.index', $params);
    }

    public function confirmViolation(Violation $violation): \Illuminate\Http\RedirectResponse
    {
        if (strtolower((string) $violation->status) !== Violation::STATUS_PENDING) {
            return back()->withErrors([
                'violation' => 'This violation has already been reviewed.',
            ]);
        }

        $adminId = Auth::guard('admin')->id();
        $confirmed = false;
        $automaticallyConfirmedCount = 0;

        DB::transaction(function () use (
            $violation,
            $adminId,
            &$confirmed,
            &$automaticallyConfirmedCount
        ): void {
            $lockedViolation = Violation::query()
                ->whereKey($violation->violation_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (strtolower((string) $lockedViolation->status) !== Violation::STATUS_PENDING) {
                return;
            }

            $studentId = (int) ($lockedViolation->user_id ?? 0);
            $typeId = (int) ($lockedViolation->violation_type_id
                ?: ($lockedViolation->resolvedViolationType()?->violation_type_id ?? 0));
            $offenseService = app(OffenseNumberService::class);

            // Serialize all confirmations for this student before calculating
            // the sequence. Pending rows reserve their chronological positions.
            if ($studentId > 0) {
                $offenseService->lockStudent($studentId);
            }

            $rowsToConfirm = collect([$lockedViolation]);
            if ($studentId > 0 && $typeId > 0) {
                $eligible = $offenseService->eligibleViolations($studentId, $typeId);
                $selectedPosition = $eligible->search(
                    fn (Violation $row) => (int) $row->violation_id === (int) $lockedViolation->violation_id
                );

                if ($selectedPosition !== false) {
                    // Only earlier records are included. A later offense is
                    // never auto-accepted when an earlier one is selected.
                    $earlierPendingIds = $eligible
                        ->take($selectedPosition)
                        ->filter(fn (Violation $row) => strtolower((string) $row->status) === Violation::STATUS_PENDING)
                        ->pluck('violation_id')
                        ->map(fn ($id) => (int) $id)
                        ->all();

                    if ($earlierPendingIds !== []) {
                        $earlierRows = Violation::query()
                            ->whereIn('violation_id', $earlierPendingIds)
                            ->where('status', Violation::STATUS_PENDING)
                            ->orderBy('violation_date')
                            ->orderBy('violation_id')
                            ->lockForUpdate()
                            ->get();
                        $rowsToConfirm = $earlierRows->push($lockedViolation);
                    }
                }
            }

            foreach ($rowsToConfirm as $row) {
                // Recheck status under lock; never overwrite a denial/review.
                $row->refresh();
                if (strtolower((string) $row->status) !== Violation::STATUS_PENDING) {
                    continue;
                }

                $isSelected = (int) $row->violation_id === (int) $lockedViolation->violation_id;
                $row->update([
                    'status' => Violation::STATUS_CONFIRMED,
                    'reviewed_by_admin_id' => $adminId,
                    'reviewed_at' => now(),
                    'review_remarks' => $isSelected
                        ? $row->review_remarks
                        : 'Automatically accepted because a later offense for the same violation type was accepted.',
                ]);

                app(ProhibitedClothingServiceBalanceService::class)
                    ->processEffectiveViolation($row);
                app(\App\Services\ProhibitedClothingSanctionRequestService::class)
                    ->attachNewlyConfirmedViolation($row);

                $this->notifyViolationOutcome($row, 'confirmed');

                AuditLog::create([
                    'actor_type' => 'admin',
                    'actor_id' => $adminId,
                    'action' => $isSelected ? 'Confirm Violation' : 'Automatically Confirm Earlier Violation',
                    'module' => 'Violations',
                    'description' => $isSelected
                        ? 'Confirmed violation #' . $row->violation_id . ' for student ' . ($row->student_number ?? 'unknown') . '.'
                        : 'Automatically confirmed earlier pending violation #' . $row->violation_id
                            . ' because later violation #' . $lockedViolation->violation_id
                            . ' was accepted for the same student and violation type.',
                ]);

                if ($isSelected) {
                    $confirmed = true;
                } else {
                    $automaticallyConfirmedCount++;
                }
            }
        });

        if (! $confirmed) {
            return back()->withErrors([
                'violation' => 'This violation has already been reviewed.',
            ]);
        }

        $message = 'Violation confirmed and added to the student\'s record.';
        if ($automaticallyConfirmedCount > 0) {
            $message .= ' ' . $automaticallyConfirmedCount
                . ' earlier pending violation(s) for the same violation type were also automatically accepted.';
        }

        return back()->with('success', $message);
    }

    public function denyViolation(Request $request, Violation $violation): \Illuminate\Http\RedirectResponse
    {
        if (strtolower((string) $violation->status) !== Violation::STATUS_PENDING) {
            return back()->withErrors([
                'violation' => 'This violation has already been reviewed.',
            ]);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $adminId = Auth::guard('admin')->id();

        DB::transaction(function () use ($violation, $adminId, $validated): void {
            $violation->update([
                'status' => Violation::STATUS_DENIED,
                'reviewed_by_admin_id' => $adminId,
                'reviewed_at' => now(),
                'review_remarks' => trim($validated['reason']),
            ]);

            $this->notifyViolationOutcome($violation, 'denied');

            AuditLog::create([
                'actor_type' => 'admin',
                'actor_id' => $adminId,
                'action' => 'Deny Violation',
                'module' => 'Violations',
                'description' => 'Denied violation #' . $violation->violation_id . ' for student ' . ($violation->student_number ?? 'unknown') . '. Reason: ' . trim($validated['reason']) . '.',
            ]);
        });

        return back()->with('success', 'Violation denied. The student and recording security officer were notified.');
    }

    /**
     * Notify the student and security about the admin decision on a
     * security-recorded violation.
     */
    private function notifyViolationOutcome(Violation $violation, string $decision): void
    {
        $student = $violation->student;
        $studentName = $student
            ? trim(($student->first_name ?? '') . ' ' . ($student->last_name ?? ''))
            : ($violation->student_number ?? 'a student');
        $violationLabel = $violation->violationType?->violation_type
            ?? $violation->violation_type_display
            ?? 'the recorded violation';
        $reason = trim((string) $violation->review_remarks);

        // The officer/admin who recorded this violation. Security recordings
        // carry recorded_by_security_id and are notified through the SECURITY
        // inbox; an OSS Staff recording is an ADMIN-actor row (recorder_type =
        // 'admin' with recorder_id set) and is notified through the ADMIN
        // inbox addressed to that exact OSS Staff account, under its own target
        // type so the notification opens inside the OSS Staff module.
        $recordingSecurityId = (int) ($violation->recorded_by_security_id ?? 0);
        $recordingSecurityId = $recordingSecurityId > 0 ? $recordingSecurityId : null;

        // An OSS Staff recording: an admin-actor row recorded by a SPECIFIC
        // admin account. Rows recorded directly by a plain administrator from
        // the admin module are also admin-actor; the OSS Staff rows are the
        // ones whose recorder is an OSS Staff account.
        $recordingOssStaffId = null;
        if ($recordingSecurityId === null
            && (string) $violation->recorder_type === 'admin'
            && (int) ($violation->recorder_id ?? 0) > 0) {
            $recorder = $violation->recorder;
            if ($recorder instanceof \App\Models\Admin && $recorder->isOssStaff()) {
                $recordingOssStaffId = (int) $violation->recorder_id;
            }
        }

        if ($decision === 'confirmed') {
            // Notify the student their violation is now on their record.
            try {
                app(\App\Services\StudentNotificationService::class)->create(
                    studentNumber: $violation->student_number,
                    type: 'violation',
                    title: 'Violation Confirmed',
                    message: 'Your recorded violation (' . $violationLabel . ') has been confirmed and added to your Student Record.',
                    targetType: 'violation',
                    targetId: (int) $violation->violation_id,
                );
            } catch (\Throwable $e) {
                // Notification must never break the confirmation.
            }

            // Notify the recording SECURITY officer of the confirmation.
            try {
                app(\App\Services\SecurityNotificationService::class)->create(
                    type: 'violation',
                    title: 'Violation Confirmed',
                    message: 'The violation you recorded for ' . $studentName . ' (' . ($violation->student_number ?? '') . ') has been confirmed by the administrator.',
                    targetType: 'violation',
                    targetId: (int) $violation->violation_id,
                    recipientId: $recordingSecurityId,
                );
            } catch (\Throwable $e) {
                // Notification must never break the confirmation.
            }

            $this->notifyOssStaffRecorder($violation, $recordingOssStaffId, 'confirmed', $studentName, $violationLabel, $reason);
        } else {
            // Notify the student their violation was denied with the reason.
            try {
                app(\App\Services\StudentNotificationService::class)->create(
                    studentNumber: $violation->student_number,
                    type: 'violation',
                    title: 'Violation Rejected',
                    message: 'A recorded violation (' . $violationLabel . ') was not confirmed. Reason: ' . ($reason !== '' ? $reason : 'No reason provided.'),
                    targetType: 'violation',
                    targetId: (int) $violation->violation_id,
                );
            } catch (\Throwable $e) {
                // Notification must never break the denial.
            }

            // Notify the recording SECURITY officer of the denial + reason.
            try {
                app(\App\Services\SecurityNotificationService::class)->create(
                    type: 'violation',
                    title: 'Violation Rejected',
                    message: 'The violation you recorded for ' . $studentName . ' (' . ($violation->student_number ?? '') . ') was denied by the administrator. Reason: ' . ($reason !== '' ? $reason : 'No reason provided.'),
                    targetType: 'violation',
                    targetId: (int) $violation->violation_id,
                    recipientId: $recordingSecurityId,
                );
            } catch (\Throwable $e) {
                // Notification must never break the denial.
            }

            $this->notifyOssStaffRecorder($violation, $recordingOssStaffId, 'denied', $studentName, $violationLabel, $reason);
        }
    }

    /**
     * Notify the OSS Staff member who recorded this violation about the
     * administrator's decision.
     *
     * The notification is an ADMIN notification addressed to that exact OSS
     * Staff account, tagged `oss_staff_violation` so opening it returns the
     * member to the OSS Staff module (their tracker, or the student record for
     * a confirmed row) rather than the Admin confirmation queue.
     *
     * No-op for rows that were not recorded by an OSS Staff account.
     */
    private function notifyOssStaffRecorder(
        Violation $violation,
        ?int $ossStaffId,
        string $decision,
        string $studentName,
        string $violationLabel,
        string $reason
    ): void {
        if ($ossStaffId === null) {
            return;
        }

        try {
            $confirmed = $decision === 'confirmed';

            app(\App\Services\AdminNotificationService::class)->create(
                type: 'violation',
                title: $confirmed ? 'Violation Confirmed' : 'Violation Rejected',
                message: $confirmed
                    ? 'The violation you recorded for ' . $studentName . ' (' . ($violation->student_number ?? '') . ') has been confirmed by the administrator.'
                    : 'The violation you recorded for ' . $studentName . ' (' . ($violation->student_number ?? '') . ') was denied by the administrator. Reason: ' . ($reason !== '' ? $reason : 'No reason provided.'),
                targetType: 'oss_staff_violation',
                targetId: (int) $violation->violation_id,
                recipientId: $ossStaffId,
                recipientType: \App\Models\AdminNotification::AUDIENCE_ADMIN,
            );
        } catch (\Throwable $e) {
            // Notification must never break the decision.
        }
    }

public function show(Request $request, int $user_id)
{
    $student = User::with([
        'studentInfo.program',
        'studentInfo.year',
        'studentInfo.section',
        'studentInfo.studentStatus',
    ])
    ->where('user_id', $user_id)
    ->firstOrFail();

    // Retrieve records linked by user_id.
    // Also include legacy records linked by student_number.
    $violationQuery = function () use ($student) {
        return Violation::where(function ($query) use ($student) {
            $query->where('user_id', $student->user_id);

            if (!empty($student->student_number)) {
                $query->orWhere(function ($legacyQuery) use ($student) {
                    $legacyQuery->whereNull('user_id')
                        ->where('student_number', $student->student_number);
                });
            }
        })->effective();
    };

    $allViolations = $violationQuery()
        ->with([
            'violationType.violationCategory',
            'recorder.adminInfo',
        ])
        ->latest('violation_date')
        ->get();

$individualViolations = $violationQuery()
    ->with([
        'violationType.violationCategory',
        'recorder.adminInfo',
        'recordingSecurity.securityInfo',
    ])
    ->latest('violation_date')
    ->paginate(10)
    ->appends($request->query());

    $totalViolations = $allViolations->count();

    $majorViolations = $allViolations
        ->filter(fn ($v) => strcasecmp(
            optional(optional($v->violationType)->violationCategory)->category_name ?? '',
            'Major'
        ) === 0)
        ->count();

    $sanctionRecords = StudentSanctionRecord::where('student_number', $user_id)->get();

    $outstandingSanctions = $sanctionRecords
        ->filter(fn ($r) => strcasecmp((string) $r->status, 'Completed') !== 0)
        ->count();

    $completedSanctions = $sanctionRecords
        ->filter(fn ($r) => strcasecmp((string) $r->status, 'Completed') === 0)
        ->count();

    // Group by the RESOLVED violation type, not the raw column.
    //
    // `violation_tbl.violation_type` holds the type ID for records created by
    // the app, but legacy rows can hold the type NAME. Grouping on the raw column
    // therefore split one violation type into two rows (one keyed by "10", one by
    // "No ID") and the table printed the bare number. Keying on the relationship's
    // ID keeps one row per real type and lets every row print its human-readable
    // name.
    //
    // A legacy name-valued row has no relationship match, so its raw value is
    // resolved back to a type ID through the same violation_type_tbl data.
    $typeIdByName = ViolationType::query()
        ->pluck('violation_type_id', 'violation_type')
        ->mapWithKeys(fn ($id, $name) => [mb_strtolower(trim((string) $name)) => $id])
        ->all();

    $summary = $allViolations
        ->groupBy(function (Violation $violation) use ($typeIdByName) {
            $resolvedId = $violation->resolvedViolationType()?->violation_type_id;

            if ($resolvedId !== null) {
                return 'type:' . $resolvedId;
            }

            $raw = mb_strtolower(trim((string) $violation->violation_type));

            // Legacy row: map the stored NAME back to its type ID.
            return isset($typeIdByName[$raw])
                ? 'type:' . $typeIdByName[$raw]
                : 'raw:' . $raw;
        })
        ->map(function ($records) {
            $latest = $records->first();
            $resolvedType = $latest->resolvedViolationType();
            $offenseLevel = $this->formatOffenseLevel($records->count());

            $disciplinarySanction = DisciplinarySanction::where(
                    'violation_type_id',
                    optional($latest->violationType)->violation_type_id
                )
                ->where('offense_level', $offenseLevel)
                ->first();

            $sanctionRequest = SanctionRequest::where(
                    'student_number',
                    $latest->student_number
                )
                ->where(
                    'violation_type_id',
                    optional($latest->violationType)->violation_type_id
                )
                ->latest('request_date')
                ->first();

            $policy = app(ProhibitedClothingServiceBalanceService::class);
            $isProhibitedClothing = $policy->appliesToViolation($latest);
            $outstandingHours = $isProhibitedClothing
                ? $policy->outstandingHours((int) $latest->user_id)
                : null;
            $sanctionText = strtolower((string) ($isProhibitedClothing
                ? $policy->policySanctionText((int) $records->count())
                : ($disciplinarySanction?->disciplinary_sanction ?? '')));
            $violationStatus = str_contains($sanctionText, 'warning')
                ? 'Warning'
                : (($isProhibitedClothing || $disciplinarySanction) ? 'Sanction' : 'Unknown');

            return [
'category' => $resolvedType?->violationCategory?->category_name ?? '-',

'violation_type' => $resolvedType?->violation_type ?? 'Unknown Violation',
                'offense_level' => $offenseLevel,
                'status' => $sanctionRequest?->status ?? 'No Request',
                'violation_status' => $violationStatus,
                'remarks' => $records->count() > 1
                    ? '(Multiple instances - see log)'
                    : ($latest->description ?: '-'),
                'sanction' => $isProhibitedClothing
                    ? ((int) $records->count() === 1
                        ? 'Warning Only'
                        : $outstandingHours . ' Hours Outstanding')
                    : ($disciplinarySanction?->disciplinary_sanction ?? '-'),
                'outstanding_hours' => $outstandingHours,
                'total' => $records->count(),
            ];
        })
        ->values();

    $source = (string) ($request->input('source') ?: 'results');
    $backRoute = match ($source) {
        'dashboard' => route('admin.dashboard'),
        'reports' => route('admin.reports'),
        default => route('admin.violations.index', $request->except(['student_number', 'source'])),
    };
    $backLabel = match ($source) {
        'dashboard' => 'Back to Dashboard',
        'reports' => 'Back to Reports',
        default => 'Back to Results',
    };

    // When this endpoint is used by the student-history modal (AJAX), return a
    // clean partial WITHOUT the admin layout so it renders inside the modal.
    if ($request->ajax() || $request->wantsJson() || $request->header('X-Requested-With') === 'XMLHttpRequest') {
        return view(
            'admin.violations.partials.student-record-partial',
            compact(
                'student',
                'summary',
                'individualViolations',
                'totalViolations',
                'majorViolations',
                'outstandingSanctions',
                'completedSanctions'
            )
        );
    }

    return view(
        'admin.violations.show',
        compact(
            'student',
            'summary',
            'individualViolations',
            'totalViolations',
            'majorViolations',
            'outstandingSanctions',
            'completedSanctions',
            'backRoute',
            'backLabel'
        )
    );
}
    /*
    |--------------------------------------------------------------------------
    | Search Student
    |--------------------------------------------------------------------------
    */
public function searchStudents(Request $request)
{
    $search = $request->search;

    $students = User::with([
        'studentInfo.program',
        'studentInfo.year',
        'studentInfo.section',
        'studentInfo.studentStatus'
    ])
    ->whereHas('role', function ($query) {
        $query->where('roles_name', 'Student');
    })
    ->where(function ($query) use ($search) {

        $query->where('student_number', 'like', "%{$search}%")
              ->orWhere('first_name', 'like', "%{$search}%")
              ->orWhere('last_name', 'like', "%{$search}%");

    })
    ->limit(10)
    ->get();

    return response()->json($students);
}
   public function searchStudent(Request $request): JsonResponse
{
    $keyword = trim($request->search);

    if ($keyword === '') {
        return response()->json([]);
    }

    $students = User::with([
        'studentInfo.program',
        'studentInfo.year',
        'studentInfo.section',
        'studentInfo.studentStatus',
    ])
    ->whereHas('role', function ($query) {
        $query->where('roles_name', 'Student');
    })
    ->where(function ($query) use ($keyword) {

        $query->where('student_number', 'like', "%{$keyword}%")
              ->orWhere('first_name', 'like', "%{$keyword}%")
              ->orWhere('last_name', 'like', "%{$keyword}%");

    })
    ->orderBy('last_name')
    ->limit(10)
    ->get();

    return response()->json($students->map(function (User $student) {
        return [
            'user_id' => (int) $student->user_id,
            'student_number' => $student->student_number,
            'first_name' => $student->first_name,
            'last_name' => $student->last_name,
            'account_active' => $student->isActiveAccount(),
            'program' => [
                'program_name' => $student->studentInfo?->program?->program_name,
            ],
            'year' => [
                'year_name' => $student->studentInfo?->year?->year,
            ],
            'section' => [
                'section_name' => $student->studentInfo?->section?->section_name,
            ],
        ];
    }));
}

    public function getViolationTypes(Request $request): JsonResponse
    {
        $categoryId = $request->integer('category_id');

        if (!$categoryId) {
            return response()->json([]);
        }

        $types = ViolationType::where('violation_category_id', $categoryId)
            ->orderBy('violation_type')
            ->get([
                'violation_type_id',
                'violation_type',
            ]);

        return response()->json($types);
    }


    /*
    |--------------------------------------------------------------------------
    | Preview Violation
    |--------------------------------------------------------------------------
    */

    public function previewViolation(Request $request): JsonResponse
    {
        // Use the internal account ID as the canonical student identity.
        // Student numbers are optional and must not block preview.
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users_tbl,user_id'],
            'violation_type_id' => ['required', 'integer', 'exists:violation_type_tbl,violation_type_id'],
        ]);

        $preview = app(\App\Services\ViolationRecordingService::class)
            ->previewViolationData(
                (int) $validated['user_id'],
                (int) $validated['violation_type_id']
            );

        if ($preview === null) {
            return response()->json([
                'message' => 'Violation type not found.',
            ], 404);
        }

        return response()->json($preview);
    }

    /*
    |--------------------------------------------------------------------------
    | Helper : Format Offense Level
    |--------------------------------------------------------------------------
    */

    public static function formatOffenseLevelStatic(int $count): string
    {
        if ($count === 1) {
            return '1st Offense';
        }

        if ($count === 2) {
            return '2nd Offense';
        }

        if ($count === 3) {
            return '3rd Offense';
        }

        $suffix = match (true) {
            $count % 100 >= 11 && $count % 100 <= 13 => 'th',
            $count % 10 === 1 => 'st',
            $count % 10 === 2 => 'nd',
            $count % 10 === 3 => 'rd',
            default => 'th',
        };

        return "{$count}{$suffix} Offense";
    }

    private function formatOffenseLevel(int $count): string
    {
        return self::formatOffenseLevelStatic($count);
    }

    /*
    |--------------------------------------------------------------------------
    | CONTINUES IN PART 3
    |--------------------------------------------------------------------------
    */
        /*
    |--------------------------------------------------------------------------
    | Store Violation
    |--------------------------------------------------------------------------
    */

public function store(\App\Http\Requests\StoreViolationRequest $request): JsonResponse
{
    $validated = $request->validated();

    // Resolve the selected account by user_id. student_number is optional
    // profile/display data and may legitimately be NULL.
    $student = \App\Models\User::query()
        ->findOrFail((int) $validated['user_id']);
    $validated['student_number'] = $student->student_number;

    $violationType = ViolationType::findOrFail(
        $validated['violation_type_id']
    );

    DB::beginTransaction();

    try {

            /*
            |--------------------------------------------------------------------------
            | Prevent Duplicate Records
            |--------------------------------------------------------------------------
            */

            $exists = Violation::where('user_id', (int) $student->user_id)
                ->where('violation_type_id', (int) $violationType->violation_type_id)
                ->whereDate(
                    'violation_date',
                    date(
                        'Y-m-d',
                        strtotime($validated['violation_date'])
                    )
                )
                // A denied violation should not block re-recording the same real
                // incident; pending + confirmed still block a same-day duplicate.
                ->notDenied()
                ->exists();

            if ($exists) {

                DB::rollBack();

                return response()->json([

                    'message' =>
                        'A violation of this type has already been recorded for this student today.'

                ], 422);

            }

            /*
            |--------------------------------------------------------------------------
            | Create Violation
            |--------------------------------------------------------------------------
            */

            $admin = Auth::guard('admin')->user();
            $adminName = trim(
                (string) ($admin?->adminInfo?->firstname ?? '') . ' ' .
                (string) ($admin?->adminInfo?->middlename ?? '') . ' ' .
                (string) ($admin?->adminInfo?->lastname ?? '')
            );

            $violation = Violation::create([

                'user_id' => (int) $student->user_id,
                'student_number' => $validated['student_number'],

                'violation_type_id' => (int) $violationType->violation_type_id,

                'violation_date' => $validated['violation_date'],

                'description' => trim(
                    $validated['description']
                ),

'recorder_id' => Auth::guard('admin')->id(),
                'recorder_type' => 'admin',
                'recorder_name' => $adminName !== ''
                    ? $adminName
                    : ($admin?->email ? 'Admin: ' . $admin->email : 'Admin #' . Auth::guard('admin')->id()),
                // Admin-recorded violations are recorded by the confirming
                // authority itself, so they count immediately.
                'status' => Violation::STATUS_CONFIRMED,
                'reviewed_by_admin_id' => Auth::guard('admin')->id(),
                'reviewed_at' => now(),
            ]);

            app(ProhibitedClothingServiceBalanceService::class)
                ->processEffectiveViolation($violation);

            // A newly confirmed Prohibited Clothing violation joins the
            // student's existing consolidated request instead of opening a
            // second one.
            app(\App\Services\ProhibitedClothingSanctionRequestService::class)
                ->attachNewlyConfirmedViolation($violation);

            // Persist any captured/uploaded evidence using the existing
            // evidence subsystem (private storage, evidence codes, security
            // events). Runs inside the same transaction so a storage failure
            // rolls back the violation too.
            $captureSessionId = $request->input('capture_session_id')
                ? (string) $request->input('capture_session_id')
                : null;
            $this->storeEvidence($violation, $request, (int) Auth::guard('admin')->id(), $captureSessionId);

            DB::commit();

            // Notify the student about the recorded violation (target-aware).
            try {
                app(\App\Services\StudentNotificationService::class)->create(
                    studentNumber: (string) ($validated['student_number'] ?? ''),
                    type: 'violation',
                    title: 'Violation Notice',
                    message: 'A violation has been recorded against your record: ' . $violationType->violation_type . '. Please review your Student Record.',
                    targetType: 'violation',
                    targetId: (int) $violation->violation_id,
                    userId: (int) $student->user_id,
                );
            } catch (\Throwable $e) {
                // Notification must never break the violation recording.
            }

            return response()->json([
                'success' => true,
                'message' => 'Violation recorded successfully.',
                'data' => $violation,
            ]);

        } catch (\Throwable $exception) {

            DB::rollBack();

            // Server-side diagnostics only: full technical detail is logged for
            // correlation but never returned to the client, and the student
            // number (PII) is deliberately excluded from logs.
            Log::error('Admin violation store failed', [
                'user_id' => $request->input('user_id'),
                'violation_type_id' => $request->input('violation_type_id'),
                'error' => $exception->getMessage(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);

            return \App\Support\Responses::unexpectedError();
        }
    }

    /**
     * Store uploaded/captured evidence for an admin-recorded violation,
     * privately, with a unique evidence code and evidence security event.
     * Runs inside the caller's DB transaction.
     */
    private function storeEvidence(Violation $violation, Request $request, int $adminId, ?string $captureSessionId = null): void
    {
        $evidenceFiles = $request->allFiles()['evidence'] ?? [];

        if ($evidenceFiles === []) {
            return;
        }

        $captureMethods = (array) $request->input('capture_methods', []);
        $capturedAts = (array) $request->input('captured_ats', []);
        $evidenceService = app(EvidenceSecurityService::class);

        if ($evidenceFiles !== []) {
            // Production guard: refuse to write confidential evidence to an
            // ephemeral filesystem when object storage is misconfigured.
            \App\Support\Storage\EvidenceDisk::assertWritable();
        }

        foreach ($evidenceFiles as $index => $evidenceFile) {
            $evidenceCode = $evidenceService->nextEvidenceCode();
            $directory = 'violation-evidence/' . $violation->violation_id;
            $extension = strtolower($evidenceFile->getClientOriginalExtension());
            // Server-side filename derived from the unique evidence code — the
            // original filename is never trusted or used on disk.
            $filename = $evidenceCode . '.' . ($extension !== '' ? $extension : 'bin');
            $disk = $evidenceService->evidenceDisk();

            $isCamera = strcasecmp((string) ($captureMethods[$index] ?? ''), 'camera') === 0;
            $capturedAt = isset($capturedAts[$index]) && $capturedAts[$index] !== ''
                ? \Carbon\Carbon::parse($capturedAts[$index])
                : null;

            $evidence = ViolationEvidence::create([
                'evidence_code' => $evidenceCode,
                'capture_session_id' => $captureSessionId,
                'violation_id' => $violation->violation_id,
                'disk_path' => $directory . '/' . $filename,
                'original_name' => $evidenceFile->getClientOriginalName(),
                'mime_type' => $evidenceFile->getMimeType(),
                'capture_method' => $isCamera
                    ? ViolationEvidence::CAPTURE_CAMERA
                    : ViolationEvidence::CAPTURE_UPLOAD,
                // The client `watermarked` flag is never proof. The server
                // re-bakes the watermark and records server_watermarked.
                'watermarked' => false,
                'server_watermarked' => false,
                'captured_at' => $capturedAt,
                'file_size' => $evidenceFile->getSize(),
                'ip_address' => $evidenceService->clientIp($request),
                'user_agent' => $evidenceService->userAgent($request),
                'uploader_type' => 'admin',
                'uploader_id' => $adminId,
            ]);

            // Final trusted image: server-side watermark (images only), stored
            // on the private disk, with SHA-256 of the FINAL bytes.
            $store = app(\App\Services\EvidenceWatermarkService::class)->storeOfficialFile(
                $evidenceFile,
                $directory,
                $filename,
                $evidenceCode,
                (string) ($violation->student_number ?? ''),
                $capturedAt?->format('Y-m-d H:i:s'),
            );

            $storedPath = $store['path'];
            if ($storedPath === '' || ! $disk->exists($storedPath)) {
                // The row was created moments ago inside the caller's
                // transaction, so re-throwing rolls it back. Remove any object
                // that did land so no unreferenced confidential file survives.
                try {
                    $disk->delete($storedPath);
                } catch (\Throwable $ignored) {
                    // Best-effort cleanup only.
                }

                throw new \RuntimeException('Unable to store evidence file.');
            }

            $storedSize = \App\Support\Storage\EvidenceDisk::size($storedPath);

            $evidence->update([
                'disk_path' => $storedPath,
                'file_size' => $storedSize ?? $evidenceFile->getSize(),
                'server_watermarked' => $store['server_watermarked'],
                'watermarked' => $store['server_watermarked'] || $isCamera,
                'sha256_hash' => $store['sha256'],
            ]);

            $evidenceService->logEvent(
                EvidenceSecurityEvent::EVIDENCE_UPLOADED,
                $violation->violation_id,
                $evidence->evidence_id,
                'info',
                $request,
                [
                    'method' => $evidence->capture_method,
                    'code' => $evidenceCode,
                    'sha256' => $store['sha256'],
                    'server_watermarked' => $store['server_watermarked'],
                ],
                'admin',
                $adminId,
                $captureSessionId,
            );
        }
    }

    public function history(Request $request)
{
    $violations = Violation::with([
        'student.studentInfo.program',
        'violationType.violationCategory',
        'recorder.adminInfo'
    ])
    ->notDenied()
    ->when($request->student, function ($query) use ($request) {
        $query->whereHas('student', function ($q) use ($request) {
            $q->where('student_number', 'like', "%{$request->student}%")
              ->orWhere('first_name', 'like', "%{$request->student}%")
              ->orWhere('last_name', 'like', "%{$request->student}%");
        });
    })
    ->latest('violation_date')
    ->paginate(15, ['*'], 'history_page')
    ->withQueryString();

    return view(
        'admin.violations.history',
        compact('violations')
    );
}

    /**
     * Record an evidence security event from the admin record-violation
     * camera capture flow (mirror of the security portal's endpoint, but
     * admin-guarded). These are detection/deterrence indicators only.
     */
    public function logEvidenceSecurityEvent(Request $request): JsonResponse
    {
        $admin = Auth::guard('admin')->user();
        if (! $admin) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $allowed = [
            EvidenceSecurityEvent::CAMERA_PORTAL_OPENED,
            EvidenceSecurityEvent::SECURITY_NOTICE_ACCEPTED,
            EvidenceSecurityEvent::CAMERA_INITIALIZED,
            EvidenceSecurityEvent::CAMERA_PERMISSION_DENIED,
            EvidenceSecurityEvent::CAMERA_ERROR,
            EvidenceSecurityEvent::EVIDENCE_CAPTURED,
            EvidenceSecurityEvent::PAGE_BLURRED,
            EvidenceSecurityEvent::PAGE_FOCUS_RESTORED,
            EvidenceSecurityEvent::PAGE_VISIBILITY_CHANGED,
            EvidenceSecurityEvent::POSSIBLE_SCREEN_CAPTURE,
            EvidenceSecurityEvent::PRINTSCREEN_DETECTED,
            EvidenceSecurityEvent::CAPTURE_ABANDONED,
        ];

        $eventType = (string) $request->input('event_type', '');
        if (! in_array($eventType, $allowed, true)) {
            return response()->json(['message' => 'Unsupported event.'], 422);
        }

        $violationId = $request->input('violation_id') ? (int) $request->input('violation_id') : null;
        $evidenceId = $request->input('evidence_id') ? (int) $request->input('evidence_id') : null;
        $captureSessionId = $request->input('capture_session_id') ? (string) $request->input('capture_session_id') : null;
        $severity = (string) $request->input('severity', 'info');
        $severity = in_array($severity, ['info', 'warning', 'critical'], true) ? $severity : 'info';
        $meta = $request->input('meta');
        $meta = is_array($meta) ? $meta : (is_string($meta) && $meta !== '' ? ['detail' => $meta] : null);

        app(EvidenceSecurityService::class)->logEvent(
            $eventType,
            $violationId,
            $evidenceId,
            $severity,
            $request,
            $meta,
            'admin',
            (int) $admin->id,
            $captureSessionId,
        );

        return response()->json(['success' => true]);
    }

    /**
     * Serve a violation evidence file from private storage to an admin.
     *
     * @return \Symfony\Component\HttpFoundation\StreamedResponse
     */
    public function downloadEvidence(ViolationEvidence $evidence, Request $request)
    {
        $violation = $evidence->violation;

        if (! $violation) {
            abort(404);
        }

        $adminId = (int) Auth::guard('admin')->id();

        // A present violation but an absent/older-format storage key is handled
        // by the shared responder, which returns a controlled error rather than
        // a raw 404 page. Storage stays private — the file is streamed.
        if (! $evidence->disk_path) {
            return \App\Services\PrivateFileResponder::stream(
                'evidence',
                null,
                $evidence->original_name,
                ['evidence_id' => $evidence->evidence_id ?? null]
            );
        }

        // Audit the access + record an evidence security event.
        app(EvidenceSecurityService::class)->auditEvidenceAccess(
            'EVIDENCE_VIEWED',
            $evidence,
            'admin',
            $adminId,
            $request,
        );

        return \App\Services\PrivateFileResponder::stream(
            'evidence',
            $evidence->disk_path,
            $evidence->original_name,
            ['evidence_id' => $evidence->evidence_id ?? null]
        );
    }

    /**
     * Return the security-event timeline for an evidence row (admin review).
     * Events are detection indicators that require administrative review —
     * they never assert a screenshot "confirmed" occurred.
     */
    public function evidenceEvents(ViolationEvidence $evidence, Request $request): JsonResponse
    {
        $adminId = (int) Auth::guard('admin')->id();

        $events = $evidence->securityEvents()
            ->orderBy('event_id')
            ->get()
            ->map(fn ($event) => [
                'id' => $event->event_id,
                'type' => $event->event_type,
                'severity' => $event->severity,
                'created_at' => optional($event->created_at)->format('M d, Y h:i A'),
                'ip' => $event->ip_address,
                'user_agent' => $event->user_agent,
                'meta' => $event->meta,
                'capture_session_id' => $event->capture_session_id,
            ]);

        // Viewing the security timeline is itself an audited evidence access.
        app(EvidenceSecurityService::class)->auditEvidenceAccess(
            'EVIDENCE_VIEWED',
            $evidence,
            'admin',
            $adminId,
            $request,
        );

        return response()->json([
            'success' => true,
            'evidence' => [
                'code' => $evidence->evidence_code,
                'student' => $evidence->violation?->student_number,
                'captured_at' => optional($evidence->captured_at)->format('M d, Y h:i A'),
                'method' => $evidence->capture_method,
                // server_watermarked is the TRUSTED flag (the client `watermarked`
                // flag alone is not proof a watermark exists on the stored image).
                'watermarked' => (bool) $evidence->server_watermarked,
                'sha256' => $evidence->sha256_hash,
                'capture_session_id' => $evidence->capture_session_id,
            ],
            'events' => $events,
        ]);
    }

}
