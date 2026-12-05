/**
 * Admin → Violations → Violation Confirmations tab.
 *
 * Handles:
 * - Review violation modal
 * - Confirm and deny form actions
 * - Supporting evidence display
 * - Evidence security events
 *
 * Uses Bootstrap's show.bs.modal event so dynamically loaded
 * violation rows are supported.
 */

document.addEventListener("DOMContentLoaded", function () {
    const routes = window.ViolationConfirmationRoutes || {};
    const confirmUrlTemplate = routes.confirm || "";
    const denyUrlTemplate = routes.deny || "";

    let currentViolationId = null;

    // =========================================================
    // SUPPORTING EVIDENCE
    // =========================================================

    function renderEvidence(evidenceRaw) {
        const container = document.getElementById("confirmModalEvidence");

        if (!container) {
            return;
        }

        let items = [];

        try {
            items = evidenceRaw ? JSON.parse(evidenceRaw) : [];
        } catch (error) {
            items = [];
        }

        if (!items.length) {
            container.innerHTML =
                '<span class="text-muted small">No evidence attached.</span>';
            return;
        }

        container.innerHTML = items
            .map(function (ev) {
                const preview = ev.is_image
                    ? '<img src="' +
                      ev.url +
                      '" alt="evidence" style="max-width:110px;max-height:90px;object-fit:cover;border-radius:6px;display:block">'
                    : '<i class="bi bi-file-earmark-pdf-fill" style="font-size:2.2rem;color:#b91c1c"></i>';

                const methodTag =
                    ev.method === "camera"
                        ? '<span class="badge text-bg-light border mt-1" title="Captured with watermark">camera</span>'
                        : '<span class="badge text-bg-light border mt-1">upload</span>';

                const wmTag = ev.watermarked
                    ? '<span class="badge text-bg-success-subtle border mt-1" title="Watermark baked into image">watermarked</span>'
                    : "";

                return (
                    '<div style="text-align:center">' +
                    '<a href="' +
                    ev.url +
                    '" target="_blank" rel="noopener" title="' +
                    ev.name +
                    '">' +
                    preview +
                    "</a>" +
                    '<div class="small text-muted mt-1" style="max-width:120px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">' +
                    (ev.code || ev.name) +
                    "</div>" +
                    '<div class="d-flex justify-content-center gap-1 flex-wrap">' +
                    methodTag +
                    wmTag +
                    "</div>" +
                    '<button type="button" class="btn btn-sm btn-outline-secondary mt-1 evidence-security-events-btn" data-events-url="' +
                    ev.events_url +
                    '" data-evidence-code="' +
                    (ev.code || ev.name) +
                    '">' +
                    '<i class="bi bi-shield-lock me-1"></i>Security Events</button>' +
                    "</div>"
                );
            })
            .join("");
    }

    // =========================================================
    // EVIDENCE SECURITY EVENTS
    // =========================================================

    const evidenceEventsModalEl = document.getElementById(
        "evidenceEventsModal",
    );

    const evidenceEventsList = document.getElementById("evidenceEventsList");

    const evidenceEventsCode = document.getElementById("evidenceEventsCode");

    const evidenceEventsEmpty = document.getElementById("evidenceEventsEmpty");

    const evidenceEventsLoading = document.getElementById(
        "evidenceEventsLoading",
    );

    function loadEvidenceEvents(eventsUrl) {
        if (!evidenceEventsModalEl) {
            return;
        }

        if (evidenceEventsList) {
            evidenceEventsList.innerHTML = "";
        }

        if (evidenceEventsCode) {
            evidenceEventsCode.textContent = "";
        }

        if (evidenceEventsLoading) {
            evidenceEventsLoading.classList.remove("d-none");
        }

        if (evidenceEventsEmpty) {
            evidenceEventsEmpty.classList.add("d-none");
        }

        fetch(eventsUrl, {
            headers: {
                Accept: "application/json",
            },
        })
            .then(function (response) {
                if (!response.ok) {
                    throw new Error("Unable to load events.");
                }

                return response.json();
            })
            .then(function (data) {
                if (evidenceEventsLoading) {
                    evidenceEventsLoading.classList.add("d-none");
                }

                if (evidenceEventsCode) {
                    evidenceEventsCode.textContent =
                        data.evidence.code +
                        " — " +
                        (data.evidence.student || "N/A");
                }

                if (!data.events || !data.events.length) {
                    if (evidenceEventsEmpty) {
                        evidenceEventsEmpty.classList.remove("d-none");
                    }

                    return;
                }

                if (evidenceEventsList) {
                    evidenceEventsList.innerHTML = data.events
                        .map(function (event) {
                            const severityIcon =
                                event.severity === "warning" ||
                                event.severity === "critical"
                                    ? '<i class="bi bi-exclamation-triangle-fill text-warning me-2"></i>'
                                    : '<i class="bi bi-info-circle-fill text-muted me-2"></i>';

                            let metaText = "";

                            if (event.meta) {
                                try {
                                    const meta = JSON.parse(event.meta);

                                    metaText = meta.detail
                                        ? " — " + meta.detail
                                        : "";
                                } catch (error) {
                                    // Ignore invalid metadata.
                                }
                            }

                            return (
                                '<li class="list-group-item d-flex align-items-start">' +
                                severityIcon +
                                '<div class="flex-grow-1">' +
                                '<div class="fw-semibold small">' +
                                event.type +
                                "</div>" +
                                '<div class="text-muted small">' +
                                (event.created_at || "") +
                                metaText +
                                "</div>" +
                                '<div class="text-muted small" style="font-size:0.75rem">' +
                                (event.ip ? "IP " + event.ip : "") +
                                (event.user_agent
                                    ? " &middot; " + event.user_agent
                                    : "") +
                                "</div>" +
                                "</div></li>"
                            );
                        })
                        .join("");
                }
            })
            .catch(function () {
                if (evidenceEventsLoading) {
                    evidenceEventsLoading.classList.add("d-none");
                }

                if (evidenceEventsEmpty) {
                    evidenceEventsEmpty.textContent =
                        "Unable to load security events.";

                    evidenceEventsEmpty.classList.remove("d-none");
                }
            });
    }

    // Delegated event handler supports dynamically inserted evidence buttons.
    document.addEventListener("click", function (event) {
        const button = event.target.closest(".evidence-security-events-btn");

        if (!button) {
            return;
        }

        const eventsUrl = button.dataset.eventsUrl;

        if (!eventsUrl || !evidenceEventsModalEl) {
            return;
        }

        const modal = bootstrap.Modal.getOrCreateInstance(
            evidenceEventsModalEl,
        );

        loadEvidenceEvents(eventsUrl);
        modal.show();
    });

    // =========================================================
    // REVIEW VIOLATION MODAL
    // =========================================================

    const violationDetailModalEl = document.getElementById(
        "violationDetailModal",
    );

    if (violationDetailModalEl) {
        violationDetailModalEl.addEventListener(
            "show.bs.modal",
            function (event) {
                // Bootstrap provides the exact Review button that opened
                // the modal, including buttons inserted after page load.
                const button = event.relatedTarget;

                if (!button) {
                    return;
                }

                currentViolationId = button.dataset.violationId || "";

                const studentEl = document.getElementById(
                    "confirmModalStudent",
                );

                const violationEl = document.getElementById(
                    "confirmModalViolation",
                );

                const offenseEl = document.getElementById(
                    "confirmModalOffense",
                );

                const dateEl = document.getElementById("confirmModalDate");

                const recordedByEl = document.getElementById(
                    "confirmModalRecordedBy",
                );

                const descriptionEl = document.getElementById(
                    "confirmModalDescription",
                );

                if (studentEl) {
                    studentEl.textContent = button.dataset.student || "-";
                }

                if (violationEl) {
                    violationEl.textContent = button.dataset.violation || "-";
                }

                if (offenseEl) {
                    offenseEl.textContent = button.dataset.offense || "—";
                }

                if (dateEl) {
                    dateEl.textContent = button.dataset.date || "-";
                }

                if (recordedByEl) {
                    recordedByEl.textContent = button.dataset.recordedBy || "-";
                }

                if (descriptionEl) {
                    descriptionEl.textContent =
                        button.dataset.description || "-";
                }

                // Set the correct confirmation endpoint.
                const confirmForm = document.getElementById(
                    "confirmViolationForm",
                );

                if (confirmForm && confirmUrlTemplate) {
                    confirmForm.action = confirmUrlTemplate.replace(
                        "__ID__",
                        currentViolationId,
                    );
                }

                // Set the correct denial endpoint.
                const denyForm = document.getElementById("denyViolationForm");

                if (denyForm && denyUrlTemplate) {
                    denyForm.action = denyUrlTemplate.replace(
                        "__ID__",
                        currentViolationId,
                    );
                }

                // Populate supporting evidence.
                renderEvidence(button.dataset.evidence || "");
            },
        );
    }

    // =========================================================
    // DENY VIOLATION MODAL
    // =========================================================

    const denyModalEl = document.getElementById("denyViolationModal");

    if (denyModalEl) {
        denyModalEl.addEventListener("show.bs.modal", function () {
            const sourceStudent = document.getElementById(
                "confirmModalStudent",
            );

            const denyStudent = document.getElementById("denyModalStudent");

            if (sourceStudent && denyStudent) {
                denyStudent.textContent = sourceStudent.textContent;
            }
        });
    }
});
