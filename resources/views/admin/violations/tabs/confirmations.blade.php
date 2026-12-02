{{--
    Admin → Violations → "Violation Confirmations" tab panel.

    Extracted verbatim from the former standalone
    `admin/violations/confirmations.blade.php` page when the two Violations
    views were combined onto a single tabbed page. The table, filters, search,
    pagination, status handling and the confirm/deny review workflow are
    unchanged — only the surrounding page chrome (its own page header and the
    "Back to Violations" link) was removed, because the parent Violations page
    now supplies the header and the tab supplies the navigation.

    The review/deny/evidence modals deliberately live OUTSIDE this panel (in
    `admin/violations/partials/confirmation-modals.blade.php`): Bootstrap's
    inactive `.tab-pane` is `display:none`, which would hide a modal nested
    inside it.

    Expects: $violations, $pendingCount, $highlightId, $offenseFilter,
             $categories, $violationTypes
--}}

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <span class="text-muted small">
        <span class="badge text-bg-warning me-1">{{ $pendingCount }}</span>
        violation(s) awaiting confirmation
    </span>
    <span class="text-muted small">
        <i class="bi bi-sort-numeric-down me-1"></i>
        Oldest violation first — the earliest eligible record is the 1st Offense.
    </span>
</div>

<div class="card shadow-sm mb-4">
    <div class="card-body">
        <form method="GET" class="row g-3 admin-filter-form">
            {{-- Keep the parent page on the Confirmations tab across a filter submit. --}}
            <input type="hidden" name="tab" value="confirmations">

            <div class="col-md-4">
                <label class="form-label small text-muted mb-1" for="confirmationSearch">Search</label>
                <input
                    type="text"
                    id="confirmationSearch"
                    name="search"
                    class="form-control"
                    placeholder="Search by student number or name"
                    value="{{ request('search') }}">
            </div>

            <div class="col-md-3">
                <label class="form-label small text-muted mb-1" for="confirmationOffense">Offense</label>
                <select id="confirmationOffense" name="offense" class="form-select">
                    <option value="" @selected(($offenseFilter ?? '') === '')>All Offenses</option>
                    <option value="1" @selected(($offenseFilter ?? '') === '1')>1st Offense</option>
                    <option value="2" @selected(($offenseFilter ?? '') === '2')>2nd Offense</option>
                    <option value="3" @selected(($offenseFilter ?? '') === '3')>3rd Offense</option>
                    <option value="4plus" @selected(($offenseFilter ?? '') === '4plus')>4th Offense and succeeding</option>
                </select>
            </div>

            <div class="col-md-5">
                <label class="form-label small text-muted mb-1" for="confirmationCategory">Category</label>
                <select id="confirmationCategory" name="category" class="form-select">
                    <option value="">All Categories</option>
                    @foreach($categories as $category)
                        <option
                            value="{{ $category->violation_category_id }}"
                            @selected((string) request('category') === (string) $category->violation_category_id)>
                            {{ $category->category_name }}
                        </option>
                    @endforeach
                </select>
            </div>

            <div class="col-md-4">
                <label class="form-label small text-muted mb-1" for="confirmationViolationType">Violation Type</label>
                <select id="confirmationViolationType" name="violation_type" class="form-select">
                    <option value="">All Violation Types</option>
                    @foreach($violationTypes as $violationTypeOption)
                        <option
                            value="{{ $violationTypeOption->violation_type_id }}"
                            @selected((string) request('violation_type') === (string) $violationTypeOption->violation_type_id)>
                            {{ $violationTypeOption->violation_type }}
                        </option>
                    @endforeach
                </select>
            </div>

            <div class="col-md-2">
                <label class="form-label small text-muted mb-1" for="confirmationFrom">From</label>
                <input type="date" id="confirmationFrom" name="from" class="form-control" value="{{ request('from') }}">
            </div>

            <div class="col-md-2">
                <label class="form-label small text-muted mb-1" for="confirmationTo">To</label>
                <input type="date" id="confirmationTo" name="to" class="form-control" value="{{ request('to') }}">
            </div>

            <div class="col-md-2 d-grid align-self-end">
                <button type="submit" class="admin-btn admin-btn-primary">Apply Filters</button>
            </div>

            <div class="col-md-2 d-grid align-self-end">
                <a href="{{ route('admin.violations.index', ['tab' => 'confirmations']) }}"
                   class="admin-btn admin-btn-neutral">Reset</a>
            </div>
        </form>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-body p-0">
        <div class="table-responsive admin-confirmations-table-wrap">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>#</th>
                        <th>Date</th>
                        <th>Student</th>
                        <th>Violation</th>
                        <th>Offense</th>
                        <th>Remarks</th>
                        <th>Recorded By</th>
                        <th class="text-end">Action</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($violations as $violation)
                        @php
                            // Build the evidence payload in plain PHP (NOT inside the
                            // HTML attribute) — Blade's @json parser cannot balance a
                            // multi-line arrow function + array literal, which used to
                            // generate mismatched PHP and a 500 ParseError.
                            $evidencePayload = $violation->evidence->map(function ($ev) {
                                return [
                                    'id' => $ev->evidence_id,
                                    'code' => $ev->evidence_code ?: ('EVD #' . $ev->evidence_id),
                                    'name' => $ev->original_name ?: 'Evidence',
                                    'is_image' => (bool) $ev->is_image,
                                    'method' => $ev->capture_method,
                                    'watermarked' => (bool) $ev->watermarked,
                                    'url' => route('admin.violations.evidence', [
    'evidence' => $ev->access_key,
]),
                                    'events_url' => route('admin.violations.evidence.events', $ev),
                                ];
                            })->values()->all();
                        @endphp
                        <tr @if((int) $violation->violation_id === (int) $highlightId) class="table-warning" @endif>
                            <td>{{ $violation->violation_id }}</td>
                            <td>{{ $violation->violation_date ? \Carbon\Carbon::parse($violation->violation_date)->format('M d, Y h:i A') : '-' }}</td>
                            <td>
                                <strong>{{ $violation->student_number }}</strong>
                                <div class="text-muted small">
                                    {{ optional($violation->student)->last_name ?? '' }}, {{ optional($violation->student)->first_name ?? '' }}
                                </div>
                            </td>
                            <td>{{ optional($violation->violationType)->violation_type ?? $violation->violation_type_display }}</td>
                            <td>
                                @php $calculatedOffense = $violation->offense_level; @endphp
                                @if($calculatedOffense !== '')
                                    <span class="badge bg-maroon-soft text-maroon fw-semibold">{{ $calculatedOffense }}</span>
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            </td>
                            <td style="max-width:260px; white-space:normal;">{{ $violation->description ?: '-' }}</td>
                            <td>{{ $violation->recorded_by_display }}</td>
                            <td class="text-end">
                                <button
                                    type="button"
                                    class="admin-btn admin-btn-view admin-btn-sm"
                                    data-bs-toggle="modal"
                                    data-bs-target="#violationDetailModal"
                                    data-violation-id="{{ $violation->violation_id }}"
                                    data-student="{{ $violation->student_number }}"
                                    data-violation="{{ optional($violation->violationType)->violation_type ?? $violation->violation_type_display }}"
                                    data-offense="{{ $violation->offense_level ?: '—' }}"
                                    data-date="{{ $violation->violation_date ? \Carbon\Carbon::parse($violation->violation_date)->format('M d, Y h:i A') : '-' }}"
                                    data-description="{{ $violation->description ?: 'No remarks recorded.' }}"
                                    data-recorded-by="{{ $violation->recorded_by_display }}"
                                    data-evidence='@json($evidencePayload)'>
                                    <i class="bi bi-eye me-1"></i>Review
                                </button>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="text-center py-5 text-muted">
                                <i class="bi bi-check2-circle fs-2 d-block mb-2"></i>
                                No violations awaiting confirmation.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if($violations->hasPages())
        <div class="card-footer bg-white">
            {{ $violations->appends(request()->except('confirmation_page'))->links() }}
        </div>

<td style="max-width:300px; white-space:normal;">

    {{-- Identify a resubmitted violation --}}
    @if($violation->resubmitted_from_violation_id)

        <span class="badge bg-warning text-dark mb-1">
            <i class="bi bi-arrow-repeat me-1"></i>
            RESUBMISSION
        </span>

        <div class="small text-muted mb-1">
            Resubmits rejected violation
            #{{ $violation->resubmitted_from_violation_id }}
        </div>

    @endif

    {{-- Current violation description --}}
    <div>
        {{ $violation->description ?: '-' }}
    </div>

    {{-- Previous administrator rejection remarks --}}
    @if($violation->resubmission_remarks)

        <div class="mt-2 p-2 rounded border border-warning-subtle bg-warning bg-opacity-10">

            <strong class="small">
                Previous rejection remarks:
            </strong>

            <div class="small">
                {{ $violation->resubmission_remarks }}
            </div>

        </div>

    @endif

</td>

    @endif
</div>
