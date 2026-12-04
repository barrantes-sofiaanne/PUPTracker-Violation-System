<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\DisciplinarySanction;
use App\Models\Notification;
use App\Models\SanctionProof;
use App\Models\SanctionRequest;
use App\Models\StudentSanctionRecord;
use App\Models\User;
use App\Models\Violation;
use App\Models\ViolationType;
use App\Services\ProhibitedClothingServiceBalanceService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SanctionController extends Controller
{
    public function index()
    {
        // Flip any In Progress/Pending sanctions past their deadline to Overdue
        // (fires one-time notifications) before listing.
        try {
            app(\App\Services\SanctionOverdueService::class)->sweep();
        } catch (\Throwable $e) {
            // Sweep failures must never block the sanctions page.
        }

        $sanctions = DisciplinarySanction::with('violationType.violationCategory')
            ->orderBy('violation_type_id')
            ->orderBy('offense_level')
            ->get();

        $violationTypes = ViolationType::with('violationCategory')
            ->orderBy('violation_type')
            ->get();

        $requests = SanctionRequest::with(['student', 'studentByNumber', 'violationType.violationCategory'])
            ->where('is_active', true)
            ->latest('request_date')
            ->paginate(15, ['*'], 'requests_page')
            ->withQueryString();

        /*
         * Do NOT filter on `violation.violationType`: the consolidated
         * Prohibited Clothing record resolves its type through the linked
         * violation (which may only carry the legacy `violation_type` raw
         * value), or through its assigned disciplinary sanction. A hard
         * `whereHas('violation.violationType')` would silently drop those
         * records from the Admin list.
         */
        $studentSanctionsQuery = StudentSanctionRecord::with([
            'violation.violationType.violationCategory',
            'assignedSanction.violationType.violationCategory',
            'student',
            'studentByNumber',
            'completionReviewer',
        ]);
        $recordSearch = trim((string) request('record_search', ''));
        if ($recordSearch !== '') {
            $studentSanctionsQuery->where(function ($query) use ($recordSearch) {
                $query->where('student_number', 'like', '%' . $recordSearch . '%');

                if (StudentSanctionRecord::supportsUserId()) {
                    $query->orWhereHas('student', function ($studentQuery) use ($recordSearch) {
                        $studentQuery->where('first_name', 'like', '%' . $recordSearch . '%')
                            ->orWhere('last_name', 'like', '%' . $recordSearch . '%');
                    });
                }

                $query->orWhereHas('studentByNumber', function ($studentQuery) use ($recordSearch) {
                    $studentQuery->where('first_name', 'like', '%' . $recordSearch . '%')
                        ->orWhere('last_name', 'like', '%' . $recordSearch . '%');
                })
                    ->orWhereHas('assignedSanction.violationType', function ($violationTypeQuery) use ($recordSearch) {
                        $violationTypeQuery->where('violation_type', 'like', '%' . $recordSearch . '%');
                    });
            });
        }

        $recordStatuses = request('record_statuses', []);
        if (!is_array($recordStatuses)) {
            $recordStatuses = [];
        }

        $normalizedStatuses = array_values(array_filter(array_map(static function ($status) {
            return trim((string) $status);
        }, $recordStatuses)));

        if ($normalizedStatuses !== []) {
            $studentSanctionsQuery->whereIn('status', $normalizedStatuses);
        } else {
            $recordStatus = trim((string) request('record_status', ''));
            if ($recordStatus !== '') {
                $studentSanctionsQuery->where('status', $recordStatus);
            }
        }

        $recordViolationTypeId = request('record_violation_type');
        if (!empty($recordViolationTypeId)) {
            $recordViolationTypeId = (int) $recordViolationTypeId;
            $typeName = ViolationType::query()
                ->whereKey($recordViolationTypeId)
                ->value('violation_type');

            $studentSanctionsQuery->where(function ($query) use ($recordViolationTypeId, $typeName) {
                // 1. Linked violation's FK.
                $query->whereHas('violation', function ($violationQuery) use ($recordViolationTypeId) {
                    $violationQuery->where('violation_type_id', $recordViolationTypeId);
                })
                    // 2. Linked violation's legacy raw `violation_type` column.
                    ->orWhereHas('violation', function ($violationQuery) use ($recordViolationTypeId, $typeName) {
                        $violationQuery->whereNull('violation_type_id')
                            ->where(function ($raw) use ($recordViolationTypeId, $typeName) {
                                $raw->where('violation_type', (string) $recordViolationTypeId);

                                if ($typeName !== null && $typeName !== '') {
                                    $raw->orWhere('violation_type', $typeName);
                                }
                            });
                    })
                    // 3. Assigned disciplinary sanction's violation type.
                    ->orWhereHas('assignedSanction', function ($sanctionQuery) use ($recordViolationTypeId) {
                        $sanctionQuery->where('violation_type_id', $recordViolationTypeId);
                    });
            });
        }

        $recordFromDate = request('record_from_date');
        if (!empty($recordFromDate)) {
            $studentSanctionsQuery->whereDate('date_assigned', '>=', $recordFromDate);
        }

        $recordToDate = request('record_to_date');
        if (!empty($recordToDate)) {
            $studentSanctionsQuery->whereDate('date_assigned', '<=', $recordToDate);
        }

        $studentSanctions = $studentSanctionsQuery
            ->latest('date_assigned')
            ->paginate(15, ['*'], 'records_page')
            ->withQueryString();

        $policy = app(ProhibitedClothingServiceBalanceService::class);
        $requests->getCollection()->transform(function (SanctionRequest $request) use ($policy) {
            // Identity is users_tbl.user_id; the request's student number is
            // display data and may be NULL.
            $student = $request->resolveStudent();
            $studentId = (int) ($student?->user_id ?? 0);

            $offenseLevel = $studentId > 0
                ? app(\App\Services\OffenseNumberService::class)->currentOffenseLevel(
                    $studentId,
                    (int) $request->violation_type_id
                )
                : '';

            $latestViolation = null;
            if ($student) {
                $latestViolation = Violation::query()
                    ->where('user_id', (int) $student->user_id)
                    ->where('violation_type_id', $request->violation_type_id)
                    ->effective()
                    ->latest('violation_date')
                    ->orderByDesc('violation_id')
                    ->first();

                // Fall back to legacy rows that only carry a student number.
                if (! $latestViolation && $student->student_number) {
                    $latestViolation = Violation::query()
                        ->whereNull('user_id')
                        ->where('student_number', $student->student_number)
                        ->where('violation_type_id', $request->violation_type_id)
                        ->effective()
                        ->latest('violation_date')
                        ->orderByDesc('violation_id')
                        ->first();
                }
            }

            if ($policy->appliesToType($request->violationType)) {
                $effectiveOffense = $studentId > 0
                    ? $policy->effectiveOffenseNumber($studentId, (int) $request->violation_type_id)
                    : 0;
                $offenseLevel = app(\App\Services\OffenseNumberService::class)
                    ->formatOffenseLevel(max(1, $effectiveOffense));
                $assignedSanction = $policy->configuredSanction(
                    (int) $request->violation_type_id,
                    $effectiveOffense
                );
                $balance = $policy->outstandingHours($studentId);
                $sanctionDescription = $effectiveOffense <= 1
                    ? 'Warning Only'
                    : ($balance > 0
                        ? $balance . ' Hours Outstanding'
                        : 'Previous obligation completed - 0 Hours Outstanding');
            } else {
                $assignedSanction = DisciplinarySanction::where('violation_type_id', $request->violation_type_id)
                    ->where('offense_level', $offenseLevel)
                    ->first()
                    ?? DisciplinarySanction::where('violation_type_id', $request->violation_type_id)
                        ->orderBy('disciplinary_sanction_id')
                        ->first();
                $sanctionDescription = $assignedSanction?->disciplinary_sanction
                    ?? 'No matching sanction is configured yet.';
            }

            $request->setAttribute('resolved_offense_level', $offenseLevel);
            $request->setAttribute('resolved_violation_description', $latestViolation?->description ?? 'No remarks recorded.');
            $request->setAttribute('resolved_sanction_description', $sanctionDescription);

            return $request;
        });

        return view('admin.sanctions.index', compact('sanctions', 'violationTypes', 'requests', 'studentSanctions'));
    }

    public function showRequest(SanctionRequest $sanctionRequest)
    {
        $sanctionRequest->load(['student', 'studentByNumber', 'violationType.violationCategory']);

        $student = $sanctionRequest->resolveStudent();
        $latestViolation = $this->latestViolationFor($student, (int) $sanctionRequest->violation_type_id);

        $studentId = (int) ($student?->user_id ?? 0);
        $offenseLevel = $studentId > 0
            ? app(\App\Services\OffenseNumberService::class)->currentOffenseLevel(
                $studentId,
                (int) $sanctionRequest->violation_type_id
            )
            : '';
        $policy = app(ProhibitedClothingServiceBalanceService::class);
        $isProhibitedClothing = $policy->appliesToType($sanctionRequest->violationType);
        $effectiveOffenseNumber = $isProhibitedClothing
            ? $policy->effectiveOffenseNumber($studentId, (int) $sanctionRequest->violation_type_id)
            : null;
        if ($effectiveOffenseNumber !== null) {
            $offenseLevel = app(\App\Services\OffenseNumberService::class)
                ->formatOffenseLevel(max(1, $effectiveOffenseNumber));
        }
        $assignedSanction = $isProhibitedClothing
            ? $policy->configuredSanction(
                (int) $sanctionRequest->violation_type_id,
                (int) $effectiveOffenseNumber
            )
            : (DisciplinarySanction::where('violation_type_id', $sanctionRequest->violation_type_id)
                ->where('offense_level', $offenseLevel)
                ->first()
                ?? DisciplinarySanction::where('violation_type_id', $sanctionRequest->violation_type_id)
                    ->orderBy('disciplinary_sanction_id')
                    ->first());

        $suggestedDeadline = $this->deadlineFromSanctionText(
            $assignedSanction?->disciplinary_sanction,
            now()->startOfDay()
        );

        $isServiceSanction = $this->isServiceSanctionText($assignedSanction?->disciplinary_sanction);
        $outstandingServiceHours = $isProhibitedClothing
            ? $policy->outstandingHours($studentId)
            : null;

        return view('admin.sanctions.request', compact(
            'sanctionRequest',
            'latestViolation',
            'offenseLevel',
            'assignedSanction',
            'suggestedDeadline',
            'isServiceSanction',
            'isProhibitedClothing',
            'effectiveOffenseNumber',
            'outstandingServiceHours'
        ));
    }

    public function approveRequest(Request $request, SanctionRequest $sanctionRequest): RedirectResponse
    {
        if (!$sanctionRequest->is_active) {
            return back()->withErrors([
                'sanction_request' => 'This sanction request has already been processed.',
            ]);
        }
    $student = $sanctionRequest->resolveStudent();

    if (! $student || ! $student->isActiveAccount()) {
        return back()->withErrors([
            'sanction_request' => 'This sanction cannot be approved because the student account is inactive.',
        ]);
    }
        // Resolve the sanction that will be assigned so we can decide whether
        // the Community Service / Campus Service assignment fields are needed.
        // The office + starting date are REQUIRED only for those two types;
        // every other sanction type keeps its existing workflow untouched.
        $resolvedSanction = $this->resolveAssignedSanction(
            $student,
            (int) $sanctionRequest->violation_type_id
        );
        $isServiceSanction = $this->isServiceSanctionText($resolvedSanction?->disciplinary_sanction);

        $validated = $request->validate([
            'notification_date' => ['required', 'date'],
            'deadline_date' => ['nullable', 'date', 'after_or_equal:notification_date'],
            // Required ONLY for Community Service / Campus Service. For every
            // other sanction type these are optional and ignored.
            'designated_office' => array_filter([
                $isServiceSanction ? 'required' : 'nullable',
                'string',
                'max:255',
            ]),
            'starting_date' => array_filter([
                $isServiceSanction ? 'required' : 'nullable',
                'date',
            ]),
        ]);

        $adminId = Auth::guard('admin')->id();
        $scheduledDate = Carbon::parse($validated['notification_date'])->startOfDay();
        $deadlineDate = !empty($validated['deadline_date'])
            ? Carbon::parse($validated['deadline_date'])->endOfDay()
            : null;

        // Assignment fields are only meaningful for service sanctions. For any
        // other type they are stored as null so a record can never carry a
        // stale office/date from a previous assignment.
        $designatedOffice = ($isServiceSanction && !empty($validated['designated_office']))
            ? trim((string) $validated['designated_office'])
            : null;
        $startingDate = ($isServiceSanction && !empty($validated['starting_date']))
            ? Carbon::parse($validated['starting_date'])->startOfDay()
            : null;

        DB::transaction(function () use ($sanctionRequest, $adminId, $scheduledDate, &$deadlineDate, $designatedOffice, $startingDate): void {
           $student = $sanctionRequest->resolveStudent();
$violationType = $sanctionRequest->violationType;

if (!$student || !$violationType) {
    throw ValidationException::withMessages([
        'sanction_request' => 'This request cannot be processed because student or violation details are missing.',
    ]);
}

if (! $student->isActiveAccount()) {
    throw ValidationException::withMessages([
        'sanction_request' => 'This sanction cannot be created because the student account is inactive.',
    ]);
}

            $latestViolation = $this->latestViolationFor($student, (int) $violationType->violation_type_id);

            if (!$latestViolation) {
                throw ValidationException::withMessages([
                    'sanction_request' => 'No matching violation record was found for this request.',
                ]);
            }

            $offenseLevel = app(\App\Services\OffenseNumberService::class)
                ->currentOffenseLevel(
                    (int) $student->user_id,
                    (int) $violationType->violation_type_id
                );

            $policy = app(ProhibitedClothingServiceBalanceService::class);
            $assignedSanction = $policy->appliesToType($violationType)
                ? $policy->configuredSanction(
                    (int) $violationType->violation_type_id,
                    $policy->effectiveOffenseNumber(
                        (int) $student->user_id,
                        (int) $violationType->violation_type_id
                    )
                )
                : (DisciplinarySanction::where('violation_type_id', $violationType->violation_type_id)
                    ->where('offense_level', $offenseLevel)
                    ->first()
                    ?? DisciplinarySanction::where('violation_type_id', $violationType->violation_type_id)
                        ->orderBy('disciplinary_sanction_id')
                        ->first());

            $sanctionText = strtolower((string) ($assignedSanction?->disciplinary_sanction ?? ''));
           

            // A manually entered deadline always wins. Otherwise derive one
            // from durations stated in the sanction (e.g. "one month
            // suspension" or "one week community service").
            $deadlineDate ??= $this->deadlineFromSanctionText(
                $assignedSanction?->disciplinary_sanction,
                $scheduledDate
            );

            if ($policy->appliesToType($violationType)) {
                $record = $policy->assignRecord(
                    $student,
                    $latestViolation,
                    $assignedSanction,
                    [
                        'assigned_by_admin_id' => $adminId,
                        'date_assigned' => now(),
                        'deadline_date' => $deadlineDate,
                        'designated_office' => $designatedOffice,
                        'starting_date' => $startingDate,
                        'status' => StudentSanctionRecord::STATUS_IN_PROGRESS,
                    ]
                );

                if (! $record) {
                    throw ValidationException::withMessages([
                        'sanction_request' => 'No outstanding Prohibited Clothing service obligation is available to schedule.',
                    ]);
                }
            } else {
            $pendingRecord = StudentSanctionRecord::ownedBy($student)
                ->where('violation_id', $latestViolation->violation_id)
                ->where(function ($q) {
                    $q->where('status', StudentSanctionRecord::STATUS_PENDING)
                        ->orWhere('status', StudentSanctionRecord::STATUS_IN_PROGRESS)
                        ->orWhere('status', StudentSanctionRecord::STATUS_OVERDUE);
                })
                ->latest('record_id')
                ->first();

            if ($pendingRecord) {
                $pendingRecord->update([
                    'assigned_sanction_id' => $assignedSanction?->disciplinary_sanction_id,
                    'assigned_by_admin_id' => $adminId,
                    'date_assigned' => now(),
                    'deadline_date' => $deadlineDate,
                    // Service assignment (null for non-service sanctions).
                    'designated_office' => $designatedOffice,
                    'starting_date' => $startingDate,
                    // Approving assigns the sanction — it is now in progress.
                    'status' => StudentSanctionRecord::STATUS_IN_PROGRESS,
                ]);
            } else {
                $recordAttributes = [
                    'student_number' => $student->student_number,
                    'violation_id' => $latestViolation->violation_id,
                    'assigned_sanction_id' => $assignedSanction?->disciplinary_sanction_id,
                    'assigned_by_admin_id' => $adminId,
                    'status' => StudentSanctionRecord::STATUS_IN_PROGRESS,
                    'date_assigned' => now(),
                    'deadline_date' => $deadlineDate,
                    // Service assignment (null for non-service sanctions).
                    'designated_office' => $designatedOffice,
                    'starting_date' => $startingDate,
                ];

                if (StudentSanctionRecord::supportsUserId()) {
                    $recordAttributes['user_id'] = (int) $student->user_id;
                }

                StudentSanctionRecord::create($recordAttributes);
            }
            }

            $sanctionRequest->update([
                'is_active' => false,
                'status' => 'Approved',
                'approved_by_admin_id' => $adminId,
                'approved_at' => now(),
            ]);

            try {
$dateAssignedMessage = ' Date Assigned: '
    . $scheduledDate->format('M d, Y') . '.';

$serviceMessage = $designatedOffice
    ? ' Designated Office: ' . $designatedOffice . '.'
        . ($startingDate
            ? ' Starting Date: ' . $startingDate->format('M d, Y') . '.'
            : '')
    : '';


$deadlineMessage = $deadlineDate
    ? ' Deadline to Complete: ' . $deadlineDate->format('M d, Y') . '.'
    : '';

if ($designatedOffice && $startingDate) {
    // Service sanctions: tell the student where and when to render service.
    $serviceMessage = ' Designated Office: ' . $designatedOffice . '.'
        . ' Starting Date: ' . $startingDate->format('M d, Y') . '.';

    $notificationMessage =
        'Your sanction request has been approved. '
        . 'Please review your Sanction Record tab for the details '
        . 'of your assigned service.'
        . ' Date Assigned: ' . $scheduledDate->format('M d, Y') . '.'
        . $serviceMessage
        . $deadlineMessage;
} else {
    // Other sanctions: direct the student to the note and personal intervention.
    $notificationMessage =
        'Your sanction request has been approved. '
        . 'Please open the Sanction Record tab in your account '
        . 'and read the note regarding your assigned sanction. '
        . 'You are required to visit the Office of Student Services '
        . 'for personal intervention.'
        . ' Date Assigned: ' . $scheduledDate->format('M d, Y') . '.'
        . $deadlineMessage;
}

app(\App\Services\StudentNotificationService::class)->create(
    studentNumber: (string) ($student->student_number ?? ''),
    type: 'sanction',
    title: 'Sanction Request Approved',
    message: $notificationMessage,
    targetType: 'sanction_request',
    targetId: (int) $sanctionRequest->request_id,
    userId: (int) $student->user_id,
);

            } catch (\Throwable $e) {
                // Notification must never break the approval.
            }

            AuditLog::create([
                'actor_type' => 'admin',
                'actor_id' => $adminId,
                'action' => 'Approve',
                'module' => 'Sanction Requests',
                'description' => 'Approved sanction request #' . $sanctionRequest->request_id . ' for student ' . ($student->student_number ?? 'User ID ' . $student->user_id)
                    . ($designatedOffice ? ' with designated office "' . $designatedOffice . '"' : '')
                    . ($startingDate ? ' starting ' . $startingDate->format('Y-m-d') : '')
                    . ($deadlineDate ? ' with deadline ' . $deadlineDate->format('Y-m-d') : '') . '.',
            ]);
        });

        return back()->with('success', 'Sanction request approved and added to the student sanction tab.');
    }

   public function declineRequest(
    Request $request,
    SanctionRequest $sanctionRequest
): RedirectResponse {
    $validated = $request->validate([
        'decline_reason' => [
            'required',
            'string',
            'min:5',
            'max:2000',
        ],
    ]);
$reason = trim($validated['decline_reason']);
    if (!$sanctionRequest->is_active) {
        return back()->withErrors([
            'sanction_request' =>
                'This sanction request has already been processed.',
        ]);
    }

    $reason = trim($validated['decline_reason']);
    $adminId = Auth::guard('admin')->id();

    DB::transaction(function () use (
        $sanctionRequest,
        $adminId,
        $reason
    ): void {
        $student = $sanctionRequest->resolveStudent();

        $sanctionRequest->update([
            'is_active' => false,
            'status' => 'Declined',
            'decline_reason' => $reason,
            'approved_by_admin_id' => $adminId,
            'approved_at' => now(),
        ]);

        if ($student) {
            try {
                app(
                    \App\Services\StudentNotificationService::class
                )->create(
                    studentNumber: (string) ($student->student_number ?? ''),
                    type: 'sanction',
                    title: 'Sanction Request Declined',
                    message: 'Your sanction request was declined. Reason: '
                        . $reason
                        . ' You may submit a new request after addressing this reason.',
                    targetType: 'sanction_request',
                    targetId: (int) $sanctionRequest->request_id,
                    userId: (int) $student->user_id,
                );
            } catch (\Throwable $e) {
                // A notification failure must not undo the decline.
            }
        }

        AuditLog::create([
            'actor_type' => 'admin',
            'actor_id' => $adminId,
            'action' => 'Decline',
            'module' => 'Sanction Requests',
            'description' => 'Declined sanction request #'
                . $sanctionRequest->request_id
                . '. Reason: '
                . $reason,
        ]);
    });

    return back()->with(
        'success',
        'Sanction request declined and the student was notified.'
    );
}

    public function acceptProof(StudentSanctionRecord $studentSanctionRecord): RedirectResponse
    {
        $studentSanctionRecord->loadMissing('assignedSanction');

        if (! $studentSanctionRecord->is_open) {
            return back()->withErrors([
                'sanction_record' => 'Only open sanctions with a submitted proof can be completed.',
            ]);
        }

        // Non-service sanctions take NO proof of completion: the student is
        // directed to the Office of Student Services for a personal
        // consultation, and the administrator closes the record once that
        // consultation has taken place.
        $requiresProof = $studentSanctionRecord->requires_proof_of_completion;

        if ($requiresProof && ($studentSanctionRecord->proof_path === null || $studentSanctionRecord->proof_path === '')) {
            return back()->withErrors([
                'sanction_record' => 'This sanction has no submitted proof of completion to accept.',
            ]);
        }

        $adminId = Auth::guard('admin')->id();

        DB::transaction(function () use ($studentSanctionRecord, $adminId, $requiresProof): void {
            if (app(ProhibitedClothingServiceBalanceService::class)
                ->isObligationRecord((int) $studentSanctionRecord->record_id)) {
                app(ProhibitedClothingServiceBalanceService::class)
                    ->completeRecord($studentSanctionRecord, (int) $adminId);
            }

            $studentSanctionRecord->update([
                'status' => StudentSanctionRecord::STATUS_COMPLETED,
                'date_completed' => now(),
                'completion_reviewed_by_admin_id' => $adminId,
                'completion_reviewed_at' => now(),
                'completion_remarks' => null,
            ]);

            // Mark the latest submitted proof as accepted in history. Only
            // service sanctions have a proof to review.
            if ($requiresProof) {
                $this->markLatestProofReviewed($studentSanctionRecord, $adminId, 'accepted', null);
            }

            try {
                $recordStudent = $studentSanctionRecord->resolveStudent();
                app(\App\Services\StudentNotificationService::class)->create(
                    studentNumber: (string) ($recordStudent?->student_number ?? $studentSanctionRecord->student_number ?? ''),
                    type: 'sanction',
                    title: 'Sanction Completed',
                    message: $requiresProof
                        ? 'Your submitted proof of completion was accepted. Your sanction is now marked as completed.'
                        : 'Your disciplinary sanction has been marked as completed after your consultation at the Office of Student Services.',
                    targetType: 'sanction_request',
                    targetId: (int) $studentSanctionRecord->record_id,
                    userId: $recordStudent ? (int) $recordStudent->user_id : null,
                );
            } catch (\Throwable $e) {
                // Notification must never break the completion.
            }

            AuditLog::create([
                'actor_type' => 'admin',
                'actor_id' => $adminId,
                'action' => $requiresProof ? 'Accept Proof' : 'Mark Completed',
                'module' => 'Sanction Records',
                'description' => ($requiresProof
                        ? 'Accepted proof of completion and marked'
                        : 'Marked')
                    . ' sanction record #' . $studentSanctionRecord->record_id . ' as completed.',
            ]);
        });

        return back()->with('success', $requiresProof
            ? 'Proof accepted and sanction marked as completed.'
            : 'Sanction marked as completed.');
    }

    public function rejectProof(Request $request, StudentSanctionRecord $studentSanctionRecord): RedirectResponse
    {
        if (! $studentSanctionRecord->is_open) {
            return back()->withErrors([
                'sanction_record' => 'Only open sanctions with a submitted proof can be rejected.',
            ]);
        }

        if ($studentSanctionRecord->proof_path === null || $studentSanctionRecord->proof_path === '') {
            return back()->withErrors([
                'sanction_record' => 'This sanction has no submitted proof of completion to reject.',
            ]);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $adminId = Auth::guard('admin')->id();

        DB::transaction(function () use ($studentSanctionRecord, $adminId, $validated): void {
            // Rejecting a proof keeps the sanction assigned/open; it returns to
            // In Progress (if it was In Progress/Overdue) so the student can
            // resubmit. If it was still Pending (never assigned), keep Pending.
            $revertTo = strcasecmp((string) $studentSanctionRecord->status, StudentSanctionRecord::STATUS_PENDING) === 0
                ? StudentSanctionRecord::STATUS_PENDING
                : StudentSanctionRecord::STATUS_IN_PROGRESS;

            // Clear the "current proof" pointers so BOTH the admin and student
            // views stop treating the old (now rejected) file as pending review.
            // The rejected file's metadata + review outcome are preserved in the
            // sanction_proofs_tbl history rows, so nothing is lost. Clearing
            // proof_path also makes has_pending_proof() false again, which is
            // what lets the student resubmit a new proof from the student side
            // and lets the admin side show the record as awaiting a new proof.
            $studentSanctionRecord->update([
                'status' => $revertTo,
                'proof_path' => null,
                'proof_access_key' => null,
                'proof_original_name' => null,
                'proof_submitted_at' => null,
                'proof_notes' => null,
                'completion_reviewed_by_admin_id' => $adminId,
                'completion_reviewed_at' => now(),
                'completion_remarks' => trim($validated['reason']),
            ]);

            // Mark the latest submitted proof as rejected in history.
            $this->markLatestProofReviewed($studentSanctionRecord, $adminId, 'rejected', trim($validated['reason']));

            try {
                $recordStudent = $studentSanctionRecord->resolveStudent();
                app(\App\Services\StudentNotificationService::class)->create(
                    studentNumber: (string) ($recordStudent?->student_number ?? $studentSanctionRecord->student_number ?? ''),
                    type: 'sanction',
                    title: 'Proof of Completion Rejected',
                    message: 'Your proof of completion was not accepted. Reason: ' . trim($validated['reason']) . '. You may submit a new proof for verification.',
                    targetType: 'sanction_request',
                    targetId: (int) $studentSanctionRecord->record_id,
                    userId: $recordStudent ? (int) $recordStudent->user_id : null,
                );
            } catch (\Throwable $e) {
                // Notification must never break the rejection.
            }

            AuditLog::create([
                'actor_type' => 'admin',
                'actor_id' => $adminId,
                'action' => 'Reject Proof',
                'module' => 'Sanction Records',
                'description' => 'Rejected proof of completion for sanction record #' . $studentSanctionRecord->record_id . '. Reason: ' . trim($validated['reason']) . '.',
            ]);
        });

        return back()->with('success', 'Proof rejected. The student was notified and may resubmit.');
    }

    /**
     * Reopen a completed sanction.
     *
     * A reason is REQUIRED and is validated server-side, so the rule holds even
     * if the request is submitted without the modal. The reason is stored on the
     * record (reopen_reason/reopened_at) and mirrored into the audit log, and the
     * affected student is notified.
     */
    public function revertRecordToPending(Request $request, StudentSanctionRecord $studentSanctionRecord): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => 'required|string|min:3|max:1000',
        ], [
            'reason.required' => 'Please provide a reason for reopening this sanction.',
            'reason.min' => 'Please provide a reason for reopening this sanction.',
        ]);

        if (strcasecmp((string) $studentSanctionRecord->status, 'Completed') !== 0) {
            return back()->withErrors([
                'sanction_record' => 'Only completed sanctions can be reopened.',
            ]);
        }

        $reason = trim($validated['reason']);
        $adminId = Auth::guard('admin')->id();
        $mergedIntoActiveObligation = false;

        DB::transaction(function () use (
            $studentSanctionRecord,
            $adminId,
            $reason,
            &$mergedIntoActiveObligation
        ): void {
            // Reverting a completed sanction reopens it as In Progress (it was
            // already assigned). The proof history rows are retained.
            $reopen = [
                'status' => StudentSanctionRecord::STATUS_IN_PROGRESS,
                'date_completed' => null,
                'completion_reviewed_by_admin_id' => null,
                'completion_reviewed_at' => null,
                'completion_remarks' => null,
                'proof_path' => null,
                'proof_access_key' => null,
                'proof_original_name' => null,
                'proof_submitted_at' => null,
                'proof_notes' => null,
            ];

            // Persist the reason on the record where those columns exist.
            foreach (['reopen_reason', 'reopened_at', 'reopened_by_admin_id'] as $column) {
                if (! \Illuminate\Support\Facades\Schema::hasColumn('student_sanction_records_tbl', $column)) {
                    continue;
                }

                $reopen[$column] = match ($column) {
                    'reopen_reason' => $reason,
                    'reopened_at' => now(),
                    default => $adminId,
                };
            }

            $policy = app(ProhibitedClothingServiceBalanceService::class);
            $mergedIntoActiveObligation = $policy->reopenRecord($studentSanctionRecord, (int) $adminId);

            if ($mergedIntoActiveObligation) {
                $mergedRecordUpdates = array_intersect_key($reopen, array_flip([
                    'reopen_reason',
                    'reopened_at',
                    'reopened_by_admin_id',
                ]));
                $mergedRecordUpdates['status'] = StudentSanctionRecord::STATUS_MERGED;
                $studentSanctionRecord->update($mergedRecordUpdates);
            } else {
                $studentSanctionRecord->update($reopen);
            }

            $notificationRecord = $studentSanctionRecord;
            $recordStudent = $studentSanctionRecord->resolveStudent();
            if ($mergedIntoActiveObligation) {
                $userId = (int) ($recordStudent?->user_id ?? 0);
                $activeObligation = $policy->openObligation($userId);
                if ($activeObligation?->record_id) {
                    $notificationRecord = StudentSanctionRecord::query()
                        ->find((int) $activeObligation->record_id) ?? $studentSanctionRecord;
                }
            }

            try {
                app(\App\Services\StudentNotificationService::class)->create(
                    studentNumber: (string) ($recordStudent?->student_number ?? $studentSanctionRecord->student_number ?? ''),
                    type: 'sanction',
                    title: 'Sanction Reopened',
                    message: ($mergedIntoActiveObligation
                        ? 'A previously completed service obligation was restored and added to your active outstanding balance. '
                        : 'Your completed sanction was reopened by the administration. ')
                        . 'Reason: '
                        . $reason
                        . '. You may submit a new proof of completion for verification.',
                    targetType: 'sanction_request',
                    targetId: (int) $notificationRecord->record_id,
                    userId: $recordStudent ? (int) $recordStudent->user_id : null,
                );
            } catch (\Throwable $e) {
                // Notification must never break the revert.
            }

            AuditLog::create([
                'actor_type' => 'admin',
                'actor_id' => $adminId,
                'action' => 'Revert',
                'module' => 'Sanction Records',
                'description' => ($mergedIntoActiveObligation
                    ? 'Restored and merged completed sanction record #'
                    : 'Reopened sanction record #')
                    . $studentSanctionRecord->record_id
                    . ($mergedIntoActiveObligation
                        ? ' into the active outstanding obligation. Reason: '
                        : ' as in progress. Reason: ')
                    . $reason . '.',
            ]);
        });

        return back()->with('success', $mergedIntoActiveObligation
            ? 'The completed service obligation was restored and merged into the active outstanding balance.'
            : 'Completed sanction reopened and set back to in progress.');
    }

    /**
     * Correct the designated office and/or starting date of a Community
     * Service / Campus Service assignment before completion. Authorized to
     * administrators only (nested inside the admin route group). The change is
     * recorded in the existing audit log. Students can never call this.
     */
    public function updateServiceAssignment(Request $request, StudentSanctionRecord $studentSanctionRecord): RedirectResponse
    {
        $studentSanctionRecord->loadMissing('assignedSanction');

        if (! $studentSanctionRecord->is_service_sanction) {
            return back()->withErrors([
                'sanction_record' => 'Only Community Service or Campus Service assignments have a designated office and starting date.',
            ]);
        }

        if (! $studentSanctionRecord->is_open) {
            return back()->withErrors([
                'sanction_record' => 'A completed sanction assignment can no longer be edited.',
            ]);
        }

        $validated = $request->validate([
            'designated_office' => ['required', 'string', 'max:255'],
            'starting_date' => ['required', 'date'],
        ]);

        $adminId = Auth::guard('admin')->id();
        $newOffice = trim((string) $validated['designated_office']);
        $newStart = Carbon::parse($validated['starting_date'])->startOfDay();

        $oldOffice = (string) $studentSanctionRecord->designated_office;
        $oldStart = optional($studentSanctionRecord->starting_date)->toDateString();

        DB::transaction(function () use ($studentSanctionRecord, $adminId, $newOffice, $newStart, $oldOffice, $oldStart): void {
            $studentSanctionRecord->update([
                'designated_office' => $newOffice,
                'starting_date' => $newStart,
            ]);

            try {
                $recordStudent = $studentSanctionRecord->resolveStudent();
                app(\App\Services\StudentNotificationService::class)->create(
                    studentNumber: (string) ($recordStudent?->student_number ?? $studentSanctionRecord->student_number ?? ''),
                    type: 'sanction',
                    title: 'Service Assignment Updated',
                    message: 'Your Community/Campus Service assignment was updated. Designated office: ' . $newOffice . '. Starting date: ' . $newStart->format('M d, Y') . '.',
                    targetType: 'sanction_request',
                    targetId: (int) $studentSanctionRecord->record_id,
                    userId: $recordStudent ? (int) $recordStudent->user_id : null,
                );
            } catch (\Throwable $e) {
                // Notification must never break the update.
            }

            AuditLog::create([
                'actor_type' => 'admin',
                'actor_id' => $adminId,
                'action' => 'Update Service Assignment',
                'module' => 'Sanction Records',
                'description' => 'Updated service assignment for sanction record #' . $studentSanctionRecord->record_id
                    . ': office "' . $oldOffice . '" -> "' . $newOffice . '"'
                    . ', starting date ' . ($oldStart ?: 'none') . ' -> ' . $newStart->toDateString() . '.',
            ]);
        });

        return back()->with('success', 'Service assignment updated.');
    }

    /**
     * Whether a sanction description text is a Community Service or Campus
     * Service sanction (the only types that carry a designated office and a
     * starting date).
     */
private function isServiceSanctionText(string $sanction): bool
{
    $text = strtolower(trim($sanction));

    return str_contains($text, 'community service')
        || str_contains($text, 'campus service')
        || str_contains($text, 'student-assistance service')
        || str_contains($text, 'student assistance service');
}

    /**
     * Resolve the DisciplinarySanction that approveRequest() will assign for a
     * student's violation type, matching the same offense-level fallback used
     * when the record is actually created.
     */
    private function resolveAssignedSanction(?User $student, int $violationTypeId): ?DisciplinarySanction
    {
        $studentId = (int) ($student?->user_id ?? 0);

        $policy = app(ProhibitedClothingServiceBalanceService::class);
        $violationType = ViolationType::query()->find($violationTypeId);
        if ($studentId > 0 && $policy->appliesToType($violationType)) {
            return $policy->configuredSanction(
                $violationTypeId,
                $policy->effectiveOffenseNumber($studentId, $violationTypeId)
            );
        }

        $offenseLevel = $studentId > 0
            ? app(\App\Services\OffenseNumberService::class)->currentOffenseLevel(
                $studentId,
                $violationTypeId
            )
            : '';

        return DisciplinarySanction::where('violation_type_id', $violationTypeId)
            ->where('offense_level', $offenseLevel)
            ->first()
            ?? DisciplinarySanction::where('violation_type_id', $violationTypeId)
                ->orderBy('disciplinary_sanction_id')
                ->first();
    }

    /**
     * The newest effective violation of one type for the student, using
     * `user_id` first and the student number as a legacy fallback.
     */
    private function latestViolationFor(?User $student, int $violationTypeId): ?Violation
    {
        if (! $student) {
            return null;
        }

        $violation = Violation::query()
            ->with('violationType')
            ->where('user_id', (int) $student->user_id)
            ->where('violation_type_id', $violationTypeId)
            ->effective()
            ->latest('violation_date')
            ->orderByDesc('violation_id')
            ->first();

        // Legacy rows only carry a student number.
        if (! $violation && $student->student_number) {
            $violation = Violation::query()
                ->with('violationType')
                ->whereNull('user_id')
                ->where('student_number', $student->student_number)
                ->where('violation_type_id', $violationTypeId)
                ->effective()
                ->latest('violation_date')
                ->orderByDesc('violation_id')
                ->first();
        }

        return $violation;
    }

    /**
     * Derive a completion deadline from a sanction description when it states
     * a calendar duration, such as "one month suspension" or "two weeks
     * community service". Returns null for sanctions without a date-like
     * duration, leaving the administrator's field optional.
     */
    private function deadlineFromSanctionText(?string $sanctionText, Carbon $start): ?Carbon
    {
        $text = strtolower(trim((string) $sanctionText));
        if ($text === '') {
            return null;
        }

        $numberWords = [
            'a' => 1,
            'an' => 1,
            'one' => 1,
            'two' => 2,
            'three' => 3,
            'four' => 4,
            'five' => 5,
            'six' => 6,
            'seven' => 7,
            'eight' => 8,
            'nine' => 9,
            'ten' => 10,
            'eleven' => 11,
            'twelve' => 12,
        ];

        if (! preg_match('/\b(\d+|a|an|one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve)\s+(day|week|month|year)s?\b/i', $text, $matches)) {
            return null;
        }

        $amount = is_numeric($matches[1])
            ? (int) $matches[1]
            : ($numberWords[strtolower($matches[1])] ?? null);

        if ($amount === null || $amount < 1 || $amount > 3650) {
            return null;
        }

        $unit = strtolower($matches[2]);
        $deadline = $start->copy()->startOfDay();

        return match ($unit) {
            'day' => $deadline->addDays($amount)->endOfDay(),
            'week' => $deadline->addWeeks($amount)->endOfDay(),
            'month' => $deadline->addMonths($amount)->endOfDay(),
            'year' => $deadline->addYears($amount)->endOfDay(),
            default => null,
        };
    }

    /**
     * Mark the latest submitted (unreviewed) proof of a sanction record as
     * accepted or rejected, preserving the full proof history.
     */
    private function markLatestProofReviewed(
        StudentSanctionRecord $record,
        int $adminId,
        string $decision,
        ?string $remarks
    ): void {
        $proof = SanctionProof::where('record_id', $record->record_id)
            ->where('status', SanctionProof::STATUS_SUBMITTED)
            ->latest('submitted_at')
            ->latest('proof_id')
            ->first();

        if (! $proof) {
            return;
        }

        $proof->update([
            'status' => $decision === 'accepted'
                ? SanctionProof::STATUS_ACCEPTED
                : SanctionProof::STATUS_REJECTED,
            'reviewed_by_admin_id' => $adminId,
            'reviewed_at' => now(),
            'review_remarks' => $remarks,
        ]);
    }

    /**
     * Serve the current proof-of-completion file from private storage.
     *
     * @return \Symfony\Component\HttpFoundation\StreamedResponse
     */
    public function downloadProof(StudentSanctionRecord $studentSanctionRecord, Request $request)
    {
        if ($studentSanctionRecord->proof_path === null || $studentSanctionRecord->proof_path === '') {
            return \App\Services\PrivateFileResponder::stream(
                'proof',
                null,
                $studentSanctionRecord->proof_original_name,
                ['record_id' => $studentSanctionRecord->record_id]
            );
        }

        // Audit the access (admin reviewing a proof of completion).
        try {
            app(\App\Services\EvidenceSecurityService::class)->logEvent(
                \App\Models\EvidenceSecurityEvent::PROOF_VIEWED,
                $studentSanctionRecord->violation_id,
                null,
                'info',
                $request,
                ['record_id' => $studentSanctionRecord->record_id],
                'admin',
                (int) Auth::guard('admin')->id(),
            );
        } catch (\Throwable $e) {
            // Logging must never break the proof view.
        }

        return \App\Services\PrivateFileResponder::stream(
            'proof',
            $studentSanctionRecord->proof_path,
            $studentSanctionRecord->proof_original_name,
            ['record_id' => $studentSanctionRecord->record_id]
        );
    }
}
