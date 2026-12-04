@extends('layouts.admin')



@section('title', 'Sanctions')



@section('content')

<div class="container-fluid">

    <div class="page-header-modern mb-3">

        <div>

            <h3 class="mb-1">Sanctions</h3>

            <p class="mb-0">Manage disciplinary sanctions and review all student sanction requests.</p>

        </div>

    </div>



    @error('sanction_request')

        <div class="alert alert-danger">{{ $message }}</div>

    @enderror

    @error('sanction_record')

        <div class="alert alert-danger">{{ $message }}</div>

    @enderror



    <div class="card shadow-sm">

        <div class="card-header bg-white">

            <ul class="nav nav-tabs" id="sanctionTabs" role="tablist">

                <li class="nav-item" role="presentation">

                    <button class="nav-link {{ (request('sanctions_tab', 'sanction-requests') === 'sanction-requests' && !request('tab')) ? 'active' : '' }}" id="sanction-request-tab" data-bs-toggle="tab" data-bs-target="#sanction-requests" type="button" role="tab">

                        <i class="bi bi-inbox me-1"></i>

                        Sanction Requests

                    </button>

                </li>

                <li class="nav-item" role="presentation">

                    <button class="nav-link {{ request('sanctions_tab') === 'student-sanctions' ? 'active' : '' }}" id="student-sanctions-tab" data-bs-toggle="tab" data-bs-target="#student-sanctions" type="button" role="tab">

                        <i class="bi bi-list-check me-1"></i>

                        Student Sanctions

                    </button>

                </li>

                <li class="nav-item" role="presentation">

                    <button class="nav-link {{ request('sanctions_tab') === 'sanction-management' ? 'active' : '' }}" id="sanction-management-tab" data-bs-toggle="tab" data-bs-target="#sanction-management" type="button" role="tab">

                        <i class="bi bi-shield-check me-1"></i>

                        Sanction Configuration

                    </button>

                </li>

            </ul>

        </div>



        <div class="card-body">

            <div class="tab-content">

                <div class="tab-pane fade {{ (request('sanctions_tab', 'sanction-requests') === 'sanction-requests' && !request('tab')) ? 'show active' : '' }}" id="sanction-requests" role="tabpanel">

                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">

                        <span class="text-muted small">

                            Showing {{ $requests->firstItem() ?? 0 }}–{{ $requests->lastItem() ?? 0 }} of {{ $requests->total() }} pending requests

                        </span>

                    </div>

                    <div class="table-responsive">

                        <table class="table table-hover align-middle">

                            <thead class="table-light">

                                <tr>

                                    <th>Student</th>

                                    <th>Violation Type</th>

                                    <th>Requested At</th>

                                    <th>Offense Level</th>

                                    <th class="text-end">Action</th>

                                </tr>

                            </thead>

                            <tbody>

                                @forelse($requests as $request)

                                    @php $requestStudent = $request->resolveStudent(); @endphp

                                    <tr>

                                        <td>

                                            <strong>{{ $requestStudent?->student_number ?? '—' }}</strong>

                                            <div class="text-muted small">

                                                {{ trim(($requestStudent?->first_name ?? '') . ' ' . ($requestStudent?->last_name ?? '')) }}

                                            </div>

                                        </td>

                                        <td>{{ optional($request->violationType)->violation_type ?? 'Unknown' }}</td>

                                        <td>{{ optional($request->request_date)->format('M d, Y h:i A') }}</td>

                                        <td>{{ $request->resolved_offense_level }}</td>

                                        <td class="text-end">

                                            <button

                                                type="button"

                                                class="admin-btn admin-btn-secondary admin-btn-sm review-sanction-request-btn"

                                                data-request-id="{{ $request->request_id }}"

                                                data-student="{{ $requestStudent?->student_number ?? ($requestStudent ? 'User ID ' . $requestStudent->user_id : '') }}"

                                                data-violation="{{ optional($request->violationType)->violation_type ?? 'Unknown' }}"

                                                data-offense="{{ $request->resolved_offense_level }}"

                                                data-sanction="{{ e($request->resolved_sanction_description) }}"

                                                data-service-sanction="{{ !empty($request->resolved_is_service_sanction) ? '1' : '0' }}"

                                                data-description="{{ e($request->resolved_violation_description) }}"

                                                data-bs-toggle="modal"

                                                data-bs-target="#sanctionRequestReviewModal">

                                                Review Request

                                            </button>

                                        </td>

                                    </tr>

                                @empty

                                    <x-admin.empty-state

                                        :colspan="5"

                                        icon="bi-inbox"

                                        title="No pending sanction requests"

                                        message="No pending sanction requests were found."

                                        :clearUrl="route('admin.sanctions.index')" />

                                @endforelse

                            </tbody>

                        </table>

                    </div>



                    @if($requests->hasPages())

                        <div class="mt-3">

                            {{ $requests->appends(request()->except('requests_page'))->links() }}

                        </div>

                    @endif

                </div>



                <div class="tab-pane fade {{ request('sanctions_tab') === 'student-sanctions' ? 'show active' : '' }}" id="student-sanctions" role="tabpanel">

                    <form method="GET" action="{{ route('admin.sanctions.index') }}" class="mb-4 admin-filter-form">

                        <input type="hidden" name="sanctions_tab" value="student-sanctions">

                        <div class="border rounded-3 p-3 bg-light-subtle">

                            <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">

                                <h6 class="mb-0 fw-semibold admin-section-title">Filter Student Sanctions</h6>

                                <small class="admin-section-subtitle">Use one or more filters to narrow records.</small>

                            </div>



                            <div class="row g-3 align-items-end">

                                <div class="col-lg-6 col-xl-4">

                                    <label class="admin-filter-label">Search</label>

                                    <input

                                        type="text"

                                        name="record_search"

                                        class="form-control"

                                        placeholder="Student #, name, or violation type"

                                        value="{{ request('record_search') }}">

                                </div>



                                <div class="col-lg-3 col-xl-3">

                                    <label class="admin-filter-label">Violation Type</label>

                                    <select name="record_violation_type" class="form-select">

                                        <option value="">All Violation Types</option>

                                        @foreach($violationTypes as $type)

                                            <option value="{{ $type->violation_type_id }}" @selected((string) request('record_violation_type') === (string) $type->violation_type_id)>

                                                {{ $type->violation_type }}

                                            </option>

                                        @endforeach

                                    </select>

                                </div>



                                <div class="col-lg-3 col-xl-2">

                                    <label class="admin-filter-label">From Date</label>

                                    <input

                                        type="date"

                                        class="form-control"

                                        name="record_from_date"

                                        value="{{ request('record_from_date') }}">

                                </div>



                                <div class="col-lg-3 col-xl-2">

                                    <label class="admin-filter-label">To Date</label>

                                    <input

                                        type="date"

                                        class="form-control"

                                        name="record_to_date"

                                        value="{{ request('record_to_date') }}">

                                </div>



                                <div class="col-lg-12 col-xl-6">

                                    <label class="admin-filter-label d-block">Status</label>

                                    <div class="d-flex gap-3 flex-wrap pt-1">

                                        <div class="form-check">

                                            <input

                                                class="form-check-input"

                                                type="checkbox"

                                                name="record_statuses[]"

                                                value="Pending"

                                                id="record_status_pending"

                                                @checked(in_array('Pending', (array) request('record_statuses', []), true))>

                                            <label class="form-check-label" for="record_status_pending">Pending</label>

                                        </div>

                                        <div class="form-check">

                                            <input

                                                class="form-check-input"

                                                type="checkbox"

                                                name="record_statuses[]"

                                                value="In Progress"

                                                id="record_status_in_progress"

                                                @checked(in_array('In Progress', (array) request('record_statuses', []), true))>

                                            <label class="form-check-label" for="record_status_in_progress">In Progress</label>

                                        </div>

                                        <div class="form-check">

                                            <input

                                                class="form-check-input"

                                                type="checkbox"

                                                name="record_statuses[]"

                                                value="Overdue"

                                                id="record_status_overdue"

                                                @checked(in_array('Overdue', (array) request('record_statuses', []), true))>

                                            <label class="form-check-label" for="record_status_overdue">Overdue</label>

                                        </div>

                                        <div class="form-check">

                                            <input

                                                class="form-check-input"

                                                type="checkbox"

                                                name="record_statuses[]"

                                                value="Completed"

                                                id="record_status_completed"

                                                @checked(in_array('Completed', (array) request('record_statuses', []), true))>

                                            <label class="form-check-label" for="record_status_completed">Completed</label>

                                        </div>

                                    </div>

                                </div>



                                <div class="col-lg-12 col-xl-6">

                                    <div class="d-flex gap-2 justify-content-xl-end">

                                        <button type="submit" class="admin-btn admin-btn-primary">

                                            <i class="bi bi-search me-1"></i>

                                            Apply Filters

                                        </button>

                                        <a href="{{ route('admin.sanctions.index', ['sanctions_tab' => 'student-sanctions']) }}" class="admin-btn admin-btn-neutral">

                                            <i class="bi bi-arrow-clockwise me-1"></i>

                                            Reset

                                        </a>

                                    </div>

                                </div>

                            </div>

                        </div>

                    </form>



                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">

                        <span class="text-muted small">

                            Showing {{ $studentSanctions->firstItem() ?? 0 }}–{{ $studentSanctions->lastItem() ?? 0 }} of {{ $studentSanctions->total() }} student sanctions

                        </span>

                    </div>

                    <div class="table-responsive">

                        <table class="table table-hover align-middle">

                            <thead class="table-light">

                                <tr>

                                    <th>Student</th>

                                    <th>Violation Type</th>

                                    <th>Sanction</th>

                                    <th>Date Assigned</th>

                                    <th>Deadline</th>

                                    <th>Status</th>

                                    <th>Proof of Completion</th>

                                    <th class="text-end">Action</th>

                                </tr>

                            </thead>

                            <tbody>

                                @forelse($studentSanctions as $record)

                                    @php $recordStudent = $record->resolveStudent(); @endphp

                                    <tr @if((int) $record->record_id === (int) request('record_id')) class="table-warning" @endif>

                                        <td>
                                            <strong>{{ $recordStudent?->student_number ?? $record->student_number ?? '—' }}</strong>
                                            <div class="text-muted small">
                                                {{ trim(($recordStudent?->first_name ?? '') . ' ' . ($recordStudent?->last_name ?? '')) }}
                                            </div>
                                        </td>
                                        <td>{{ $record->violation_type_display }}</td>

                                        <td style="max-width: 240px; white-space: normal;">

                                            {{ optional($record->assignedSanction)->disciplinary_sanction ?? 'N/A' }}

                                            @if($record->is_service_sanction)

                                                <div class="small text-muted mt-1">

                                                    <i class="bi bi-building me-1"></i>{{ $record->designated_office ?: '—' }}

                                                </div>

                                                <div class="small text-muted">

                                                    <i class="bi bi-calendar-event me-1"></i>Starts {{ optional($record->starting_date)->format('M d, Y') ?? '—' }}

                                                </div>

                                            @endif
                                            @if($record->is_prohibited_clothing_service)
                                                <div class="sanction-meta-list mt-2">
                                                    <div class="sanction-meta-item">
                                                        <span class="sanction-meta-label">Offense Level</span>
                                                        <strong class="sanction-meta-value">{{ $record->prohibited_clothing_offense_number
                                                            ? app(\App\Services\OffenseNumberService::class)->formatOffenseLevel($record->prohibited_clothing_offense_number)
                                                            : '—' }}</strong>
                                                    </div>
                                                    <div class="sanction-meta-item">
                                                        <span class="sanction-meta-label">Outstanding Hours</span>
                                                        <strong class="sanction-meta-value">{{ number_format((float) $record->outstanding_service_hours, 2) }} hrs</strong>
                                                    </div>
                                                </div>
                                            @endif

                                        </td>

                                        <td>{{ optional($record->date_assigned)->format('M d, Y') ?? '-' }}</td>

                                        <td>

                                            @php

                                                $isOpen = $record->is_open;

                                                $isOverdue = $isOpen && $record->deadline_date && $record->deadline_date->isPast();

                                                $isOverdueStatus = strcasecmp((string) $record->status, 'Overdue') === 0;

                                            @endphp

                                            @if($record->deadline_date)

                                                <span class="{{ ($isOverdue || $isOverdueStatus) ? 'text-danger fw-semibold' : '' }}">

                                                    {{ $record->deadline_date->format('M d, Y') }}

                                                </span>

                                                @if($isOverdue || $isOverdueStatus)

                                                    <span class="d-block small text-danger">Overdue</span>

                                                @endif

                                            @else

                                                <span class="text-muted">—</span>

                                            @endif

                                        </td>

                                        <td>

                                            @if(strcasecmp((string) $record->status, 'Pending') === 0)

                                                @if($record->has_pending_proof)

                                                    <x-admin.badge status="pending" label="For Review" />

                                                @else

                                                    <x-admin.badge status="pending" />

                                                @endif

                                            @elseif(strcasecmp((string) $record->status, 'In Progress') === 0)

                                                <x-admin.badge status="in progress" />

                                            @elseif(strcasecmp((string) $record->status, 'Overdue') === 0)

                                                <x-admin.badge status="overdue" />

                                            @elseif(strcasecmp((string) $record->status, 'Completed') === 0)

                                                <x-admin.badge status="completed" />

                                            @else

                                                <x-admin.badge status="gray" :label="$record->status" />

                                            @endif

                                        </td>

                                        <td style="min-width:200px;">

                                            @if(! $record->requires_proof_of_completion)

                                                {{-- Non-service sanctions take NO proof of*

                                                        completion: the student is directed to the*

                                                        Office of Student Services for a personal*

                                                        consultation. --}}

                                                @if($isOpen)

                                                    <div class="small text-muted">

                                                        <i class="bi bi-info-circle me-1"></i>Personal consultation required at the Office of Student Services.

                                                    </div>

                                                @else

                                                    <span class="text-muted small">No proof required</span>

                                                @endif

                                            @elseif($record->has_pending_proof)

                                                <div class="small text-muted mb-1">

                                                    <i class="bi bi-file-earmark-arrow-up me-1"></i>

                                                    {{ $record->proof_original_name ?: 'Proof submitted' }}

                                                </div>

                                                <div class="small text-muted mb-1">

                                                    {{ optional($record->proof_submitted_at)->format('M d, Y h:i A') }}

                                                </div>





@if($record->proof_path && filled($record->proof_access_key))

    <span class="text-muted small">

        <i class="bi bi-file-earmark-check me-1"></i>

        Proof available for review in Actions

    </span>

@endif







@elseif($record->proof_path

    && strcasecmp((string) $record->status, 'Completed') === 0

    && filled($record->proof_access_key))

    <a href="{{ route('admin.sanctions.proof.download', [

        'studentSanctionRecord' => $record->proof_access_key,

    ]) }}"

       target="_blank"

       rel="noopener noreferrer"

       class="admin-btn admin-btn-view admin-btn-sm">

        <i class="bi bi-eye me-1"></i>View Proof

    </a>



                                            @elseif($isOpen && $record->completion_remarks)

                                                <div class="small text-danger mb-1">

                                                    <i class="bi bi-x-circle me-1"></i>Previous proof rejected:

                                                    {{ $record->completion_remarks }}

                                                </div>

                                                <span class="text-muted small">Awaiting new proof</span>

                                            @else

                                                <span class="text-muted small">—</span>

                                            @endif

                                        </td>

                                        <td class="text-end">

                                            @if(! $record->requires_proof_of_completion)

                                                {{-- Non-service sanction: no proof to review — the*

                                                        administrator closes the record once the student*

                                                        has consulted the Office of Student Services. --}}

                                                @if($isOpen)

                                                    <form action="{{ route('admin.sanctions.records.complete', $record) }}" method="POST" class="d-inline">

                                                        @csrf

                                                        <button type="submit" class="admin-btn admin-btn-success admin-btn-sm" title="Mark as completed after the personal consultation">

                                                            Mark Completed

                                                        </button>

                                                    </form>

                                                @else

                                                    <button type="button"

                                                            class="admin-btn admin-btn-view admin-btn-sm reopen-sanction-btn"

                                                            data-record-id="{{ $record->record_id }}"

                                                            data-student="{{ $recordStudent?->student_number ?? ($recordStudent ? 'User ID ' . $recordStudent->user_id : '') }}">

                                                        Reopen

                                                    </button>

                                                @endif





@elseif($record->has_pending_proof && filled($record->proof_access_key))

    <button

        type="button"

        class="admin-btn admin-btn-view admin-btn-sm review-proof-btn"

        data-record-id="{{ $record->record_id }}"

        data-student="{{ $recordStudent?->student_number ?? ($recordStudent ? 'User ID ' . $recordStudent->user_id : '') }}"
        data-violation="{{ $record->violation_type_display }}"

        data-sanction="{{ optional($record->assignedSanction)->disciplinary_sanction ?? 'N/A' }}"
        data-offense-level="{{ $record->is_prohibited_clothing_service && $record->prohibited_clothing_offense_number
            ? app(\App\Services\OffenseNumberService::class)->formatOffenseLevel($record->prohibited_clothing_offense_number)
            : 'N/A' }}"
        data-outstanding-hours="{{ $record->is_prohibited_clothing_service
            ? number_format((float) $record->outstanding_service_hours, 2) . ' hours'
            : 'N/A' }}"

        data-status="{{ $record->status ?? 'N/A' }}"

        data-assigned-date="{{ optional($record->date_assigned)->format('M d, Y') ?? 'N/A' }}"

        data-deadline="{{ optional($record->deadline_date)->format('M d, Y') ?? 'N/A' }}"

        data-designated-office="{{ $record->designated_office ?: 'N/A' }}"

        data-starting-date="{{ optional($record->starting_date)->format('M d, Y') ?? 'N/A' }}"

        data-proof-notes="{{ $record->proof_notes ?? '' }}"

        data-proof-url="{{ route('admin.sanctions.proof.download', [

            'studentSanctionRecord' => $record->proof_access_key,

        ]) }}"

        data-accept-url="{{ route('admin.sanctions.records.complete', $record) }}"

        data-reject-url="{{ route('admin.sanctions.records.reject-proof', [

            'studentSanctionRecord' => $record->record_id,

        ]) }}"

        data-bs-toggle="modal"

        data-bs-target="#reviewProofModal">

        <i class="bi bi-eye me-1"></i>Review Proof

    </button>



@elseif($record->has_pending_proof)

    <button

        type="button"

        class="admin-btn admin-btn-neutral admin-btn-sm"

        disabled

        title="The proof is awaiting a valid access key.">

        <i class="bi bi-exclamation-triangle me-1"></i>

        Proof Link Unavailable

    </button>



@elseif($isOpen && $record->completion_remarks)

    <span class="text-muted small">Awaiting resubmission</span>



@elseif($isOpen)

    <button

        type="button"

        class="admin-btn admin-btn-neutral admin-btn-sm"

        disabled

        title="The student must submit proof before it can be reviewed.">

        <i class="bi bi-hourglass-split me-1"></i>

        Awaiting Proof

    </button>





                                            @elseif(strcasecmp((string) $record->status, 'Completed') === 0)

                                                <button type="button"

                                                        class="admin-btn admin-btn-view admin-btn-sm reopen-sanction-btn"

                                                        data-record-id="{{ $record->record_id }}"

                                                        data-student="{{ $recordStudent?->student_number ?? ($recordStudent ? 'User ID ' . $recordStudent->user_id : '') }}">

                                                    Reopen

                                                </button>

                                            @else

                                                <span class="text-muted small">No action needed</span>

                                            @endif



                                            @if($record->is_service_sanction && $isOpen)

                                                <button

                                                    type="button"

                                                    class="admin-btn admin-btn-neutral admin-btn-sm service-assignment-btn mt-1"

                                                    data-record-id="{{ $record->record_id }}"

                                                    data-student="{{ $recordStudent?->student_number ?? ($recordStudent ? 'User ID ' . $recordStudent->user_id : '') }}"
                                                    data-office="{{ $record->designated_office }}"

                                                    data-starting-date="{{ optional($record->starting_date)->format('Y-m-d') }}"

                                                    data-bs-toggle="modal"

                                                    data-bs-target="#serviceAssignmentModal">

                                                    <i class="bi bi-pencil-square me-1"></i>Edit Assignment

                                                </button>

                                            @endif

                                        </td>

                                    </tr>

                                @empty

                                    <x-admin.empty-state

                                        :colspan="8"

                                        icon="bi-shield-check"

                                        title="No student sanctions found"

                                        message="No student sanctions match your current filters."

                                        :clearUrl="route('admin.sanctions.index', ['sanctions_tab' => 'student-sanctions'])" />

                                @endforelse

                            </tbody>

                        </table>

                    </div>



                    @if($studentSanctions->hasPages())

                        <div class="mt-3">

                            {{ $studentSanctions->appends(request()->except('records_page'))->links() }}

                        </div>

                    @endif

                </div>



                <div class="tab-pane fade {{ request('sanctions_tab') === 'sanction-management' ? 'show active' : '' }}" id="sanction-management" role="tabpanel">

                    <div id="sanctionContainer">

                        @include('admin.violations.configuration.sanctions')

                    </div>

                </div>

            </div>

        </div>

    </div>

</div>



@include('admin.violations.partials.sanction-modal')



<div class="modal fade admin-modal" id="sanctionRequestReviewModal" tabindex="-1" aria-labelledby="sanctionRequestReviewModalLabel" aria-hidden="true" role="dialog" aria-modal="true">

    <div class="modal-dialog modal-lg modal-dialog-centered">

        <div class="modal-content admin-modal-content">

            <div class="modal-header admin-modal-header">

                <h5 class="modal-title admin-modal-title" id="sanctionRequestReviewModalLabel">Sanction Request Review</h5>

                <button type="button" class="btn-close admin-modal-close" data-bs-dismiss="modal" aria-label="Close"></button>

            </div>

            <div class="modal-body admin-modal-body">
                <div class="rounded-3 border bg-light-subtle p-3 mb-3">
                    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-2">
                        <div><div class="small text-muted text-uppercase fw-semibold">Student</div><div class="fw-semibold fs-6" id="requestModalStudent">-</div></div>
                        <span class="badge text-bg-light border" id="requestModalOffense">-</span>
                    </div>
                    <div class="small text-muted">Violation Type</div><div class="fw-semibold" id="requestModalViolation">-</div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold mb-2">Incident Details</label>
                    <div class="border rounded-3 p-3 bg-white small" id="requestModalDescription" style="max-height: 180px; overflow-y: auto; white-space: pre-wrap;">No remarks recorded.</div>
                    <div class="form-text">For consolidated Dress Code requests, this section lists each linked confirmed incident.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold mb-2">Sanction Summary</label>
                    <div class="border rounded-3 p-3 bg-light" id="requestModalSanction">No matching sanction is configured yet.</div>
                    <div id="requestModalServiceNotice" class="alert alert-info py-2 px-3 mt-2 mb-0 d-none small">
                        <i class="bi bi-info-circle me-1"></i>This request follows the service-assignment workflow. Enter the office and authorized starting date before approval.
                    </div>
                </div>
                <form id="approveSanctionRequestForm" method="POST" class="border rounded-3 p-3 bg-light-subtle">
                    @csrf
                    <div class="fw-semibold mb-3"><i class="bi bi-calendar-check me-2"></i>Assignment Schedule</div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="modal_notification_date" class="form-label fw-semibold">Date Assigned <span class="text-danger">*</span></label>
                            <input type="date" id="modal_notification_date" name="notification_date" class="form-control" required>
                            <div class="form-text">Date shown in the student's Sanction Record.</div>
                        </div>
                        <div class="col-md-6">
                            <label for="modal_deadline_date" class="form-label fw-semibold">Completion Deadline</label>
                            <input type="date" id="modal_deadline_date" name="deadline_date" class="form-control">
                            <div class="form-text">Optional deadline for completing the sanction.</div>
                        </div>
                    </div>
                    <div id="serviceAssignmentFields" class="d-none border-top mt-3 pt-3">
                        <div class="fw-semibold mb-3"><i class="bi bi-building me-2"></i>Service Assignment Details</div>
                        <div class="mb-3">
                            <label for="modal_designated_office" class="form-label fw-semibold">Designated Office <span class="text-danger">*</span></label>
                            <input type="text" id="modal_designated_office" name="designated_office" class="form-control" placeholder="e.g. Office of Student Affairs" maxlength="255" disabled>
                            <div class="form-text">Office or campus unit where the student must render the assigned service.</div>
                        </div>
                        <div>
                            <label for="modal_starting_date" class="form-label fw-semibold">Starting Date <span class="text-danger">*</span></label>
                            <input type="date" id="modal_starting_date" name="starting_date" class="form-control" disabled>
                            <div class="form-text">First date the student is authorized to begin rendering service.</div>
                        </div>
                    </div>
                </form>
            </div>

<div class="modal-footer admin-modal-footer d-flex flex-column flex-sm-row align-items-stretch align-items-sm-center justify-content-between gap-2">
    <button type="button" class="admin-btn admin-btn-neutral order-1 order-sm-1" data-bs-dismiss="modal">
        <i class="bi bi-arrow-left me-1"></i> Close
    </button>

    <div class="d-flex flex-column flex-sm-row gap-2 order-2 order-sm-2 ms-sm-auto">
        <button type="button" class="admin-btn admin-btn-danger" id="openDeclineReasonBtn">
            <i class="bi bi-x-circle me-1"></i> Decline Request
        </button>
        <button type="submit" form="approveSanctionRequestForm" class="admin-btn admin-btn-success" id="approveSanctionRequestBtn">
            <i class="bi bi-check-circle me-1"></i> Approve & Notify
        </button>
    </div>
</div>

        </div>

    </div>

</div>



{{-- Decline reason is collected separately to keep the review modal focused. --}}
<div class="modal fade admin-modal" id="declineSanctionReasonModal" tabindex="-1" aria-labelledby="declineSanctionReasonModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content admin-modal-content">
            <div class="modal-header admin-modal-header">
                <h5 class="modal-title admin-modal-title" id="declineSanctionReasonModalLabel">Decline Sanction Request</h5>
                <button type="button" class="btn-close admin-modal-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="declineSanctionRequestForm" method="POST">
                @csrf
                <div class="modal-body admin-modal-body">
                    <div class="alert alert-warning small">
                        <i class="bi bi-exclamation-triangle me-1"></i>
                        The student will be notified and can view the reason for this decision.
                    </div>
                    <label for="declineRequestReason" class="form-label fw-semibold">
                        Reason for Declining <span class="text-danger">*</span>
                    </label>
                    <textarea id="declineRequestReason" name="decline_reason" class="form-control" rows="4"
                        minlength="5" maxlength="2000"
                        placeholder="Explain why this sanction request is being declined..." required></textarea>
                    <div class="form-text">Provide a clear explanation (at least 5 characters).</div>
                </div>
                <div class="modal-footer admin-modal-footer d-flex flex-column flex-sm-row justify-content-between gap-2">
                    <button type="button" class="admin-btn admin-btn-neutral" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="admin-btn admin-btn-danger">
                        <i class="bi bi-arrow-right-circle me-1"></i> Continue
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

{{-- Final confirmation prevents accidental declines. --}}
<div class="modal fade admin-modal" id="confirmDeclineSanctionModal" tabindex="-1" aria-labelledby="confirmDeclineSanctionModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content admin-modal-content">
            <div class="modal-header admin-modal-header">
                <h5 class="modal-title admin-modal-title" id="confirmDeclineSanctionModalLabel">Confirm Decline</h5>
                <button type="button" class="btn-close admin-modal-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body admin-modal-body">
                <div class="text-center py-2">
                    <i class="bi bi-exclamation-circle text-danger fs-1"></i>
                    <p class="fw-semibold mt-3 mb-1">Are you sure you want to decline this request?</p>
                    <p class="text-muted small mb-0">This action will notify the student and cannot be undone from this screen.</p>
                </div>
            </div>
            <div class="modal-footer admin-modal-footer d-flex flex-column flex-sm-row justify-content-between gap-2">
                <button type="button" class="admin-btn admin-btn-neutral" id="backToDeclineReasonBtn">Go Back</button>
                <button type="button" class="admin-btn admin-btn-danger" id="confirmDeclineSanctionBtn">
                    <i class="bi bi-x-circle me-1"></i> Yes, Decline Request
                </button>
            </div>
        </div>
    </div>
</div>

{{-- Reopen completed sanction modal.*

        A reason is REQUIRED and is re-validated server-side. --}}

<div class="modal fade admin-modal" id="reopenSanctionModal" tabindex="-1" aria-labelledby="reopenSanctionModalLabel" aria-hidden="true">

    <div class="modal-dialog modal-dialog-centered">

        <div class="modal-content admin-modal-content">

            <div class="modal-header admin-modal-header">

                <h5 class="modal-title admin-modal-title" id="reopenSanctionModalLabel">Reopen Sanction</h5>

                <button type="button" class="btn-close admin-modal-close" data-bs-dismiss="modal" aria-label="Close"></button>

            </div>

            <form id="reopenSanctionForm" method="POST">

                @csrf

                <div class="modal-body admin-modal-body">

                    <p class="text-muted">

                        The sanction will be set back to <strong>In Progress</strong> and the student will be notified of the reason. They may submit a new proof of completion.

                    </p>

                    <div class="mb-2"><strong>Student Number:</strong> <span id="reopenModalStudent">-</span></div>

                    <label for="reopenReason" class="form-label fw-semibold mt-2">Reason for reopening <span class="text-danger">\*</span></label>

                    <textarea name="reason" id="reopenReason" class="form-control" rows="3" placeholder="Required — explain why this sanction is being reopened..." maxlength="1000" required></textarea>

                    <div class="invalid-feedback d-block" id="reopenReasonError"></div>

                    @error('reason')

                        <div class="invalid-feedback d-block">{{ $message }}</div>

                    @enderror

                </div>

                <div class="modal-footer admin-modal-footer">

                    <button type="button" class="admin-btn admin-btn-neutral" data-bs-dismiss="modal">Cancel</button>

                    <button type="submit" class="admin-btn admin-btn-primary">

                        <i class="bi bi-arrow-counterclockwise me-1"></i>Reopen Sanction

                    </button>

                </div>

            </form>

        </div>

    </div>

</div>



{{-- Reject proof of completion modal --}}

<div class="modal fade admin-modal" id="rejectProofModal" tabindex="-1" aria-labelledby="rejectProofModalLabel" aria-hidden="true">

    <div class="modal-dialog modal-dialog-centered">

        <div class="modal-content admin-modal-content">

            <div class="modal-header admin-modal-header">

                <h5 class="modal-title admin-modal-title" id="rejectProofModalLabel">Reject Proof of Completion</h5>

                <button type="button" class="btn-close admin-modal-close" data-bs-dismiss="modal" aria-label="Close"></button>

            </div>

            <form id="rejectProofForm" method="POST">

                @csrf

                <div class="modal-body admin-modal-body">

                    <p class="text-muted">

                        The sanction will remain <strong>Pending</strong> and the student will be notified of the reason. They may submit a new proof for verification.

                    </p>

                    <div class="mb-2"><strong>Student Number:</strong> <span id="rejectModalStudent">-</span></div>

                    <label for="rejectReason" class="form-label fw-semibold mt-2">Reason <span class="text-danger">\*</span></label>

                    <textarea name="reason" id="rejectReason" class="form-control" rows="3" placeholder="Required — explain why this proof is being rejected..." maxlength="1000" required></textarea>

                </div>

                <div class="modal-footer admin-modal-footer">

                    <button type="button" class="admin-btn admin-btn-neutral" data-bs-dismiss="modal">Cancel</button>

                    <button type="submit" class="admin-btn admin-btn-danger">

                        <i class="bi bi-x-circle me-1"></i>Reject Proof

                    </button>

                </div>

            </form>

        </div>

    </div>

</div>



{{-- Edit Community/Campus Service assignment modal (admin-only) --}}

<div class="modal fade admin-modal" id="serviceAssignmentModal" tabindex="-1" aria-labelledby="serviceAssignmentModalLabel" aria-hidden="true">

    <div class="modal-dialog modal-dialog-centered">

        <div class="modal-content admin-modal-content">

            <div class="modal-header admin-modal-header">

                <h5 class="modal-title admin-modal-title" id="serviceAssignmentModalLabel">Edit Service Assignment</h5>

                <button type="button" class="btn-close admin-modal-close" data-bs-dismiss="modal" aria-label="Close"></button>

            </div>

            <form id="serviceAssignmentForm" method="POST">

                @csrf

                <div class="modal-body admin-modal-body">

                    <p class="text-muted">Update the designated office and starting date for this Community/Campus Service assignment. The student is notified and the change is recorded in the audit log.</p>

                    <div class="mb-2"><strong>Student Number:</strong> <span id="serviceAssignmentStudent">-</span></div>

                    <label for="serviceAssignmentOffice" class="form-label fw-semibold mt-2">Designated Office <span class="text-danger">\*</span></label>

                    <input type="text" name="designated_office" id="serviceAssignmentOffice" class="form-control" maxlength="255" required>

                    <label for="serviceAssignmentStartingDate" class="form-label fw-semibold mt-3">Starting Date <span class="text-danger">\*</span></label>

                    <input type="date" name="starting_date" id="serviceAssignmentStartingDate" class="form-control" required>

                </div>

                <div class="modal-footer admin-modal-footer">

                    <button type="button" class="admin-btn admin-btn-neutral" data-bs-dismiss="modal">Cancel</button>

                    <button type="submit" class="admin-btn admin-btn-success">

                        <i class="bi bi-check2-circle me-1"></i>Save Assignment

                    </button>

                </div>

            </form>

        </div>

    </div>

</div>



<style>
    /* Keep the Sanction Request Review close button
   inside its header on narrow mobile screens. */
#sanctionRequestReviewModal .modal-header {
    position: relative;
    display: flex;
    align-items: flex-start;
    gap: 0.75rem;
}

#sanctionRequestReviewModal .modal-title {
    flex: 1;
    min-width: 0;
    overflow-wrap: anywhere;
}

#sanctionRequestReviewModal .admin-modal-close {
    position: static;
    flex: 0 0 auto;
    margin: 0;
}

#sanctionRequestReviewModal input[type="date"] {
    display: block;
    width: 100%;
    max-width: 100%;
    min-width: 0;
}
    #reviewProofModal .review-proof-student-subtitle {
        color: rgba(255, 255, 255, .9);
        margin-top: 4px;
    }
    #reviewProofModal .review-proof-student-subtitle strong {
        color: #fff;
        font-weight: 700;
    }

    #reviewProofModal .proof-details-panel { height: 100%; padding: 18px; background: #faf7f7; border: 1px solid #eadede; border-radius: 12px; }
    #reviewProofModal .proof-section-title { color: #800000; font-weight: 700; }
    #reviewProofModal .proof-detail { display: flex; flex-direction: column; gap: 4px; padding: 10px 0; border-bottom: 1px solid #eadede; }
    #reviewProofModal .proof-detail span, #reviewProofModal .proof-notes-box > span { color: #777; font-size: .74rem; font-weight: 700; text-transform: uppercase; letter-spacing: .03em; }
    #reviewProofModal .proof-detail strong { color: #292929; font-size: .9rem; overflow-wrap: anywhere; }
    #reviewProofModal .proof-notes-box { margin-top: 15px; padding: 12px; background: #fff; border: 1px solid #eadede; border-radius: 8px; }
    #reviewProofModal .proof-notes-box p { margin: 8px 0 0; color: #444; font-size: .9rem; white-space: pre-wrap; overflow-wrap: anywhere; }
    #reviewProofModal .proof-preview-panel { min-width: 0; padding: 14px; border: 1px solid #e4dddd; border-radius: 12px; background: #fff; }
    #reviewProofModal .proof-preview-header { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px; margin-bottom: 12px; }
    #reviewProofModal .proof-preview-frame { height: 42vh; min-height: 260px; max-height: 440px; overflow: hidden; border: 1px solid #ddd; border-radius: 8px; background: #f4f4f4; }
    #reviewProofModal .proof-preview-frame iframe { display: block; width: 100%; height: 100%; border: 0; }
    #reviewProofModal .modal-content { max-height: 92vh; }
    #reviewProofModal .modal-body { overflow-y: auto; }
    @media (max-width: 991.98px) { #reviewProofModal .proof-details-panel { height: auto; } #reviewProofModal .proof-preview-frame { height: 36vh; min-height: 220px; max-height: 340px; } }
</style>

{{-- Review submitted proof of completion --}}

<div class="modal fade admin-modal"

     id="reviewProofModal"

     tabindex="-1"

     aria-labelledby="reviewProofModalLabel"

     aria-hidden="true">

    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">

        <div class="modal-content admin-modal-content">

            <div class="modal-header admin-modal-header">

                <div>

                    <h5 class="modal-title admin-modal-title"

                        id="reviewProofModalLabel">

                        Review Proof of Completion

                    </h5>

                    <div class="small review-proof-student-subtitle">
                        Student: <strong id="reviewProofStudent">—</strong>
                    </div>

                </div>



                <button type="button"

                        class="btn-close admin-modal-close"

                        data-bs-dismiss="modal"

                        aria-label="Close"></button>

            </div>



            <div class="modal-body admin-modal-body">
                <div class="row g-3">
                    <div class="col-lg-4">
                        <section class="proof-details-panel" aria-label="Sanction details">
                            <h6 class="proof-section-title"><i class="bi bi-clipboard2-check me-2"></i>Sanction Details</h6>
                            <div class="proof-detail"><span>Violation</span><strong id="reviewProofViolation">—</strong></div>
                            <div class="proof-detail"><span>Offense Level</span><strong id="reviewProofOffenseLevel">—</strong></div>
                            <div class="proof-detail"><span>Outstanding Hours</span><strong id="reviewProofOutstandingHours">—</strong></div>
                            <div class="proof-detail"><span>Current Status</span><strong id="reviewProofStatus">—</strong></div>
                            <div class="proof-detail"><span>Date Assigned</span><strong id="reviewProofAssignedDate">—</strong></div>
                            <div class="proof-detail"><span>Deadline</span><strong id="reviewProofDeadline">—</strong></div>
                            <div class="proof-detail"><span>Designated Office</span><strong id="reviewProofOffice">—</strong></div>
                            <div class="proof-detail"><span>Service Starting Date</span><strong id="reviewProofStartingDate">—</strong></div>
                            <div class="proof-notes-box">
                                <span>Student's Notes</span>
                                <p id="reviewProofNotes">No notes provided.</p>
                            </div>
                        </section>
                    </div>
                    <div class="col-lg-8">
                        <section class="proof-preview-panel" aria-label="Submitted proof">
                            <div class="proof-preview-header">
                                <div>
                                    <h6 class="proof-section-title mb-1"><i class="bi bi-file-earmark-check me-2"></i>Submitted Proof</h6>
                                    <small class="text-muted">Review the document before making a decision.</small>
                                </div>
                                <a id="reviewProofOpenNewTab" href="#" target="_blank" rel="noopener noreferrer" class="admin-btn admin-btn-view admin-btn-sm">
                                    <i class="bi bi-box-arrow-up-right me-1"></i>Open in New Tab
                                </a>
                            </div>
                            <div class="proof-preview-frame">
                                <iframe id="reviewProofFrame" src="about:blank" title="Submitted proof of completion" loading="lazy"></iframe>
                            </div>
                            <p class="text-muted small mt-2 mb-0">If the document cannot be previewed, open it in a new tab.</p>
                        </section>
                    </div>
                </div>
            </div>

            <div class="modal-footer admin-modal-footer">

                <form id="reviewProofAcceptForm" method="POST">

                    @csrf

                    <button type="submit"

                            class="admin-btn admin-btn-success">

                        <i class="bi bi-check-circle me-1"></i>

                        Accept Proof

                    </button>

                </form>



                <button type="button"

                        id="reviewProofRejectBtn"

                        class="admin-btn admin-btn-danger"

                        data-bs-target="#rejectProofModal">

                    <i class="bi bi-x-circle me-1"></i>

                    Reject Proof

                </button>



                <button type="button"

                        class="admin-btn admin-btn-neutral"

                        data-bs-dismiss="modal">

                    Close

                </button>

            </div>

        </div>

    </div>

</div>





<style>
    .sanction-meta-list {
        display: grid;
        gap: 0.35rem;
        min-width: 145px;
    }
    .sanction-meta-item {
        display: flex;
        flex-direction: column;
        gap: 0.05rem;
        line-height: 1.3;
    }
    .sanction-meta-label {
        color: #766b63;
        font-size: 0.72rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.035em;
    }
    .sanction-meta-value {
        color: #332923;
        font-size: 0.9rem;
        font-weight: 600;
    }
</style>

@endsection



@push('scripts')

@php

    $sanctionPageData = [

        'requested_tab' => (string) request('sanctions_tab'),

        'routes' => [

            'sanctionIndex' => route('admin.disciplinary-sanctions.index'),

            'sanctionStore' => route('admin.disciplinary-sanctions.store'),

            'sanctionShow' => route('admin.disciplinary-sanctions.show', ':id'),

            'sanctionUpdate' => route('admin.disciplinary-sanctions.update', ':id'),

            'sanctionDelete' => route('admin.disciplinary-sanctions.destroy', ':id'),

            'approveUrlTemplate' => route('admin.sanctions.requests.approve', ['sanctionRequest' => '__REQUEST_ID__']),

            'declineUrlTemplate' => route('admin.sanctions.requests.decline', ['sanctionRequest' => '__REQUEST_ID__']),

            'rejectProofUrlTemplate' => route('admin.sanctions.records.reject-proof', ['studentSanctionRecord' => '__RECORD_ID__']),

            'revertUrlTemplate' => route('admin.sanctions.records.revert', ['studentSanctionRecord' => '__RECORD_ID__']),

            'serviceAssignmentUrlTemplate' => route('admin.sanctions.records.update-service-assignment', ['studentSanctionRecord' => '__RECORD_ID__']),

        ],

    ];

@endphp

<script type="application/json" id="sanctionPageData">

@json($sanctionPageData)

</script>

<script>



document.addEventListener('DOMContentLoaded', function () {

    const reviewModal = document.getElementById('reviewProofModal');



    if (!reviewModal) return;



    const proofFrame = document.getElementById('reviewProofFrame');

    const proofNewTab = document.getElementById('reviewProofOpenNewTab');

    const studentDisplay = document.getElementById('reviewProofStudent');
    const violationDisplay = document.getElementById('reviewProofViolation');
    const offenseLevelDisplay = document.getElementById('reviewProofOffenseLevel');
    const outstandingHoursDisplay = document.getElementById('reviewProofOutstandingHours');
    const statusDisplay = document.getElementById('reviewProofStatus');
    const assignedDateDisplay = document.getElementById('reviewProofAssignedDate');
    const deadlineDisplay = document.getElementById('reviewProofDeadline');
    const officeDisplay = document.getElementById('reviewProofOffice');
    const startingDateDisplay = document.getElementById('reviewProofStartingDate');
    const notesDisplay = document.getElementById('reviewProofNotes');

    const acceptForm = document.getElementById('reviewProofAcceptForm');

    const rejectButton = document.getElementById('reviewProofRejectBtn');



    document.querySelectorAll('.review-proof-btn').forEach(function (button) {

        button.addEventListener('click', function () {

            const proofUrl = button.dataset.proofUrl || '';

            const acceptUrl = button.dataset.acceptUrl || '';

            const rejectUrl = button.dataset.rejectUrl || '';



            studentDisplay.textContent = button.dataset.student || '—';
            violationDisplay.textContent = button.dataset.violation || 'N/A';
            offenseLevelDisplay.textContent = button.dataset.offenseLevel || 'N/A';
            outstandingHoursDisplay.textContent = button.dataset.outstandingHours || 'N/A';
            statusDisplay.textContent = button.dataset.status || 'N/A';
            assignedDateDisplay.textContent = button.dataset.assignedDate || 'N/A';
            deadlineDisplay.textContent = button.dataset.deadline || 'N/A';
            officeDisplay.textContent = button.dataset.designatedOffice || 'N/A';
            startingDateDisplay.textContent = button.dataset.startingDate || 'N/A';
            notesDisplay.textContent = (button.dataset.proofNotes || '').trim() || 'No notes provided.';

            proofFrame.src = proofUrl || 'about:blank';

            proofNewTab.href = proofUrl || '#';

            acceptForm.action = acceptUrl;

            rejectButton.dataset.rejectUrl = rejectUrl;

            rejectButton.dataset.student = button.dataset.student || '';

            rejectButton.dataset.recordId = button.dataset.recordId || '';

        });

    });



    reviewModal.addEventListener('hidden.bs.modal', function () {

        proofFrame.src = 'about:blank';

    });



    // Pass the selected record to the existing rejection modal.*



rejectButton.addEventListener('click', function (event) {

    event.preventDefault();



    const rejectForm = document.getElementById('rejectProofForm');

    const rejectStudent = document.getElementById('rejectModalStudent');

    const rejectReason = document.getElementById('rejectReason');



    if (rejectForm && rejectButton.dataset.rejectUrl) {

        rejectForm.action = rejectButton.dataset.rejectUrl;

    }



    if (rejectStudent) {

        rejectStudent.textContent = rejectButton.dataset.student || '—';

    }



    if (rejectReason) {

        rejectReason.value = '';

    }



    const rejectModalEl = document.getElementById('rejectProofModal');



    bootstrap.Modal.getOrCreateInstance(reviewModal).hide();



    reviewModal.addEventListener('hidden.bs.modal', function openRejectModal() {

        reviewModal.removeEventListener('hidden.bs.modal', openRejectModal);

        bootstrap.Modal.getOrCreateInstance(rejectModalEl).show();

    }, { once: true });

});



});

document.addEventListener('DOMContentLoaded', function () {

    const pageDataEl = document.getElementById('sanctionPageData');

    let pageData = {};

    if (pageDataEl) {

        try {

            pageData = JSON.parse(pageDataEl.textContent) || {};

        } catch (e) {

            pageData = {};

        }

    }



    window.ViolationRoutes = pageData.routes || {};



    const approveForm = document.getElementById('approveSanctionRequestForm');

    const declineForm = document.getElementById('declineSanctionRequestForm');

    const rejectProofForm = document.getElementById('rejectProofForm');
    const reviewModalEl = document.getElementById('sanctionRequestReviewModal');
    const declineReasonModalEl = document.getElementById('declineSanctionReasonModal');
    const confirmDeclineModalEl = document.getElementById('confirmDeclineSanctionModal');
    const openDeclineReasonBtn = document.getElementById('openDeclineReasonBtn');
    const confirmDeclineBtn = document.getElementById('confirmDeclineSanctionBtn');
    const backToDeclineReasonBtn = document.getElementById('backToDeclineReasonBtn');
    let declineSubmissionConfirmed = false;

    if (backToDeclineReasonBtn && confirmDeclineModalEl && declineReasonModalEl) {
        backToDeclineReasonBtn.addEventListener('click', function () {
            confirmDeclineModalEl.addEventListener('hidden.bs.modal', function reopenReason() {
                bootstrap.Modal.getOrCreateInstance(declineReasonModalEl).show();
            }, { once: true });
            bootstrap.Modal.getOrCreateInstance(confirmDeclineModalEl).hide();
        });
    }

    if (openDeclineReasonBtn && declineForm && reviewModalEl && declineReasonModalEl) {
        openDeclineReasonBtn.addEventListener('click', function () {
            reviewModalEl.addEventListener('hidden.bs.modal', function showDeclineReason() {
                bootstrap.Modal.getOrCreateInstance(declineReasonModalEl).show();
            }, { once: true });
            bootstrap.Modal.getOrCreateInstance(reviewModalEl).hide();
        });
    }

    if (declineForm && declineReasonModalEl && confirmDeclineModalEl) {
        declineForm.addEventListener('submit', function (event) {
            if (declineSubmissionConfirmed) return;
            event.preventDefault();
            if (!declineForm.reportValidity()) return;

            declineReasonModalEl.addEventListener('hidden.bs.modal', function showFinalConfirmation() {
                bootstrap.Modal.getOrCreateInstance(confirmDeclineModalEl).show();
            }, { once: true });
            bootstrap.Modal.getOrCreateInstance(declineReasonModalEl).hide();
        });
    }

    if (confirmDeclineBtn && declineForm) {
        confirmDeclineBtn.addEventListener('click', function () {
            declineSubmissionConfirmed = true;
            confirmDeclineBtn.disabled = true;
            confirmDeclineBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span> Declining...';
            declineForm.submit();
        });
    }

const dateInput = document.getElementById('modal_notification_date');
    const today = new Date().toISOString().split('T')[0];



    // Read the requested tab from the JSON data script (set server-side).

    let requestedTab = pageData.requested_tab || '';



    if (dateInput) {

        dateInput.value = today;

    }



    if (requestedTab === 'student-sanctions') {

        const studentSanctionsTab = document.getElementById('student-sanctions-tab');

        if (studentSanctionsTab) {

            bootstrap.Tab.getOrCreateInstance(studentSanctionsTab).show();

        }

    }



    if (requestedTab === 'sanction-requests') {

        const sanctionRequestsTab = document.getElementById('sanction-request-tab');

        if (sanctionRequestsTab) {

            bootstrap.Tab.getOrCreateInstance(sanctionRequestsTab).show();

        }

    }



    if (requestedTab === 'sanction-management') {

        const sanctionManagementTab = document.getElementById('sanction-management-tab');

        if (sanctionManagementTab) {

            bootstrap.Tab.getOrCreateInstance(sanctionManagementTab).show();

        }

    }



    document.querySelectorAll('.review-sanction-request-btn').forEach(function (button) {

        button.addEventListener('click', function () {

            const requestId = button.dataset.requestId;

            const approveUrlTemplate = pageData.routes.approveUrlTemplate;

            const declineUrlTemplate = pageData.routes.declineUrlTemplate;



            approveForm.action = approveUrlTemplate.replace('__REQUEST_ID__', requestId);

            declineForm.action = declineUrlTemplate.replace('__REQUEST_ID__', requestId);
            declineSubmissionConfirmed = false;
            if (confirmDeclineBtn) {
                confirmDeclineBtn.disabled = false;
                confirmDeclineBtn.innerHTML = '<i class="bi bi-x-circle me-1"></i> Yes, Decline Request';
            }
            const declineReason = document.getElementById('declineRequestReason');
            if (declineReason) declineReason.value = '';



            document.getElementById('requestModalStudent').textContent = button.dataset.student || '-';

            document.getElementById('requestModalViolation').textContent = button.dataset.violation || '-';

            document.getElementById('requestModalOffense').textContent = button.dataset.offense || '-';

            document.getElementById('requestModalDescription').textContent = button.dataset.description || 'No remarks recorded.';

            document.getElementById('requestModalSanction').textContent = button.dataset.sanction || 'No matching sanction is configured yet.';



            // Community Service / Campus Service assignment fields are shown and*

            // required ONLY for those two sanction types.*

            const sanctionText = String(button.dataset.sanction || '').toLowerCase();
            const isServiceSanction =
                button.dataset.serviceSanction === '1' ||
                sanctionText.includes('community service') ||
                sanctionText.includes('campus service') ||
                sanctionText.includes('student-assistance service') ||
                sanctionText.includes('student assistance service');

            const serviceWrap = document.getElementById('serviceAssignmentFields');
            const serviceNotice = document.getElementById('requestModalServiceNotice');
            if (serviceNotice) {
                serviceNotice.classList.toggle('d-none', !isServiceSanction);
            }

            if (serviceWrap) {

                serviceWrap.classList.toggle('d-none', !isServiceSanction);

                const officeInput = document.getElementById('modal_designated_office');

                const startInput = document.getElementById('modal_starting_date');

                if (officeInput) { officeInput.disabled = !isServiceSanction; officeInput.required = isServiceSanction; if (!isServiceSanction) { officeInput.value = ''; } }

                if (startInput) { startInput.disabled = !isServiceSanction; startInput.required = isServiceSanction; if (!isServiceSanction) { startInput.value = ''; } }

            }

        });

    });



    // Reject proof modal wiring.*

    const rejectProofModalEl = document.getElementById('rejectProofModal');

    if (rejectProofModalEl && rejectProofForm && pageData.routes.rejectProofUrlTemplate) {

        document.querySelectorAll('.reject-proof-btn').forEach(function (button) {

            button.addEventListener('click', function () {

                const recordId = button.dataset.recordId;

                rejectProofForm.action = pageData.routes.rejectProofUrlTemplate.replace('__RECORD_ID__', recordId);

                document.getElementById('rejectModalStudent').textContent = button.dataset.student || '-';

                document.getElementById('rejectReason').value = '';

            });

        });

    }



    // Reopen completed sanction modal wiring. The reason is required, so the*

    // modal is opened from every Reopen trigger rather than submitting directly.*

    const reopenSanctionModalEl = document.getElementById('reopenSanctionModal');

    const reopenSanctionForm = document.getElementById('reopenSanctionForm');

    if (reopenSanctionModalEl && reopenSanctionForm && pageData.routes.revertUrlTemplate) {

        document.querySelectorAll('.reopen-sanction-btn').forEach(function (button) {

            button.addEventListener('click', function () {

                const recordId = button.dataset.recordId;

                reopenSanctionForm.action = pageData.routes.revertUrlTemplate.replace('__RECORD_ID__', recordId);

                document.getElementById('reopenModalStudent').textContent = button.dataset.student || '-';



                const reasonInput = document.getElementById('reopenReason');

                reasonInput.value = '';

                const errorEl = document.getElementById('reopenReasonError');

                if (errorEl) { errorEl.textContent = ''; }



                bootstrap.Modal.getOrCreateInstance(reopenSanctionModalEl).show();

            });

        });



        // Client-side hint only — the server re-validates the same rule.*

        reopenSanctionForm.addEventListener('submit', function (event) {

            const reasonInput = document.getElementById('reopenReason');

            const errorEl = document.getElementById('reopenReasonError');

            const value = (reasonInput.value || '').trim();



            if (value === '') {

                event.preventDefault();

                if (errorEl) {

                    errorEl.textContent = 'Please provide a reason for reopening this sanction.';

                }

                reasonInput.focus();

            }

        });

    }



    // Community/Campus Service assignment edit modal wiring (admin-only).*

    const serviceAssignmentForm = document.getElementById('serviceAssignmentForm');

    if (serviceAssignmentForm && pageData.routes.serviceAssignmentUrlTemplate) {

        document.querySelectorAll('.service-assignment-btn').forEach(function (button) {

            button.addEventListener('click', function () {

                const recordId = button.dataset.recordId;

                serviceAssignmentForm.action = pageData.routes.serviceAssignmentUrlTemplate.replace('__RECORD_ID__', recordId);

                document.getElementById('serviceAssignmentStudent').textContent = button.dataset.student || '-';

                document.getElementById('serviceAssignmentOffice').value = button.dataset.office || '';

                document.getElementById('serviceAssignmentStartingDate').value = button.dataset.startingDate || '';

            });

        });

    }

});

</script>



<script src="{{ asset('js/admin/sanction.js') }}"></script>

@endpush
