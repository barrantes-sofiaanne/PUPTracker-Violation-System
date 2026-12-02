<?php

namespace App\Http\Controllers\Security;

use App\Http\Controllers\Controller;
use App\Models\EvidenceSecurityEvent;
use App\Models\Program;
use App\Models\ViolationCategory;
use App\Models\ViolationType;
use App\Models\Year;
use App\Services\EvidenceSecurityService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Models\User;
use App\Models\Violation;
use App\Models\ViolationEvidence;

class StudentViolationController extends Controller
{
    /**
     * Identity-free recording helpers (evidence pipeline, report content, PDF
     * rendering, offense-level/type lookups) shared with the OSS Staff module.
     *
     * The actor is NOT read from this service: the Security module always
     * supplies 'security' + the security account id itself, so the shared code
     * can never mislabel an OSS Staff actor as Security (or the reverse).
     */
    public function __construct(private readonly \App\Services\ViolationRecordingService $recording)
    {
    }

    /**
     * Resolve the configured evidence storage disk (S3-ready on Railway).
     *
     * Delegates to the central resolver so this controller cannot diverge from
     * the disk used for uploads and from the one used to serve files back.
     */
    private function evidenceDisk(): \Illuminate\Filesystem\FilesystemAdapter
    {
        /** @var \Illuminate\Filesystem\FilesystemAdapter $disk */
        $disk = \App\Support\Storage\EvidenceDisk::disk();

        return $disk;
    }

    /**
     * Display the Violations page.
     *
     * The page carries two tabs: "Student Record" (the listing below) and
     * "Submitted Violations" (the officer's own submission tracker). The
     * tracker used to be a standalone page with its own sidebar entry; its
     * content now lives inside the tab, so this single action supplies both
     * datasets and `?tab=submitted` selects the tracker tab.
     */
    public function index(Request $request)
    {
        return view('security.violations.students', $this->buildViolationsPagePayload(
            $request,
            $request->input('tab') === 'submitted' ? 'submitted' : 'students'
        ));
    }

    /**
     * Legacy entry point for the former standalone Submitted Violations page.
     *
     * That page was removed, so this renders the combined Violations page with
     * the "Submitted Violations" tab selected. Keeping the route means existing
     * notification deep links and bookmarks still land on the right tab.
     */
    public function submitted(Request $request)
    {
        return view('security.violations.students', $this->buildViolationsPagePayload($request, 'submitted'));
    }

    /**
     * Build every dataset the combined Violations page needs: the Student
     * Record listing plus the Submitted Violations tracker.
     */
    private function buildViolationsPagePayload(Request $request, string $activeTab): array
    {
        $search = trim((string) $request->input('search', ''));
        $programId = $request->input('program_id');
        $yearId = $request->input('year_id');

        $students = User::whereHas('violations', function ($query) {
                $this->applyRecorderScope($query);
            })
            ->when($search !== '', function (Builder $query) use ($search) {
                $query->where(function (Builder $inner) use ($search) {
                    $inner->where('student_number', 'like', "%{$search}%")
                        ->orWhere('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%");
                });
            })
            ->when(!empty($programId), function (Builder $query) use ($programId) {
                $query->whereHas('studentInfo', function (Builder $infoQuery) use ($programId) {
                    $infoQuery->where('program_id', $programId);
                });
            })
            ->when(!empty($yearId), function (Builder $query) use ($yearId) {
                $query->whereHas('studentInfo', function (Builder $infoQuery) use ($yearId) {
                    $infoQuery->where('year_id', $yearId);
                });
            })
            ->with(['violations' => function ($query) {
                $this->applyRecorderScope($query);
                $query->latest('violation_date')->take(5);
            }])
            ->with([
                'studentInfo.program',
                'studentInfo.year',
            ])
            ->withCount([
                'violations as violations_count' => function ($query) {
                    $this->applyRecorderScope($query);
                },
            ])
            ->orderByDesc('violations_count')
            ->paginate(15)
            ->withQueryString();

        $categories = ViolationCategory::orderBy('category_name')->get();
        $programs = Program::orderBy('program_name')->get(['program_id', 'program_name']);
        $years = Year::orderBy('year')->get(['year_id', 'year']);

        // ---- Submitted Violations tab: the officer's own submissions -------
        $status = (string) $request->input('status', '');
        $status = in_array($status, ['pending', 'confirmed', 'denied', 'rejected'], true) ? $status : '';

       $violations = Violation::with([
    'student.studentInfo.program',
    'student.studentInfo.year',
    'student.studentInfo.section',
    'violationType.violationCategory',
    'evidence',
    'resubmissions',
])
            ->where(function ($query) {
                // Submitted Violations is the officer's tracker for Pending,
                // Confirmed AND Rejected submissions, so denied rows are shown.
                $this->applyRecorderScope($query, true);
            })
            ->when($status !== '', function ($query) use ($status) {
                $statusValue = $status === 'rejected' ? 'denied' : $status;
                $query->where('status', $statusValue);
            })
            ->when($request->filled('submitted_search'), function ($query) use ($request) {
                // The tracker has its own search parameter: it shares a page with
                // the Student Record listing, whose `search` param must not leak
                // into these results (or the other way round).
                $search = '%' . trim((string) $request->input('submitted_search')) . '%';
                $query->where(function ($q) use ($search) {
                    $q->where('student_number', 'like', $search)
                        ->orWhereHas('student', fn ($s) => $s->where('first_name', 'like', $search)->orWhere('last_name', 'like', $search))
                        ->orWhereHas('violationType', fn ($v) => $v->where('violation_type', 'like', $search));
                });
            })
            ->latest('violation_date')
            ->paginate(15, ['*'], 'submitted_page')
            ->withQueryString();

        $counts = [
            'pending' => Violation::where('status', Violation::STATUS_PENDING)
                ->where(fn ($q) => $this->applyRecorderScope($q, true))->count(),
            'confirmed' => Violation::where('status', Violation::STATUS_CONFIRMED)
                ->where(fn ($q) => $this->applyRecorderScope($q, true))->count(),
            'denied' => Violation::where('status', Violation::STATUS_DENIED)
                ->where(fn ($q) => $this->applyRecorderScope($q, true))->count(),
        ];

        // When arriving from a notification deep link, highlight the referenced
        // violation row (only if it is on the currently loaded page).
        $highlightViolationId = (int) $request->integer('highlight_violation');
        if ($highlightViolationId > 0
            && ! $violations->getCollection()->contains('violation_id', $highlightViolationId)) {
            $highlightViolationId = 0;
        }

        return array_merge(
            compact(
                'students',
                'categories',
                'programs',
                'years',
                'search',
                'programId',
                'yearId',
                'violations',
                'status',
                'counts',
                'highlightViolationId'
            ),
            ['activeViolationsTab' => $activeTab]
        );
    }

    /**
     * Display violations for a specific student.
     *
     * Only violations that actually reflect on the student's official record
     * are shown here with their CURRENT administrator-reviewed status:
     *   - confirmed -> "Confirmed"
     *   - denied    -> "Rejected"
     * Pending/unreviewed recordings are intentionally NOT shown on the student
     * record until the administrator has reviewed them; the officer tracks
     * those in "Submitted Violations".
     */
    public function show(int $user_id)
    {
        // The student is identified by the INTERNAL account id
        // (users_tbl.user_id), exactly like Admin. `student_number` is optional
        // display data: it can be NULL or empty, so it is never a route key or
        // a lookup key.
        $student = User::with(['violations' => function ($query) {
                // Denied rows are included so an administrator REJECTION is
                // reflected on the record rather than silently disappearing.
                $this->applyRecorderScope($query, true);

// Show all current review states so the Security Officer can see the
// same status as the Submitted Violations tab.
//
// Pending rows are visible for status tracking but remain excluded from
// official/effective violation calculations by the Violation model.
$query->whereIn('status', [
    Violation::STATUS_PENDING,
    Violation::STATUS_CONFIRMED,
    Violation::STATUS_DENIED,
]);

                $query->latest('violation_date');
            }, 'violations.violationType.violationCategory'])
            ->findOrFail($user_id);

        $violations = $student->violations;

        // A violation may be highlighted when arriving from a notification deep
        // link.
        $highlightViolationId = (int) request()->integer('highlight_violation');
        if ($highlightViolationId > 0 && $violations->doesntContain('violation_id', $highlightViolationId)) {
            $highlightViolationId = 0;
        }

        $violationStats = $this->getViolationStats($student);

        return view('security.violations.show', compact('student', 'violations', 'violationStats', 'highlightViolationId'));
    }

    /**
     * Search for students
     */
    public function search(Request $request)
    {
        $query = (string) $request->input('search', $request->input('q', ''));

        if (strlen($query) < 2) {
            return response()->json([]);
        }

        $students = User::where(function ($inner) use ($query) {
                // Grouped so a search that matches nothing cannot fall through
                // to "every student", and a student with no student number is
                // still findable by name.
                $term = "%{$query}%";
                $inner->where('student_number', 'like', $term)
                    ->orWhere('first_name', 'like', $term)
                    ->orWhere('last_name', 'like', $term);
            })
            ->with([
                'violations',
                'studentInfo.program',
                'studentInfo.year',
                'studentInfo.section',
                'studentInfo.studentStatus',
            ])
            ->withCount('violations')
            ->limit(10)
            ->get();

        return response()->json($students->map(function (User $student) {
            return [
                // Internal account id — the identifier the wizard submits and
                // the server resolves. A student number may be NULL.
                'id' => $student->user_id,
                'user_id' => $student->user_id,
                'student_number' => $student->student_number,
                'first_name' => $student->first_name,
                'middle_name' => $student->middle_name,
                'last_name' => $student->last_name,
                'name_suffix' => $student->name_suffix,
                // Display-only label. Name fields and the student number are
                // both optional, so neither may produce a broken label.
                'display_name' => $student->formal_name,
                'text' => trim(
                    ($student->student_number ? $student->student_number . ' - ' : '')
                    . ($student->formal_name !== '' ? $student->formal_name : 'Name unavailable')
                ),
                'violations_count' => $student->violations_count,
                // PUPTracker ACCOUNT status — the client warns before recording
                // a violation for an inactive student. The server independently
                // re-checks the rule in StoreViolationRequest.
                'account_active' => $student->isActiveAccount(),
                'program' => [
                    'program_name' => optional($student->studentInfo?->program)->program_name,
                ],
                'year' => [
                    'year_name' => optional($student->studentInfo?->year)->year,
                ],
                'section' => [
                    'section_name' => optional($student->studentInfo?->section)->section_name,
                ],
                'student_status' => [
                    'status_name' => optional($student->studentInfo?->studentStatus)->status_name,
                ],
            ];
        }));
    }

    public function getViolationTypes(Request $request): JsonResponse
    {
        return response()->json(
            $this->recording->violationTypesForCategory($request->integer('category_id') ?: null)
        );
    }

    public function previewViolation(Request $request): JsonResponse
    {
        // Identify the student by the internal account id, like Admin and OSS
        // Staff. `student_number` is not required: a valid student account may
        // legitimately have none.
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users_tbl,user_id'],
            'violation_type_id' => ['required', 'integer'],
        ]);

        $preview = $this->recording->previewViolationData(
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

    public function store(\App\Http\Requests\StoreViolationRequest $request): JsonResponse
    {
        $validated = $request->validated();

        // Resolve the student from the INTERNAL account id (user_id), exactly
        // like the Admin and OSS Staff flows. A student number is optional at
        // the schema level (a student account can exist without one), so it
        // must never be the lookup key or a required field.
        $student = User::findOrFail((int) $validated['user_id']);

        $violationType = ViolationType::findOrFail($validated['violation_type_id']);

        DB::beginTransaction();

        try {
            // Serialize simultaneous recordings for the same student so two
            // requests cannot derive the same offense position.
            app(\App\Services\OffenseNumberService::class)->lockStudent((int) $student->user_id);

            $exists = Violation::where('user_id', $student->user_id)
                ->where(function ($query) use ($violationType) {
                    $query->where(
    'violation_type_id',
    $violationType->violation_type_id
);
                })
                ->whereDate('violation_date', Carbon::parse($validated['violation_date'])->toDateString())
                // A denied violation should not block re-recording the same real
                // incident; pending + confirmed still block a same-day duplicate.
                ->notDenied()
                ->exists();

            if ($exists) {
                DB::rollBack();

                return response()->json([
                    'message' => 'A violation of this type has already been recorded for this student today.',
                ], 422);
            }

            $security = Auth::guard('security')->user();
            $securityLabel = $this->buildSecurityAccountName($security);
            $securityId = $security?->id;

            $violationData = [
                'user_id' => $student->user_id,
                // Preserve the student number when one exists; never generate
                // or mutate one for a student who does not have it.
                'student_number' => $student->student_number,
'violation_type_id' => $violationType->violation_type_id,
'violation_date' => $validated['violation_date'],
'description' => trim($validated['description']),

'identity_verified' => true,
'identity_verified_at' => now(),
'identity_verified_by_type' => 'security',
'identity_verified_by_id' => $securityId,
                // recorder_id references admins.id; security accounts are in a different table.
'recorder_type' => 'security',
'recorder_id' => null,
'recorder_name' => $securityLabel,
                // Security-recorded violations are sent to the admin for
                // confirmation before they count toward the student's record.
                'status' => Violation::STATUS_PENDING,
            ];

            // Persist the exact recording security account so notifications about
            // this violation can be addressed to the right officer.
            if ($securityId !== null && \Illuminate\Support\Facades\Schema::hasColumn('violation_tbl', 'recorded_by_security_id')) {
                $violationData['recorded_by_security_id'] = $securityId;
            }

            $violation = Violation::create($violationData);

            // Store supporting evidence privately (never public) and keep the
            // DB rows in the same transaction so a storage failure rolls back.
            $captureSessionId = $request->input('capture_session_id')
                ? (string) $request->input('capture_session_id')
                : null;
            $this->storeEvidence($violation, $request, $security, $securityId, $captureSessionId);

            DB::commit();

            // Notify the admin so they can confirm or deny the recorded
            // violation (target-aware). The student is notified after the
            // admin decision, not on the initial record.
            try {
                $student = $violation->student;
                $studentName = $student
                    ? trim(($student->first_name ?? '') . ' ' . ($student->last_name ?? ''))
                    : '';
                $studentName = $studentName !== '' ? $studentName : 'a student';
                $studentNumber = (string) ($student->student_number ?? '');
                $studentLabel = $studentNumber !== ''
                    ? $studentName . ' (' . $studentNumber . ')'
                    : $studentName;

                app(\App\Services\AdminNotificationService::class)->create(
                    type: 'violation_confirmation',
                    title: 'Violation Awaiting Confirmation',
                    message: 'Security recorded a violation for ' . $studentLabel . ': ' . $violationType->violation_type . '. Confirm or deny this violation.',
                    targetType: 'violation',
                    targetId: (int) $violation->violation_id,
                );
            } catch (\Throwable $e) {
                // Notification must never break the violation recording.
            }

            return response()->json([
                'success' => true,
                'message' => 'Violation recorded successfully. It has been sent to the administrator for confirmation.',
                'data' => $violation,
            ]);
        } catch (\Throwable $exception) {
            DB::rollBack();

            // Log technical detail server-side only; never leak to the client.
            Log::error('Security violation store failed', [
                'user_id' => $request->input('user_id'),
                'student_number' => $request->input('student_number'),
                'error' => $exception->getMessage(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);

return \App\Support\Responses::unexpectedError();
        }
    }

    /**
     * Resubmit a previously REJECTED (denied) violation with corrections.
     *
     * Only the recording security officer may resubmit, and only while the
     * original row is still denied. A resubmission creates a NEW pending
     * violation for the same student + violation type with the corrected
     * details and any new evidence. The original denied row is preserved for
     * audit. Same-day resubmission after rejection is allowed (the denied row
     * does not count as an effective violation).
     */

public function resubmitViolation(Request $request, int $violationId)
{
    $security = Auth::guard('security')->user();

    if (! $security) {
        return response()->json(['message' => 'Unauthenticated.'], 401);
    }

    $original = Violation::query()->find($violationId);

    if (! $original) {
        return back()->withErrors([
            'violation' => 'Violation not found.'
        ]);
    }

    if (strtolower((string) $original->status) !== Violation::STATUS_DENIED) {
        return back()->withErrors([
            'violation' => 'Only a rejected violation can be resubmitted.'
        ]);
    }

    if (! $this->recorderMatches($original, $security)) {
        abort(403);
    }

    $validated = $request->validate([
        'violation_date' => ['required', 'date'],
        'description' => ['required', 'string', 'max:1000'],
        'evidence' => ['nullable', 'array', 'max:5'],
        'evidence.*' => ['file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
    ]);

    $violationType = $original->resolvedViolationType();

    DB::beginTransaction();

    try {
        // Lock this student's violation operations.
        app(\App\Services\OffenseNumberService::class)
            ->lockStudent((int) $original->user_id);

        // Refresh after acquiring the lock to prevent duplicate requests.
        $original->refresh();

        if (strtolower((string) $original->status) !== Violation::STATUS_DENIED) {
            DB::rollBack();

            return back()->withErrors([
                'violation' => 'This violation has already been resubmitted or reviewed.'
            ]);
        }

        // Preserve the previous rejection remarks and review history.
        // Only update the corrected information and status.
        $original->update([
            'violation_type_id' => $violationType?->violation_type_id,
            'violation_date' => $validated['violation_date'],
            'description' => trim($validated['description']),
            'status' => Violation::STATUS_PENDING,
        ]);

        // IMPORTANT: Use the original violation record.
        // Do not create a new violation.
        $violation = $original;

        $securityId = (int) $security->id;

        $captureSessionId = $request->input('capture_session_id')
            ? (string) $request->input('capture_session_id')
            : null;

        // Save any newly uploaded evidence to the existing violation.
        $this->storeEvidence(
            $violation,
            $request,
            $security,
            $securityId,
            $captureSessionId
        );

        DB::commit();

        // Notify Admin that the existing violation was corrected.
        try {
            $student = $original->student;

            $studentName = trim(
                ($student?->first_name ?? '') . ' ' .
                ($student?->last_name ?? '')
            );

            $studentName = $studentName !== ''
                ? $studentName
                : 'a student';

            $studentNumber = (string) ($original->student_number ?? '');

            $studentLabel = $studentNumber !== ''
                ? $studentName . ' (' . $studentNumber . ')'
                : $studentName;

            $typeLabel = $violationType?->violation_type
                ?? 'the recorded violation';

            app(\App\Services\AdminNotificationService::class)->create(
                type: 'violation_confirmation',
                title: 'Violation Resubmitted for Confirmation',
                message: 'Security resubmitted a corrected violation for '
                    . $studentLabel . ': ' . $typeLabel
                    . '. Please review the corrected submission.',
                targetType: 'violation',
                targetId: (int) $violation->violation_id,
            );

        } catch (\Throwable $e) {
            Log::warning('Security resubmission notification failed', [
                'violation_id' => $violation->violation_id,
                'error' => $e->getMessage(),
            ]);
        }

        return back()->with(
            'success',
            'Violation corrected successfully and sent to the administrator for review.'
        );

    } catch (\Throwable $exception) {

        DB::rollBack();

        Log::error('Security violation resubmit failed', [
            'violation_id' => $violationId,
            'student_number' => $original?->student_number,
            'error' => $exception->getMessage(),
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
        ]);

        return back()->withErrors([
            'violation' => 'Unable to resubmit the violation. Please try again later.'
        ]);
    }
}


    /**
     * Store uploaded evidence for a violation privately and record audit/security
     * events. Runs inside the caller's DB transaction.
     *
     * The implementation is the SHARED, identity-free one, called with the
     * Security actor explicitly ('security' + the security account id) so this
     * module's audit identity is unchanged.
     */
    private function storeEvidence(Violation $violation, Request $request, $security, ?int $securityId, ?string $captureSessionId = null): void
    {
        $this->recording->storeEvidence($violation, $request, 'security', $securityId, $captureSessionId);
    }

    public function report(Request $request)
    {
        $report = $this->buildReportPayload($request);

        // A PDF download is requested explicitly (?format=pdf). Without it the
        // existing printable HTML report is returned, unchanged.
        if (strtolower((string) $request->input('format', '')) === 'pdf') {
            return $this->recording->reportPdf(
                $report,
                'security.violations.report',
                'security.violations.students',
                'Security'
            );
        }

        return view('security.violations.report', $report);
    }

    /**
     * Assemble the report data. This is the SINGLE source of the report's
     * content, ordering and filters — shared by the HTML view and the PDF
     * export so the two can never diverge.
     *
     * @return array<string, mixed>
     */
    private function buildReportPayload(Request $request): array
    {
        $period = (string) $request->input('period', 'last7');
        $period = in_array($period, ['today', 'last7', 'last30', 'all', 'custom'], true) ? $period : 'last7';

        $dateFrom = $request->input('date_from');
        $dateTo = $request->input('date_to');

        // The report range selector is the ONLY filter for this report. The
        // student-list filters (search / program / year) belong to the Student
        // Record tab and are deliberately NOT applied here.
        $reportStudents = $this->recording->buildReportStudents(
            $period,
            $dateFrom,
            $dateTo,
            function ($query) {
                // Authorization: only this officer's own recorded violations.
                $this->applyRecorderScope($query);
            }
        );

        $security = Auth::guard('security')->user();
        $reportedBy = $this->buildSecurityAccountName($security);

        $filtersApplied = match ($period) {
            'today' => 'Today (PHT)',
            'last7' => 'Last 7 Days',
            'last30' => 'Last 30 Days',
            'all' => 'All My Recorded Violations',
            'custom' => $this->recording->formatCustomDateFilter($dateFrom, $dateTo),
            default => 'Last 7 Days',
        };

        return [
            'reportStudents' => $reportStudents,
            'generatedAt' => $this->recording->phtNow(),
            'filtersApplied' => $filtersApplied,
            'reportedBy' => $reportedBy,
        ];
    }

    /**
     * Render the SAME report as a downloadable PDF.
     *
     * The report Blade view already declares its own `@page { size ... margin }`
     * rule and a 100%-width table with fixed column widths, so it is reused
     * verbatim as the PDF template — report content, ordering, sections and
     * filters are all preserved. Only the output format changes. Uses mPDF,
     * which the project already ships (no new dependency).
     *
     * The template must stay self-contained: mPDF resolves every remote URL
     * while writing the document, so a remote stylesheet or logo makes this
     * request hang (the page appeared to "just load") whenever the server could
     * not reach that host.
     *
     * The rendering itself is the shared, identity-free implementation.
     */
    private function reportPdf(array $report): \Symfony\Component\HttpFoundation\Response
    {
        return $this->recording->reportPdf(
            $report,
            'security.violations.report',
            'security.violations.students',
            'Security'
        );
    }

    /**
     * Get violation statistics for a student
     */
    private function getViolationStats(User $student)
    {
        $violations = Violation::where('user_id', $student->user_id)
            ->where(function ($query) {
                $this->applyRecorderScope($query);
            })
            // Only confirmed violations reflect on the official student record.
            ->where('status', Violation::STATUS_CONFIRMED)
            ->with(['violationType.violationCategory']);

        $byCategory = (clone $violations)
            ->get()
            ->groupBy(fn ($violation) => $violation->violation_category_display)
            ->map(function ($items, $categoryName) {
                return (object) [
                    'category_name' => $categoryName,
                    'total' => $items->count(),
                ];
            })
            ->values();

        $severityCounts = (clone $violations)
            ->leftJoin(
    'violation_type_tbl',
    'violation_tbl.violation_type_id',
    '=',
    'violation_type_tbl.violation_type_id'
            )
            ->selectRaw('COALESCE(violation_type_tbl.severity_level, 0) as severity_level, COUNT(*) as count')
            ->groupBy('severity_level')
            ->pluck('count', 'severity_level');

        return [
            'total' => $violations->count(),
            'major' => (int) ($severityCounts[1] ?? 0),
            'minor' => (int) ($severityCounts[2] ?? 0),
            'by_category' => $byCategory,
        ];
    }

    private function applyRecorderScope($query, bool $includeDenied = false): void
    {
        $security = Auth::guard('security')->user();
        $securityLabel = $this->buildSecurityAccountName($security);
        $legacySecurityEmailLabel = !empty($security?->email) ? 'Security: ' . $security->email : null;
        $legacySecurityIdLabel = 'Security #' . ($security?->id ?? 'Unknown');

        $query->where('recorder_type', 'security')
            ->where(function ($innerQuery) use ($securityLabel, $legacySecurityEmailLabel, $legacySecurityIdLabel) {
                $innerQuery->where('recorder_name', $securityLabel)
                    ->orWhere('recorder_name', $legacySecurityIdLabel);

                if ($legacySecurityEmailLabel !== null) {
                    $innerQuery->orWhere('recorder_name', $legacySecurityEmailLabel);
                }
            });

        // Denied violations are not real violations, so by default they are
        // excluded from the officer's record/dashboard views. The "Submitted
        // Violations" tracker opts in ($includeDenied = true) because officers
        // must see their rejected submissions there in order to resubmit them.
        if (! $includeDenied) {
            $query->notDenied();
        }
    }

    private function buildSecurityRecorderLabel($securityId, ?string $email): string
    {
        if (!empty($email)) {
            return 'Security: ' . $email;
        }

        return 'Security #' . ($securityId ?? 'Unknown');
    }

    private function buildSecurityAccountName($security): string
    {
        if (!$security) {
            return 'Security Account';
        }

$info = $security->securityInfo;

$fullName = trim(implode(' ', array_filter([
    $info?->firstname,
    $info?->middlename,
    $info?->lastname,
        ], fn ($value) => !empty($value))));

        if ($fullName !== '') {
            return $fullName;
        }

        return $security->email ?: 'Security Account';
    }

    /**
     * Accept a security/audit event reported by the browser monitoring layer
     * during the controlled evidence capture workflow.
     *
     * These are DETECTION / DETERRENCE indicators (page blur, visibility
     * change, possible screen capture, PrintScreen key, camera permission
     * denied, camera error, security notice accepted, capture abandoned). The
     * browser never reports a "confirmed screenshot" because browsers cannot
     * prove that — only indicators that require administrative review.
     */
    public function logSecurityEvent(Request $request): JsonResponse
    {
        $security = Auth::guard('security')->user();
        if (! $security) {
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
            'security',
            (int) $security->id,
            $captureSessionId,
        );

        return response()->json(['success' => true]);
    }

    /**
     * Serve a violation evidence file from private storage.
     *
     * Security officers may view evidence attached to violations they recorded.
     *
     * @return \Symfony\Component\HttpFoundation\StreamedResponse
     */
    public function downloadEvidence(ViolationEvidence $evidence)
    {
        $violation = $evidence->violation;

        if (! $violation) {
            abort(404);
        }

        // Only the recording security officer may open it.
        $security = Auth::guard('security')->user();
        if (! $security || ! $this->recorderMatches($violation, $security)) {
            abort(403);
        }

        $disk = $this->evidenceDisk();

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
            'security',
            (int) $security->id,
            request(),
        );

        return \App\Services\PrivateFileResponder::stream(
            'evidence',
            $evidence->disk_path,
            $evidence->original_name,
            ['evidence_id' => $evidence->evidence_id ?? null]
        );
    }

    /**
     * Whether the given violation was recorded by this security account.
     */
    private function recorderMatches(Violation $violation, $security): bool
    {
        $label = $this->buildSecurityAccountName($security);
        $legacyEmailLabel = !empty($security?->email) ? 'Security: ' . $security->email : null;
        $legacyIdLabel = 'Security #' . ($security?->id ?? 'Unknown');

        return (string) $violation->recorder_type === 'security'
            && in_array((string) $violation->recorder_name, array_filter([
                $label,
                $legacyEmailLabel,
                $legacyIdLabel,
            ]), true);
    }
}
