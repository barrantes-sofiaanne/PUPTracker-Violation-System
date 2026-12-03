document.addEventListener("DOMContentLoaded", function () {
    const modalElement = document.getElementById("recordViolationModal");
    const studentStep = document.getElementById("studentStep");
    const violationStep = document.getElementById("violationStep");
    const evidenceStep = document.getElementById("evidenceStep");
    const reviewStep = document.getElementById("reviewStep");
    const nextBtn = document.getElementById("nextStep");
    const backBtn = document.getElementById("backStep");
    const saveBtn = document.getElementById("saveViolation");
    const studentIndicator = document.getElementById("studentStepIndicator");
    const violationIndicator = document.getElementById(
        "violationStepIndicator",
    );
    const evidenceIndicator = document.getElementById("evidenceStepIndicator");
    const reviewIndicator = document.getElementById("reviewStepIndicator");
    const searchBox = document.getElementById("studentSearch");
    const resultBox = document.getElementById("studentResults");
    const categorySelect = document.getElementById("violationCategory");
    const violationTypeSelect = document.getElementById("violationType");
    const evidenceInput = document.getElementById("evidenceInput");

    const securityNoticeModalEl = document.getElementById(
        "securityNoticeModal",
    );
    const securityNoticeAck = document.getElementById("securityNoticeAck");
    const securityNoticeStartBtn = document.getElementById(
        "securityNoticeStartBtn",
    );
    const securityNoticeCancelBtn = document.getElementById(
        "securityNoticeCancelBtn",
    );
    const openCameraBtn = document.getElementById("openCameraBtn");
    const cameraIdlePanel = document.getElementById("cameraIdlePanel");
    const cameraLivePanel = document.getElementById("cameraLivePanel");
    const captureReviewPanel = document.getElementById("captureReviewPanel");
    const cameraWrap = document.getElementById("cameraWrap");
    const cameraPreview = document.getElementById("cameraPreview");
    const flipCameraBtn = document.getElementById("flipCameraBtn");
    const liveWatermarkStudent = document.getElementById(
        "liveWatermarkStudent",
    );
    const liveWatermarkTime = document.getElementById("liveWatermarkTime");
    const capturePhotoBtn = document.getElementById("capturePhotoBtn");
    const closeCameraBtn = document.getElementById("closeCameraBtn");
    const retakePhotoBtn = document.getElementById("retakePhotoBtn");
    const usePhotoBtn = document.getElementById("usePhotoBtn");
    const captureReviewImg = document.getElementById("captureReviewImg");
    const captureReviewType = document.getElementById("captureReviewType");
    const captureReviewSize = document.getElementById("captureReviewSize");
    const cameraInterruptedOverlay = document.getElementById(
        "cameraInterruptedOverlay",
    );

    if (
        !modalElement ||
        !studentStep ||
        !violationStep ||
        !evidenceStep ||
        !reviewStep ||
        !nextBtn ||
        !backBtn ||
        !saveBtn ||
        !studentIndicator ||
        !violationIndicator ||
        !evidenceIndicator ||
        !reviewIndicator ||
        !searchBox ||
        !resultBox ||
        !categorySelect ||
        !violationTypeSelect ||
        !evidenceInput
    ) {
        return;
    }

    const showAlert = (icon, title, text) => {
        Swal.fire({ icon, title, text });
    };
    // ---------------------------------------------------------------
    // SMART VIOLATION DESCRIPTION
    // Generates editable descriptions from the selected violation type.
    // Supports placeholders such as {hair_color} and {uniform_item}.
    // ---------------------------------------------------------------

    const violationDescriptionTemplates = new Map();

    const descriptionFieldContainer = (() => {
        const description = document.getElementById("description");

        if (!description) return null;

        let container = document.getElementById("smartDescriptionFields");

        if (!container) {
            container = document.createElement("div");
            container.id = "smartDescriptionFields";
            container.className = "mb-3 d-none";

            description.parentElement.insertBefore(container, description);
        }

        return container;
    })();

    const formatDescriptionLabel = (key) => {
        return key
            .replace(/_/g, " ")
            .replace(/\b\w/g, (letter) => letter.toUpperCase());
    };

    const renderSmartDescriptionFields = (template) => {
        const description = document.getElementById("description");

        if (!description || !descriptionFieldContainer) return;

        descriptionFieldContainer.innerHTML = "";
        descriptionFieldContainer.classList.add("d-none");

        if (!template || typeof template !== "string") {
            description.value = "";
            return;
        }

        const placeholders = [
            ...new Set(
                [...template.matchAll(/\{\{?\s*([a-zA-Z0-9_]+)\s*\}?\}/g)].map(
                    (match) => match[1],
                ),
            ),
        ];

        if (placeholders.length === 0) {
            description.value = template;
            return;
        }

        descriptionFieldContainer.classList.remove("d-none");

        const heading = document.createElement("label");
        heading.className = "form-label fw-semibold";
        heading.textContent = "Incident Details";

        descriptionFieldContainer.appendChild(heading);

        const fieldValues = {};

        const updateGeneratedDescription = () => {
            let generatedDescription = template;

            placeholders.forEach((placeholder) => {
                const value = fieldValues[placeholder] || "";

                const pattern = new RegExp(
                    `\\{\\{?\\s*${placeholder}\\s*\\}?\\}`,
                    "g",
                );

                generatedDescription = generatedDescription.replace(
                    pattern,
                    value,
                );
            });

            description.value = generatedDescription;
            description.dispatchEvent(new Event("input", { bubbles: true }));
        };

        placeholders.forEach((key) => {
            const wrapper = document.createElement("div");
            wrapper.className = "mb-2";

            const label = document.createElement("label");
            label.className = "form-label";
            label.textContent = formatDescriptionLabel(key);

            const input = document.createElement("input");
            input.type = "text";
            input.className = "form-control";
            input.placeholder = `Enter ${formatDescriptionLabel(key).toLowerCase()}`;

            input.dataset.descriptionField = key;

            input.addEventListener("input", () => {
                fieldValues[key] = input.value.trim();
                updateGeneratedDescription();
            });

            wrapper.appendChild(label);
            wrapper.appendChild(input);

            descriptionFieldContainer.appendChild(wrapper);
        });

        description.value = template;
    };
    const stepPanels = [studentStep, violationStep, evidenceStep, reviewStep];
    const indicators = [
        studentIndicator,
        violationIndicator,
        evidenceIndicator,
        reviewIndicator,
    ];

    let currentStep = 1; // 1..4
    // Staged evidence items: { file, name, method ('camera'|'upload'),
    //   capturedAt (ISO|null), watermarked (bool), size }
    let evidenceItems = [];
    const MAX_EVIDENCE = 5;
    const MAX_FILE_BYTES = 5 * 1024 * 1024;

    // Correlate every browser-monitor event of one capture attempt to a single
    // camera/capture session (CAM-SESSION-YYYY-NNNNNN). Generated when the
    // camera portal opens and sent with each security event + on submit.
    let captureSessionId = null;

    // ------------------------------------------------------------------
    // Security event reporting (browser monitor → server).
    // These are DETECTION / DETERRENCE indicators only — never a claim that
    // a screenshot "confirmed" occurred (browsers cannot prove that).
    // ------------------------------------------------------------------
    const beginCaptureSession = () => {
        if (!captureSessionId) {
            // Best-effort unique id; the server stores it as-is. This is an
            // audit correlation key, never a security boundary.
            const d = new Date();
            const pad = (n) => String(n).padStart(2, "0");
            const stamp = `${d.getFullYear()}${pad(d.getMonth() + 1)}${pad(
                d.getDate(),
            )}${pad(d.getHours())}${pad(d.getMinutes())}${pad(
                d.getSeconds(),
            )}${String(d.getMilliseconds()).padStart(3, "0")}`;
            captureSessionId = `CAM-SESSION-${stamp}`;
        }
        return captureSessionId;
    };

    const reportSecurityEvent = (eventType, meta, severity) => {
        if (!window.ViolationRoutes || !window.ViolationRoutes.securityEvent) {
            return;
        }
        const payload = { event_type: eventType, severity: severity || "info" };
        if (captureSessionId) {
            payload.capture_session_id = captureSessionId;
        }
        if (meta && typeof meta === "object") {
            payload.meta = meta;
        }
        fetch(window.ViolationRoutes.securityEvent, {
            method: "POST",
            headers: {
                "Content-Type": "application/json",
                Accept: "application/json",
                "X-CSRF-TOKEN": document.querySelector(
                    'meta[name="csrf-token"]',
                ).content,
            },
            body: JSON.stringify(payload),
        }).catch(() => {
            // Security logging must never break the capture flow.
        });
    };

    const setStep = (stepNumber) => {
        currentStep = stepNumber;

        stepPanels.forEach(function (panel, i) {
            panel.classList.toggle("d-none", i !== stepNumber - 1);
        });

        indicators.forEach(function (ind, i) {
            // PUPTracker palette ONLY: maroon + gold. Never green/blue/purple.
            // Mirrors the Admin wizard so both modules read identically.
            //   completed -> gold
            //   current   -> maroon (strongest tone)
            //   upcoming  -> pale palette treatment
            ind.classList.remove(
                "wizard-step-completed",
                "wizard-step-current",
                "wizard-step-upcoming",
                "bg-danger",
                "bg-goldenrod",
                "bg-success",
                "bg-secondary",
            );
            if (i < stepNumber - 1) {
                ind.classList.add("wizard-step-completed");
            } else if (i === stepNumber - 1) {
                ind.classList.add("wizard-step-current");
            } else {
                ind.classList.add("wizard-step-upcoming");
            }
        });

        backBtn.classList.toggle("d-none", stepNumber === 1);
        nextBtn.classList.toggle("d-none", stepNumber === 4);
        saveBtn.classList.toggle("d-none", stepNumber !== 4);

        // Leaving the evidence step (forward or back) pauses the camera.
        if (stepNumber !== 3) {
            stopCamera();
        } else {
            updateEvidenceCount();
        }
    };

    // ------------------------------------------------------------------
    // Camera lifecycle
    // ------------------------------------------------------------------
    let cameraStream = null;
    let cameraActive = false;
    let cameraPausedByInterruption = false;
    let cameraNoticeAccepted = false;
    let capturedImageBlob = null;
    let capturedImageObjectUrl = null;
    let liveClockInterval = null;
    // Current camera facing mode: 'user' (front) or 'environment' (back).
    // Defaults to the front camera; the flip button switches between them.
    let cameraFacingMode = "user";
    // Optional explicit deviceId (when the browser exposes multiple cameras
    // that are not cleanly split into front/back via facingMode).
    let cameraDeviceId = null;
    // Guards against overlapping camera switches and stale stream application.
    let cameraSwitchInProgress = false;
    let cameraRequestToken = 0;
    // Guards against overlapping capture processing (one capture at a time).
    let captureInProgress = false;

    // readyState threshold for "the video has decoded current frame data".
    const HAVE_CURRENT_DATA =
        (typeof HTMLMediaElement !== "undefined" &&
            HTMLMediaElement.HAVE_CURRENT_DATA) ||
        2;

    const phNow = () => {
        return new Date(
            new Date().toLocaleString("en-US", { timeZone: "Asia/Manila" }),
        );
    };

    const formatPhTimestamp = (date) => {
        const d = date || new Date();
        const pad = (n) => String(n).padStart(2, "0");
        return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(
            d.getDate(),
        )} ${pad(d.getHours())}:${pad(d.getMinutes())}`;
    };

    const currentStudentNumber = () =>
        document.getElementById("selectedStudentNumber").value || "";

    /**
     * Display-only student label.
     *
     * The ACCOUNT id (user_id) is the student identity; name fields and the
     * student number are optional profile data. A missing name must therefore
     * never render as "undefined, undefined" nor block selection.
     */
    const studentDisplayName = (student) => {
        const last = String(student?.last_name ?? "").trim();
        const first = String(student?.first_name ?? "").trim();

        if (last === "" && first === "") {
            return "Name unavailable";
        }

        if (last === "") {
            return first;
        }

        return first === "" ? last : `${last}, ${first}`;
    };

    // ---------------------------------------------------------------
    // Privacy face-blur protection
    // Uses the same MediaPipe face-blur module as Admin and OSS Staff.
    // ---------------------------------------------------------------
    const getFaceBlur = () => window.PUPTrackerFaceBlur || null;

    // Forward camera/video diagnostics to the shared logger (same prefix).
    const cameraDebug = (message, data) => {
        try {
            const faceBlur = getFaceBlur();
            if (faceBlur && typeof faceBlur.logCameraDebug === "function") {
                faceBlur.logCameraDebug(message, data);
            }
        } catch (e) {
            // Diagnostic logging must never break capture.
        }
    };

    const initializePrivacyFaceBlur = async () => {
        const faceBlur = getFaceBlur();

        if (!faceBlur) {
            throw new Error(
                "The privacy face-blur module is not available. Capture is disabled.",
            );
        }

        await faceBlur.initializeFaceDetector();

        return faceBlur;
    };

    const updateLiveWatermark = () => {
        if (liveWatermarkStudent) {
            liveWatermarkStudent.textContent =
                currentStudentNumber() || "NO-STUDENT";
        }
        if (liveWatermarkTime) {
            liveWatermarkTime.textContent = formatPhTimestamp();
        }
    };

    const startLiveClock = () => {
        if (liveClockInterval) {
            clearInterval(liveClockInterval);
        }
        liveClockInterval = setInterval(updateLiveWatermark, 1000);
    };

    const stopLiveClock = () => {
        if (liveClockInterval) {
            clearInterval(liveClockInterval);
            liveClockInterval = null;
        }
    };

    const showCameraIdle = () => {
        if (cameraIdlePanel) {
            cameraIdlePanel.classList.remove("d-none");
        }
        if (cameraLivePanel) {
            cameraLivePanel.classList.add("d-none");
        }
        if (captureReviewPanel) {
            captureReviewPanel.classList.add("d-none");
        }
        if (flipCameraBtn) {
            flipCameraBtn.classList.add("d-none");
        }
    };

    const showCameraLive = () => {
        if (cameraIdlePanel) {
            cameraIdlePanel.classList.add("d-none");
        }
        if (captureReviewPanel) {
            captureReviewPanel.classList.add("d-none");
        }
        if (cameraLivePanel) {
            cameraLivePanel.classList.remove("d-none");
        }
        // The flip control is only meaningful while the stream is live.
        if (flipCameraBtn) {
            flipCameraBtn.classList.add("d-flex");
            flipCameraBtn.classList.remove("d-none");
        }
    };

    const showCaptureReview = (blob, objectUrl) => {
        if (cameraIdlePanel) {
            cameraIdlePanel.classList.add("d-none");
        }
        if (cameraLivePanel) {
            cameraLivePanel.classList.add("d-none");
        }
        if (captureReviewPanel) {
            captureReviewPanel.classList.remove("d-none");
        }
        if (captureReviewImg) {
            captureReviewImg.src = objectUrl;
        }
        if (captureReviewType) {
            captureReviewType.textContent = "JPEG";
        }
        if (captureReviewSize) {
            captureReviewSize.textContent = `${(blob.size / 1024).toFixed(0)} KB`;
        }
    };

    const resetCameraPanels = () => {
        showCameraIdle();
        if (cameraWrap) {
            cameraWrap.classList.remove("video-interrupted");
        }
        if (cameraInterruptedOverlay) {
            cameraInterruptedOverlay.classList.add("d-none");
            cameraInterruptedOverlay.classList.remove("d-flex");
        }
        if (cameraPreview) {
            cameraPreview.classList.remove("camera-obscured");
        }
    };

    // Open the security-notice modal (mandatory before camera init).
    const openSecurityNotice = () => {
        resetCameraPanels();
        // Fresh capture session for THIS portal open so every monitor event
        // (open, blur, focus, capture, abandon) is correlated together.
        beginCaptureSession();
        if (!securityNoticeModalEl || !securityNoticeAck) {
            // Modal missing — still try to start (defensive).
            startCamera();
            return;
        }
        securityNoticeAck.checked = false;
        securityNoticeStartBtn.disabled = true;
        const noticeModal = bootstrap.Modal.getOrCreateInstance(
            securityNoticeModalEl,
        );
        noticeModal.show();
        reportSecurityEvent("CAMERA_PORTAL_OPENED", null, "info");
    };

    securityNoticeAck &&
        securityNoticeAck.addEventListener("change", function () {
            securityNoticeStartBtn.disabled = !this.checked;
        });

    securityNoticeStartBtn &&
        securityNoticeStartBtn.addEventListener("click", function () {
            const noticeModal = bootstrap.Modal.getInstance(
                securityNoticeModalEl,
            );
            if (noticeModal) {
                noticeModal.hide();
            }
            cameraNoticeAccepted = true;
            reportSecurityEvent("SECURITY_NOTICE_ACCEPTED", null, "info");
            startCamera();
        });

    securityNoticeCancelBtn &&
        securityNoticeCancelBtn.addEventListener("click", function () {
            const noticeModal = bootstrap.Modal.getInstance(
                securityNoticeModalEl,
            );
            if (noticeModal) {
                noticeModal.hide();
            }
            reportSecurityEvent(
                "CAPTURE_ABANDONED",
                { stage: "notice" },
                "info",
            );
            showCameraIdle();
        });

    openCameraBtn &&
        openCameraBtn.addEventListener("click", openSecurityNotice);

    // Wait until the attached MediaStream has actually produced a decoded,
    // current video frame. This is the real readiness signal — the capture
    // button must not be enabled merely because getUserMedia() resolved or the
    // detector initialized. `requestVideoFrameCallback` (when available) gives
    // an authoritative "a frame was presented" signal; `loadeddata` /
    // `loadedmetadata` + `readyState` + non-zero dimensions are the fallback.
    const waitForVideoReady = (video, token) => {
        return new Promise((resolve, reject) => {
            const isReady = () =>
                video.readyState >= HAVE_CURRENT_DATA &&
                video.videoWidth > 0 &&
                video.videoHeight > 0;

            const superseded = () => {
                cleanup();
                reject(new Error("camera request superseded"));
            };

            const finish = () => {
                if (token !== cameraRequestToken) {
                    superseded();
                    return;
                }
                if (isReady()) {
                    cameraDebug("video ready", {
                        readyState: video.readyState,
                        videoWidth: video.videoWidth,
                        videoHeight: video.videoHeight,
                        paused: video.paused,
                        currentTime: video.currentTime,
                        hasRequestVideoFrameCallback:
                            typeof video.requestVideoFrameCallback ===
                            "function",
                    });
                    cleanup();
                    resolve();
                }
            };

            const onLoadedData = () => finish();
            const onLoadedMetadata = () => finish();
            const onFrame = () => finish();

            let frameCallbackId = null;

            // A final safety net — never the primary readiness mechanism.
            const timeoutId = setTimeout(() => {
                cleanup();
                if (token !== cameraRequestToken) {
                    reject(new Error("camera request superseded"));
                } else if (isReady()) {
                    resolve();
                } else {
                    cameraDebug("video not ready (timeout)", {
                        readyState: video.readyState,
                        videoWidth: video.videoWidth,
                        videoHeight: video.videoHeight,
                        paused: video.paused,
                    });
                    reject(new Error("Camera video frame timeout"));
                }
            }, 10000);

            const cleanup = () => {
                clearTimeout(timeoutId);
                if (
                    frameCallbackId !== null &&
                    typeof video.cancelVideoFrameCallback === "function"
                ) {
                    video.cancelVideoFrameCallback(frameCallbackId);
                }
                video.removeEventListener("loadeddata", onLoadedData);
                video.removeEventListener("loadedmetadata", onLoadedMetadata);
            };

            // Prefer the frame-presented callback to wait for a REAL decoded
            // frame from the newly attached stream.
            if (typeof video.requestVideoFrameCallback === "function") {
                frameCallbackId = video.requestVideoFrameCallback(onFrame);
            }

            video.addEventListener("loadeddata", onLoadedData);
            video.addEventListener("loadedmetadata", onLoadedMetadata);

            // Kick playback; muted autoplay should already be running.
            const playPromise = video.play ? video.play() : null;
            if (playPromise && typeof playPromise.then === "function") {
                playPromise.then(finish).catch(finish);
            }

            // Fast path: already ready (e.g. stream reused without re-attach).
            finish();
        });
    };

    // Core camera start. `deviceId` (when provided) pins an exact camera;
    // otherwise `facingMode` ('user' | 'environment') is requested as ideal.
    const startStream = (facingMode, deviceId) => {
        if (facingMode) {
            cameraFacingMode = facingMode;
        }
        // A monotonically increasing token invalidates any in-flight stream
        // request that resolves after a newer camera selection.
        const token = ++cameraRequestToken;
        showCameraLive();
        if (capturePhotoBtn) {
            capturePhotoBtn.disabled = true; // enabled only after stream is live
        }

        const videoConstraint = deviceId
            ? { deviceId: { exact: deviceId } }
            : { facingMode: { ideal: cameraFacingMode } };

        return navigator.mediaDevices
            .getUserMedia({
                video: videoConstraint,
                audio: false,
            })
            .then(async function (stream) {
                // A newer request superseded this one — discard the stale stream.
                if (token !== cameraRequestToken) {
                    stream.getTracks().forEach(function (track) {
                        track.stop();
                    });
                    return;
                }
                cameraStream = stream;
                cameraActive = true;
                cameraPausedByInterruption = false;
                cameraDeviceId = deviceId || null;
                if (cameraPreview) {
                    cameraPreview.srcObject = stream;
                }

                cameraDebug("stream acquired", {
                    facingMode: cameraFacingMode,
                    deviceIdRequested: !!deviceId,
                    settings: (() => {
                        try {
                            const t = stream.getVideoTracks()[0];
                            if (!t || typeof t.getSettings !== "function") {
                                return null;
                            }
                            const s = t.getSettings();
                            return {
                                facingMode: s.facingMode || null,
                                width: s.width || null,
                                height: s.height || null,
                                frameRate: s.frameRate || null,
                                aspectRatio: s.aspectRatio || null,
                            };
                        } catch (e) {
                            return null;
                        }
                    })(),
                });

                // ---------------------------------------------------------------
                // 1. Video readiness: wait for a decoded, current frame from the
                //    newly attached stream BEFORE enabling capture.
                // ---------------------------------------------------------------
                try {
                    await waitForVideoReady(cameraPreview, token);
                } catch (error) {
                    if (token !== cameraRequestToken) {
                        stream.getTracks().forEach(function (track) {
                            track.stop();
                        });
                        return;
                    }
                    stream.getTracks().forEach(function (track) {
                        track.stop();
                    });
                    cameraStream = null;
                    cameraActive = false;
                    if (cameraPreview) {
                        cameraPreview.srcObject = null;
                    }
                    showCameraIdle();
                    reportSecurityEvent(
                        "CAMERA_ERROR",
                        { reason: "video frame not ready" },
                        "warning",
                    );
                    showAlert(
                        "error",
                        "Camera not ready",
                        "The camera video frame could not be loaded. Please try again.",
                    );
                    return;
                }

                // ---------------------------------------------------------------
                // 2. Privacy protection MUST initialize before capture is enabled.
                // ---------------------------------------------------------------
                try {
                    await initializePrivacyFaceBlur();
                } catch (error) {
                    stream.getTracks().forEach(function (track) {
                        track.stop();
                    });
                    cameraStream = null;
                    cameraActive = false;
                    if (cameraPreview) {
                        cameraPreview.srcObject = null;
                    }
                    showCameraIdle();
                    reportSecurityEvent(
                        "CAMERA_ERROR",
                        { reason: "face blur initialization failed" },
                        "warning",
                    );
                    showAlert(
                        "error",
                        "Privacy protection unavailable",
                        "The face-blur protection could not be initialized. The photo was not captured. Please try again.",
                    );
                    return;
                }

                // Capture is enabled only after the video frame AND privacy ready.
                if (capturePhotoBtn) {
                    capturePhotoBtn.disabled = false;
                }
                updateLiveWatermark();
                startLiveClock();
                reportSecurityEvent("CAMERA_INITIALIZED", null, "info");
            })
            .catch(function (error) {
                if (token !== cameraRequestToken) {
                    return;
                }
                cameraActive = false;
                if (error && error.name === "OverconstrainedError") {
                    // The requested facingMode / device is not available here.
                    // Enumerate and pick a concrete camera.
                    reportSecurityEvent(
                        "CAMERA_ERROR",
                        { reason: String(error.name) },
                        "warning",
                    );
                    enumerateAndStartFallback();
                    return;
                }
                let reason = "Camera unavailable";
                if (error && error.name === "NotAllowedError") {
                    reason = "Permission denied";
                    reportSecurityEvent(
                        "CAMERA_PERMISSION_DENIED",
                        { reason: String(error.name) },
                        "warning",
                    );
                } else if (error && error.name === "NotFoundError") {
                    reason = "Camera hardware not found";
                    reportSecurityEvent(
                        "CAMERA_ERROR",
                        { reason: String(error.name) },
                        "warning",
                    );
                } else if (error && error.name === "NotReadableError") {
                    reason = "Camera is in use by another application";
                    reportSecurityEvent(
                        "CAMERA_ERROR",
                        { reason: String(error.name) },
                        "warning",
                    );
                } else {
                    reason = "Unable to access the camera";
                    reportSecurityEvent(
                        "CAMERA_ERROR",
                        {
                            reason: error
                                ? String(error.name || error.message)
                                : "unknown",
                        },
                        "warning",
                    );
                }
                showAlert("error", "Camera error", reason);
                showCameraIdle();
            });
    };

    // Public entry point used by the Open Camera / retake / initial flows.
    // Clears any pinned deviceId so the browser resolves via facingMode.
    const startCamera = (facingMode) => {
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            reportSecurityEvent(
                "CAMERA_ERROR",
                { reason: "API unsupported" },
                "warning",
            );
            showAlert(
                "error",
                "Camera unsupported",
                "This browser does not support camera access (getUserMedia). You can still attach a PDF document.",
            );
            showCameraIdle();
            return;
        }
        cameraDeviceId = null;
        startStream(facingMode || cameraFacingMode, null);
    };

    // Enumerate available video inputs and start with a concrete device,
    // falling back gracefully when facingMode is not honoured (e.g.
    // single-camera desktops or unusual mobile browsers). When a flip is
    // requested we rotate to the NEXT video input so the button still works on
    // devices that only expose several generic cameras without a usable
    // facingMode label.
    const enumerateAndStartFallback = () => {
        if (
            !navigator.mediaDevices ||
            !navigator.mediaDevices.enumerateDevices
        ) {
            showCameraIdle();
            return;
        }
        navigator.mediaDevices
            .enumerateDevices()
            .then(function (devices) {
                const videoInputs = devices.filter(function (device) {
                    return device.kind === "videoinput";
                });
                if (videoInputs.length === 0) {
                    showCameraIdle();
                    return;
                }
                // If we already have an active deviceId, try the next camera in
                // the list so a flip visibly switches on multi-camera devices
                // that do not expose a facingMode label.
                let preferred = null;
                if (cameraDeviceId) {
                    const currentIndex = videoInputs.findIndex(
                        function (device) {
                            return device.deviceId === cameraDeviceId;
                        },
                    );
                    const nextDevice =
                        videoInputs[(currentIndex + 1) % videoInputs.length];
                    if (nextDevice) {
                        preferred = nextDevice;
                    }
                }
                if (!preferred) {
                    // Otherwise prefer a labeled front/back match for the
                    // current facingMode, falling back to the first camera.
                    preferred =
                        videoInputs.find(function (device) {
                            return (
                                device.label &&
                                (cameraFacingMode === "environment"
                                    ? /back|rear|environment/i.test(
                                          device.label,
                                      )
                                    : /front|user/i.test(device.label))
                            );
                        }) || videoInputs[0];
                }

                const chosenDeviceId =
                    preferred && preferred.deviceId ? preferred.deviceId : null;

                if (!chosenDeviceId) {
                    showCameraIdle();
                    return;
                }

                startStream(cameraFacingMode, chosenDeviceId);
            })
            .catch(function () {
                showCameraIdle();
            });
    };

    // Stop the active video tracks without tearing down the UI panels. Used by
    // camera switching so the live preview can be re-used for the new camera.
    const stopCameraTracks = () => {
        if (cameraStream) {
            cameraStream.getTracks().forEach(function (track) {
                track.stop();
            });
            cameraStream = null;
        }
        cameraActive = false;
        cameraPausedByInterruption = false;
        if (cameraPreview) {
            cameraPreview.srcObject = null;
        }
    };

    const stopCamera = () => {
        stopLiveClock();
        // Invalidate any in-flight stream request so a stale resolution can
        // never overwrite a newer camera selection.
        cameraRequestToken += 1;
        stopCameraTracks();
        if (capturePhotoBtn) {
            capturePhotoBtn.disabled = true;
        }
        resetCameraPanels();
    };

    closeCameraBtn &&
        closeCameraBtn.addEventListener("click", function () {
            reportSecurityEvent(
                "CAPTURE_ABANDONED",
                { stage: "camera" },
                "info",
            );
            stopCamera();
        });

    // Flip between the front and back camera. `facingMode` is the authority on
    // mobile (some browsers expose incomplete device labels/ids), so we toggle
    // 'user' <-> 'environment' directly and only fall back to device
    // enumeration if the requested facing mode is not available
    // (OverconstrainedError). A single tap switches immediately.
    flipCameraBtn &&
        flipCameraBtn.addEventListener("click", function () {
            // Cannot flip while paused for a possible screen-capture /
            // interruption, or while a previous switch is still in flight.
            if (
                !cameraActive ||
                cameraPausedByInterruption ||
                cameraSwitchInProgress
            ) {
                return;
            }
            if (
                !navigator.mediaDevices ||
                !navigator.mediaDevices.getUserMedia
            ) {
                return;
            }

            const nextMode =
                cameraFacingMode === "environment" ? "user" : "environment";

            cameraSwitchInProgress = true;

            reportSecurityEvent(
                "CAMERA_FLIP",
                { from: cameraFacingMode, to: nextMode },
                "info",
            );

            // Stop the previous camera before acquiring the new one, but keep
            // the live panel visible while the switch completes.
            stopCameraTracks();

            // facingMode is the primary selection mechanism.
            cameraDeviceId = null;

            startStream(nextMode, null).finally(function () {
                cameraSwitchInProgress = false;
            });
        });

    // Interruption handling — pause capture, blur/hide the preview, log event.
    const handleInterruption = (kind, meta) => {
        const isPrtSc = kind === "prtsc";
        if (cameraActive && !cameraPausedByInterruption) {
            cameraPausedByInterruption = true;
            if (capturePhotoBtn) {
                capturePhotoBtn.disabled = true;
            }
            if (flipCameraBtn) {
                flipCameraBtn.classList.add("d-none");
                flipCameraBtn.classList.remove("d-flex");
            }
            if (cameraPreview) {
                cameraPreview.classList.add("camera-obscured");
            }
            if (cameraWrap) {
                cameraWrap.classList.add("video-interrupted");
            }
            if (cameraInterruptedOverlay) {
                cameraInterruptedOverlay.classList.remove("d-none");
                cameraInterruptedOverlay.classList.add("d-flex");
            }
        }
        // Terminology is deliberately "possible screen capture or browser
        // interruption" — NOT "screenshot confirmed".
        reportSecurityEvent(
            isPrtSc ? "PRINTSCREEN_DETECTED" : "POSSIBLE_SCREEN_CAPTURE",
            meta || {},
            "warning",
        );
    };

    const restoreAfterInterruption = () => {
        if (cameraPausedByInterruption && cameraActive) {
            cameraPausedByInterruption = false;
            if (cameraPreview) {
                cameraPreview.classList.remove("camera-obscured");
            }
            if (cameraWrap) {
                cameraWrap.classList.remove("video-interrupted");
            }
            if (cameraInterruptedOverlay) {
                cameraInterruptedOverlay.classList.add("d-none");
                cameraInterruptedOverlay.classList.remove("d-flex");
            }
            if (flipCameraBtn) {
                flipCameraBtn.classList.remove("d-none");
                flipCameraBtn.classList.add("d-flex");
            }
            // Capture re-enabled because the page is active again.
            if (capturePhotoBtn && cameraActive) {
                capturePhotoBtn.disabled = false;
            }
            reportSecurityEvent("PAGE_FOCUS_RESTORED", null, "info");
        }
    };

    // ------------------------------------------------------------------
    // Browser focus / visibility / PrintScreen monitoring
    // (DETECTION ONLY — the watermark is the primary protection.)
    // ------------------------------------------------------------------
    const onWindowBlur = () => {
        if (currentStep === 3) {
            handleInterruption("blur", { source: "window blur" });
        }
    };

    const onWindowFocus = () => {
        restoreAfterInterruption();
    };

    const onVisibilityChange = () => {
        if (currentStep !== 3) {
            return;
        }
        reportSecurityEvent(
            "PAGE_VISIBILITY_CHANGED",
            { hidden: document.hidden },
            "info",
        );
        if (document.hidden) {
            handleInterruption("visibility", {
                source: "visibilitychange hidden",
            });
        } else {
            restoreAfterInterruption();
        }
    };

    const onKeyDown = (event) => {
        if (currentStep !== 3) {
            return;
        }
        const key = event.key || "";
        const isPrintScreen = key === "PrintScreen";
        // macOS: Cmd+Shift+3 / Cmd+Shift+4 are handled by the OS; the browser
        // typically does not see them. We only catch what the browser exposes.
        const isMacShot = event.metaKey && event.shiftKey && /^[34]$/.test(key);

        if (isPrintScreen || isMacShot) {
            handleInterruption("prtsc", { key });
        }
    };

    window.addEventListener("blur", onWindowBlur);
    window.addEventListener("focus", onWindowFocus);
    document.addEventListener("visibilitychange", onVisibilityChange);
    document.addEventListener("keydown", onKeyDown);

    // ------------------------------------------------------------------
    // Active camera identification (used in the baked-in evidence watermark).
    // Reads the live MediaStreamTrack settings/capabilities instead of a
    // hardcoded "Web Camera" label.
    // ------------------------------------------------------------------
    const describeActiveCamera = () => {
        const track =
            cameraStream && cameraStream.getVideoTracks
                ? cameraStream.getVideoTracks()[0]
                : null;

        let facingMode = null;
        let label = "";

        if (track) {
            try {
                const settings = track.getSettings ? track.getSettings() : null;
                if (settings && settings.facingMode) {
                    facingMode = settings.facingMode;
                }
            } catch (e) {
                // Ignore; getSettings may be unavailable on some browsers.
            }

            if (!facingMode) {
                try {
                    const capabilities = track.getCapabilities
                        ? track.getCapabilities()
                        : null;
                    if (
                        capabilities &&
                        capabilities.facingMode &&
                        Array.isArray(capabilities.facingMode) &&
                        capabilities.facingMode.length === 1
                    ) {
                        facingMode = capabilities.facingMode[0];
                    }
                } catch (e) {
                    // Ignore; getCapabilities may be unavailable.
                }
            }

            label = (track.label || "").trim();
        }

        const isMobile = /Android|iPhone|iPad|iPod|Mobile/i.test(
            navigator.userAgent || "",
        );

        if (facingMode === "environment") {
            return "Phone Camera (Rear)";
        }
        if (facingMode === "user") {
            return isMobile ? "Phone Camera (Front)" : "Built-in Camera";
        }

        const lower = label.toLowerCase();
        if (lower) {
            if (/webcam|web camera|built-?in|integrated|facetime/.test(lower)) {
                return "Built-in Camera";
            }
            if (/usb|external|hd pro|stream|capture card/.test(lower)) {
                return "External Camera";
            }
            return label;
        }

        return "Camera (Device information unavailable)";
    };

    // ------------------------------------------------------------------
    // Canvas watermark — the watermark is BAKED into the captured image.
    // ------------------------------------------------------------------
    const drawWatermarkedCanvas = async (video) => {
        // Never fall back to stale/default dimensions: a fresh, decoded frame
        // is required before any pixels are drawn.
        if (
            video.readyState < HAVE_CURRENT_DATA ||
            !video.videoWidth ||
            !video.videoHeight
        ) {
            throw new Error("Camera frame not ready.");
        }

        const width = video.videoWidth;
        const height = video.videoHeight;

        const canvas = document.createElement("canvas");

        canvas.width = width;
        canvas.height = height;

        const ctx = canvas.getContext("2d");

        // ------------------------------------------------------------
        // 1. Draw original camera frame
        // ------------------------------------------------------------

        ctx.drawImage(video, 0, 0, width, height);

        // ------------------------------------------------------------
        // 2. Face detection + privacy blur
        // ------------------------------------------------------------

        // Strict privacy gate: the face-blur module must be present and able to
        // detect faces, otherwise capture is blocked (never silently skipped).
        const faceBlur = await initializePrivacyFaceBlur();

        // The blur function may re-sample the live video when detection needs a
        // fresh frame, so it always processes the LATEST camera frame. Dimensions
        // are re-read on each sample so a resolution change is honored.
        const sampleLatestFrame = () => {
            const w = video.videoWidth || width;
            const h = video.videoHeight || height;
            if (canvas.width !== w || canvas.height !== h) {
                canvas.width = w;
                canvas.height = h;
            }
            ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
        };

        await faceBlur.blurFacesOnCanvas(canvas, sampleLatestFrame);

        // ------------------------------------------------------------
        // 3. Professional PUPTracker watermark
        // ------------------------------------------------------------

        const timestamp = formatPhTimestamp();

        // Scale watermark based on image width.
        const scale = Math.max(0.75, Math.min(1.5, width / 1280));

        const padding = Math.round(18 * scale);

        const headerHeight = Math.round(105 * scale);

        const footerHeight = Math.round(48 * scale);

        // ------------------------------------------------------------
        // TOP HEADER
        // ------------------------------------------------------------

        ctx.save();

        ctx.fillStyle = "rgba(0, 0, 0, 0.68)";

        ctx.fillRect(0, 0, width, headerHeight);

        // ------------------------------------------------------------
        // PUPTracker title
        // ------------------------------------------------------------

        ctx.textAlign = "left";
        ctx.textBaseline = "top";

        ctx.fillStyle = "#ffffff";

        ctx.font = `bold ${Math.round(30 * scale)}px Arial, sans-serif`;

        ctx.fillText("PUPTRACKER", padding, Math.round(18 * scale));

        // ------------------------------------------------------------
        // Organization
        // ------------------------------------------------------------

        ctx.font = `${Math.round(13 * scale)}px Arial, sans-serif`;

        ctx.fillStyle = "#f5f5f5";

        ctx.fillText(
            "POLYTECHNIC UNIVERSITY OF THE PHILIPPINES",
            padding,
            Math.round(53 * scale),
        );

        ctx.fillText(
            "VIOLATION MONITORING SYSTEM",
            padding,
            Math.round(72 * scale),
        );

        // ------------------------------------------------------------
        // Header divider
        // ------------------------------------------------------------

        const dividerX = Math.round(width * 0.7);

        ctx.fillStyle = "rgba(255, 255, 255, 0.65)";

        ctx.fillRect(
            dividerX,
            Math.round(16 * scale),
            1,
            headerHeight - Math.round(32 * scale),
        );

        // ------------------------------------------------------------
        // Capture information
        // ------------------------------------------------------------

        const infoX = dividerX + Math.round(22 * scale);

        ctx.font = `${Math.round(13 * scale)}px Arial, sans-serif`;

        ctx.fillStyle = "#ffffff";

        ctx.fillText(`Captured: ${timestamp}`, infoX, Math.round(25 * scale));

        ctx.fillText(
            `Device: ${describeActiveCamera()}`,
            infoX,
            Math.round(49 * scale),
        );

        ctx.fillText("For Official Use Only", infoX, Math.round(73 * scale));

        ctx.restore();

        // ------------------------------------------------------------
        // BOTTOM FOOTER
        // ------------------------------------------------------------

        ctx.save();

        ctx.fillStyle = "rgba(128, 0, 0, 0.88)";

        ctx.fillRect(0, height - footerHeight, width, footerHeight);

        // Left footer
        ctx.textAlign = "left";
        ctx.textBaseline = "middle";

        ctx.fillStyle = "#ffffff";

        ctx.font = `bold ${Math.round(15 * scale)}px Arial, sans-serif`;

        ctx.fillText(
            "PUPTRACKER EVIDENCE RECORD",
            padding,
            height - footerHeight / 2,
        );

        // Right footer
        ctx.textAlign = "right";

        ctx.font = `${Math.round(12 * scale)}px Arial, sans-serif`;

        ctx.fillText(
            "DISCIPLINE  |  INTEGRITY  |  SERVICE",
            width - padding,
            height - footerHeight / 2,
        );

        ctx.restore();

        return canvas;
    };

    capturePhotoBtn &&
        capturePhotoBtn.addEventListener("click", async function () {
            if (!cameraActive || cameraPausedByInterruption) {
                return; // Capture disabled while inactive/paused.
            }
            if (!cameraPreview) {
                return;
            }
            // Prevent overlapping captures (double-click / rapid taps).
            if (captureInProgress) {
                return;
            }
            captureInProgress = true;
            cameraDebug("capture requested", {
                readyState: cameraPreview.readyState,
                videoWidth: cameraPreview.videoWidth,
                videoHeight: cameraPreview.videoHeight,
                paused: cameraPreview.paused,
            });
            if (capturePhotoBtn) {
                capturePhotoBtn.disabled = true;
            }

            let canvas;
            try {
                // Face blur must succeed before the image can become evidence.
                canvas = await drawWatermarkedCanvas(cameraPreview);
            } catch (error) {
                captureInProgress = false;
                if (capturePhotoBtn && cameraActive) {
                    capturePhotoBtn.disabled = false;
                }
                reportSecurityEvent(
                    "CAMERA_ERROR",
                    { reason: "face blur processing failed" },
                    "warning",
                );
                showAlert(
                    "error",
                    "Privacy protection unavailable",
                    "The face-blur protection could not process this image. The photo was not captured. Please try again.",
                );
                return;
            }

            captureInProgress = false;

            // Stop live camera while reviewing the captured photo.
            stopCamera();

            canvas.toBlob(
                function (blob) {
                    if (!blob) {
                        showAlert(
                            "error",
                            "Capture failed",
                            "Unable to encode the captured photo. Please try again.",
                        );
                        reportSecurityEvent(
                            "CAMERA_ERROR",
                            { reason: "canvas toBlob failed" },
                            "warning",
                        );
                        return;
                    }
                    capturedImageBlob = blob;
                    if (capturedImageObjectUrl) {
                        URL.revokeObjectURL(capturedImageObjectUrl);
                    }
                    capturedImageObjectUrl = URL.createObjectURL(blob);
                    showCaptureReview(blob, capturedImageObjectUrl);
                    reportSecurityEvent(
                        "EVIDENCE_CAPTURED",
                        { bytes: blob.size },
                        "info",
                    );
                },
                "image/jpeg",
                0.92,
            );
        });

    retakePhotoBtn &&
        retakePhotoBtn.addEventListener("click", function () {
            // Retake → return to live camera (security notice already accepted).
            if (capturedImageObjectUrl) {
                URL.revokeObjectURL(capturedImageObjectUrl);
                capturedImageObjectUrl = null;
            }
            capturedImageBlob = null;
            cameraDebug("retake requested");
            reportSecurityEvent(
                "CAPTURE_ABANDONED",
                { stage: "retake" },
                "info",
            );
            startCamera();
        });

    usePhotoBtn &&
        usePhotoBtn.addEventListener("click", function () {
            if (!capturedImageBlob) {
                return;
            }
            // Derive a display filename for the staged item; the actual disk
            // name is generated server-side from the evidence code.
            const capturedAt = new Date();
            const stamp = formatPhTimestamp(capturedAt).replace(/[^\d]/g, "");
            const fakeName = `EVD_${stamp}.jpg`;
            const file = new File([capturedImageBlob], fakeName, {
                type: "image/jpeg",
                lastModified: capturedAt.getTime(),
            });

            addEvidenceItem({
                file: file,
                method: "camera",
                capturedAt: capturedAt.toISOString(),
                watermarked: true,
            });

            if (capturedImageObjectUrl) {
                URL.revokeObjectURL(capturedImageObjectUrl);
                capturedImageObjectUrl = null;
            }
            capturedImageBlob = null;
            resetCameraPanels();
        });

    // ------------------------------------------------------------------
    // Staged evidence list (camera photos + secure PDF uploads)
    // ------------------------------------------------------------------
    const updateEvidenceCount = () => {
        const badge = document.getElementById("evidenceCountBadge");
        if (badge) {
            badge.textContent = `${evidenceItems.length} / ${MAX_EVIDENCE} files`;
        }
    };

    const addEvidenceItem = (item) => {
        if (evidenceItems.length >= MAX_EVIDENCE) {
            showAlert(
                "warning",
                "Too many files",
                `You may attach at most ${MAX_EVIDENCE} evidence files.`,
            );
            return;
        }
        if (item.file.size > MAX_FILE_BYTES) {
            showAlert(
                "warning",
                "File too large",
                `${item.file.name} exceeds the 5 MB limit.`,
            );
            return;
        }
        evidenceItems.push(item);
        renderEvidenceList();
        updateEvidenceCount();
    };

    const renderEvidenceList = () => {
        const container = document.getElementById("evidencePreviewList");
        if (!container) {
            return;
        }

        if (!evidenceItems.length) {
            container.innerHTML = "";
            return;
        }

        container.innerHTML = evidenceItems
            .map(function (item, index) {
                const isCamera = item.method === "camera";
                const isPdf = !isCamera && item.file.type === "application/pdf";
                const icon = isPdf
                    ? '<i class="bi bi-file-earmark-pdf" style="font-size:1.6rem;color:#b91c1c"></i>'
                    : isCamera
                      ? '<i class="bi bi-camera-fill" style="font-size:1.6rem;color:#7a0f1e"></i>'
                      : '<i class="bi bi-file-earmark-image" style="font-size:1.6rem;color:#7a0f1e"></i>';
                const tag = isCamera
                    ? '<span class="badge text-bg-light border ms-1">watermarked</span>'
                    : isPdf
                      ? '<span class="badge text-bg-light border ms-1">PDF</span>'
                      : '<span class="badge text-bg-light border ms-1">upload</span>';
                return `<div class="border rounded p-2 d-flex align-items-center gap-2" style="max-width:300px">
                    ${icon}
                    <div class="flex-grow-1">
                        <div class="small text-truncate" style="max-width:140px" title="${item.file.name}">${item.file.name}</div>
                        <div class="small text-muted">${(item.file.size / 1024).toFixed(0)} KB ${tag}</div>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-danger" data-evidence-index="${index}" aria-label="Remove">&times;</button>
                </div>`;
            })
            .join("");
    };

    // PDF / document secure upload.
    evidenceInput &&
        evidenceInput.addEventListener("change", function () {
            const incoming = Array.from(this.files || []);
            incoming.forEach(function (file) {
                addEvidenceItem({
                    file: file,
                    method: "upload",
                    capturedAt: null,
                    watermarked: false,
                });
            });
            this.value = "";
        });

    const evidenceListEl = document.getElementById("evidencePreviewList");
    if (evidenceListEl) {
        evidenceListEl.addEventListener("click", function (event) {
            const btn = event.target.closest("[data-evidence-index]");
            if (!btn) {
                return;
            }
            const index = Number(btn.dataset.evidenceIndex);
            evidenceItems.splice(index, 1);
            renderEvidenceList();
            updateEvidenceCount();
        });
    }

    // ------------------------------------------------------------------
    // Required form fields
    // ------------------------------------------------------------------
    // Elements the student-selection step WRITES to. They are required: if one
    // is missing, the Blade partial and this script have drifted apart and the
    // form can no longer populate (or submit) the student correctly.
    const STUDENT_SELECTION_FIELDS = [
        "selectedStudentId",
        "selectedStudentNumber",
        "studentNumber",
        "studentName",
        "studentProgram",
        "studentYear",
        "studentSection",
        "noStudentSelected",
        "selectedStudentInfo",
    ];

    /**
     * Report (once per interaction) any required field the rendered form is
     * missing.
     *
     * This is deliberately LOUD rather than silent: a missing field means the
     * form is genuinely broken, so the console names every absent id instead of
     * letting an opaque "Cannot set properties of null" surface somewhere else.
     */
    const reportMissingSelectionFields = () => {
        const missing = STUDENT_SELECTION_FIELDS.filter(
            (id) => !document.getElementById(id),
        );

        if (missing.length > 0) {
            console.error(
                "[record-violation] Cannot select a student: the violation form is missing required field(s) " +
                    missing.map((id) => `#${id}`).join(", ") +
                    ". The Security Blade partial and this script are out of sync.",
            );
        }

        return missing;
    };

    // ------------------------------------------------------------------
    // Reset
    // ------------------------------------------------------------------
    const resetModal = () => {
        // The modal opens before any student is selected, so this is the first
        // place a markup/script mismatch would surface. Stop here rather than
        // half-resetting a form that cannot work.
        if (reportMissingSelectionFields().length > 0) {
            return;
        }

        stopCamera();
        document.getElementById("violationForm").reset();
        violationDescriptionTemplates.clear();

        if (descriptionFieldContainer) {
            descriptionFieldContainer.innerHTML = "";
            descriptionFieldContainer.classList.add("d-none");
        }
        document.getElementById("selectedStudentNumber").value = "";
        document.getElementById("selectedStudentId").value = "";
        document.getElementById("previewCategory").textContent = "-";
        document.getElementById("previewViolationType").textContent = "-";
        document.getElementById("previewOffenseLevelDisplay").textContent = "-";
        document.getElementById("previewOffenseLevel").value = "";
        document.getElementById("previewSanction").textContent = "-";

        resultBox.innerHTML = "";
        violationTypeSelect.innerHTML =
            '<option value="">Select Category First</option>';
        violationTypeSelect.disabled = true;

        document.getElementById("selectedStudentInfo").classList.add("d-none");
        document.getElementById("noStudentSelected").classList.remove("d-none");

        evidenceItems = [];
        if (evidenceInput) {
            evidenceInput.value = "";
        }
        const evList = document.getElementById("evidencePreviewList");
        if (evList) {
            evList.innerHTML = "";
        }
        updateEvidenceCount();
        cameraNoticeAccepted = false;
        // Each modal open starts a NEW capture session.
        captureSessionId = null;
        if (capturedImageObjectUrl) {
            URL.revokeObjectURL(capturedImageObjectUrl);
            capturedImageObjectUrl = null;
        }
        capturedImageBlob = null;

        setStep(1);
    };

    // Set the violation date/time input to the current Philippine time (PHT).
    const setCurrentPhTime = () => {
        const violationDateInput = document.getElementById("violationDate");
        if (!violationDateInput) {
            return;
        }

        const now = new Date();
        const parts = new Intl.DateTimeFormat("en-CA", {
            timeZone: "Asia/Manila",
            year: "numeric",
            month: "2-digit",
            day: "2-digit",
            hour: "2-digit",
            minute: "2-digit",
            hourCycle: "h23",
        }).formatToParts(now);

        const get = (type) =>
            (parts.find((p) => p.type === type) || {}).value || "00";

        // en-CA gives YYYY-MM-DD style; build a datetime-local value.
        const value = `${get("year")}-${get("month")}-${get("day")}T${get(
            "hour",
        )}:${get("minute")}`;

        // Set the current Philippine date/time only when no date has been selected.
        if (!violationDateInput.value) {
            violationDateInput.value = value;
        }
    };

    let phTimeInterval = null;

    // Start/stop a live clock so the default time stays current while open.
    modalElement.addEventListener("show.bs.modal", function () {
        // Every open is a fresh Record Violation wizard — always begin at the
        // Student step so the Back/Next/Submit footer buttons are shown with the
        // correct visibility (they start hidden in the markup).
        setStep(1);
        setCurrentPhTime();
        if (phTimeInterval) {
            clearInterval(phTimeInterval);
        }
    });

    modalElement.addEventListener("hidden.bs.modal", function () {
        if (phTimeInterval) {
            clearInterval(phTimeInterval);
            phTimeInterval = null;
        }
        stopCamera();
    });

    const validateStep = (stepNumber) => {
        if (stepNumber === 1) {
            if (!document.getElementById("selectedStudentId").value) {
                showAlert(
                    "warning",
                    "Select a student",
                    "Choose a student before continuing.",
                );
                return false;
            }
            return true;
        }
        if (stepNumber === 2) {
            if (!violationTypeSelect.value) {
                showAlert(
                    "warning",
                    "Select a violation type",
                    "Please choose a violation type.",
                );
                return false;
            }
            if (!document.getElementById("violationDate").value) {
                showAlert(
                    "warning",
                    "Select a date",
                    "Please set the violation date & time.",
                );
                return false;
            }
            if (!document.getElementById("description").value.trim()) {
                showAlert(
                    "warning",
                    "Enter a description",
                    "Please describe the violation.",
                );
                return false;
            }
            return true;
        }
        if (stepNumber === 3) {
            if (evidenceItems.length > MAX_EVIDENCE) {
                showAlert(
                    "warning",
                    "Too many files",
                    `You may attach at most ${MAX_EVIDENCE} evidence files.`,
                );
                return false;
            }
            for (const item of evidenceItems) {
                if (item.file.size > MAX_FILE_BYTES) {
                    showAlert(
                        "warning",
                        "File too large",
                        `${item.file.name} exceeds the 5 MB limit.`,
                    );
                    return false;
                }
                const allowed = [
                    "image/jpeg",
                    "image/png",
                    "image/jpg",
                    "application/pdf",
                ];
                if (!allowed.includes(item.file.type)) {
                    showAlert(
                        "warning",
                        "Unsupported file",
                        `${item.file.name} must be a JPG, PNG, or PDF.`,
                    );
                    return false;
                }
            }
            return true;
        }
        return true;
    };

    const populateReview = () => {
        document.getElementById("reviewStudentNumber").textContent =
            document.getElementById("selectedStudentNumber").value || "-";
        document.getElementById("reviewStudentName").textContent =
            document.getElementById("studentName").value || "-";
        document.getElementById("reviewStudentProgram").textContent =
            document.getElementById("studentProgram").value || "-";
        document.getElementById("reviewStudentYear").textContent =
            document.getElementById("studentYear").value || "-";
        document.getElementById("reviewCategory").textContent =
            document.getElementById("previewCategory").textContent || "-";
        document.getElementById("reviewViolationType").textContent =
            document.getElementById("previewViolationType").textContent || "-";
        document.getElementById("reviewDate").textContent = formatReviewDate(
            document.getElementById("violationDate").value,
        );
        document.getElementById("reviewOffenseLevel").textContent =
            document.getElementById("previewOffenseLevelDisplay").textContent ||
            "-";
        document.getElementById("reviewSanction").textContent =
            document.getElementById("previewSanction").textContent || "-";
        document.getElementById("reviewDescription").textContent =
            document.getElementById("description").value.trim() || "-";

        if (evidenceItems.length) {
            const labels = evidenceItems.map(function (item) {
                return (
                    item.file.name +
                    (item.method === "camera" ? " [watermarked]" : "")
                );
            });
            document.getElementById("reviewEvidenceSummary").textContent =
                evidenceItems.length +
                " file(s) attached: " +
                labels.join(", ");
        } else {
            document.getElementById("reviewEvidenceSummary").textContent =
                "No evidence attached.";
        }
    };

    const formatReviewDate = (value) => {
        if (!value) {
            return "-";
        }
        const d = new Date(value);
        if (Number.isNaN(d.getTime())) {
            return value;
        }
        return d.toLocaleString("en-PH", {
            year: "numeric",
            month: "long",
            day: "numeric",
            hour: "numeric",
            minute: "2-digit",
            timeZone: "Asia/Manila",
        });
    };

    nextBtn.addEventListener("click", function () {
        if (!validateStep(currentStep)) {
            return;
        }
        if (currentStep === 3) {
            populateReview();
        }
        setStep(currentStep + 1);
    });

    backBtn.addEventListener("click", function () {
        if (currentStep > 1) {
            setStep(currentStep - 1);
        }
    });

    const selectStudent = (student) => {
        // An inactive PUPTracker account may not receive a NEW violation. This
        // is a UX guard only — the server re-checks status in
        // StoreViolationRequest and rejects the submission either way.
        if (student.account_active === false) {
            showAlert(
                "error",
                "Student account inactive",
                "Violation cannot be recorded because this student account is inactive.",
            );
            return;
        }

        // Stop BEFORE half-populating the form if the markup is incomplete.
        if (reportMissingSelectionFields().length > 0) {
            return;
        }

        document.getElementById("selectedStudentId").value = student.user_id;
        document.getElementById("selectedStudentNumber").value =
            student.student_number || "";
        document.getElementById("studentNumber").value =
            student.student_number || "";
        document.getElementById("studentName").value =
            studentDisplayName(student);
        document.getElementById("studentProgram").value =
            student.program?.program_name ?? "-";
        document.getElementById("studentYear").value =
            student.year?.year_name ?? "-";
        document.getElementById("studentSection").value =
            student.section?.section_name ?? "-";

        document.getElementById("noStudentSelected").classList.add("d-none");
        document
            .getElementById("selectedStudentInfo")
            .classList.remove("d-none");

        resultBox.innerHTML = "";
        searchBox.value = `${student.student_number || "No student number"} - ${studentDisplayName(student)}`;
        updateLiveWatermark();
    };

    let searchTimer;
    searchBox.addEventListener("keyup", function () {
        const keyword = this.value.trim();

        clearTimeout(searchTimer);

        if (keyword.length < 2) {
            resultBox.innerHTML = "";
            return;
        }

        searchTimer = setTimeout(() => {
            fetch(
                `${window.ViolationRoutes.searchStudent}?search=${encodeURIComponent(keyword)}`,
            )
                .then(async (response) => {
                    if (!response.ok) {
                        throw new Error("Unable to search students.");
                    }

                    return response.json();
                })
                .then((data) => {
                    resultBox.innerHTML = "";

                    if (!Array.isArray(data) || data.length === 0) {
                        resultBox.innerHTML =
                            '<div class="list-group-item text-muted">No matching students found.</div>';
                        return;
                    }

                    data.forEach((student) => {
                        const item = document.createElement("button");
                        item.type = "button";
                        item.className =
                            "list-group-item list-group-item-action";

                        // Surface an inactive account BEFORE the operator fills
                        // in the wizard. Server still refuses on submit.
                        const inactive = student.account_active === false;
                        const badge = inactive
                            ? ' <span class="admin-badge" style="background:#fdecec;color:#8a1c1c;">Inactive account — cannot record</span>'
                            : "";

                        item.innerHTML = `<strong>${student.student_number || "No student number"}</strong>${badge}<br>${studentDisplayName(student)}`;
                        item.addEventListener("click", function () {
                            selectStudent(student);
                        });
                        resultBox.appendChild(item);
                    });
                })
                .catch(() => {
                    showAlert(
                        "error",
                        "Search failed",
                        "Unable to search students right now.",
                    );
                });
        }, 250);
    });

    categorySelect.addEventListener("change", function () {
        const categoryId = this.value;

        violationTypeSelect.innerHTML = '<option value="">Loading...</option>';
        violationTypeSelect.disabled = true;

        if (!categoryId) {
            violationTypeSelect.innerHTML =
                '<option value="">Select Violation Type</option>';
            return;
        }

        fetch(
            `${window.ViolationRoutes.violationTypes}?category_id=${categoryId}`,
        )
            .then(async (response) => {
                if (!response.ok) {
                    throw new Error("Unable to load violation types.");
                }

                return response.json();
            })
            .then((types) => {
                violationTypeSelect.innerHTML =
                    '<option value="">Select Violation Type</option>';

                types.forEach((type) => {
                    const option = document.createElement("option");

                    option.value = type.violation_type_id;
                    option.textContent = type.violation_type;

                    violationDescriptionTemplates.set(
                        String(type.violation_type_id),
                        type.violation_description || "",
                    );

                    violationTypeSelect.appendChild(option);
                });

                violationTypeSelect.disabled = false;
            })
            .catch(() => {
                violationTypeSelect.innerHTML =
                    '<option value="">Unable to load</option>';
                showAlert(
                    "error",
                    "Load failed",
                    "Unable to load violation types.",
                );
            });
    });

    violationTypeSelect.addEventListener("change", function () {
        const studentNumber =
            document.getElementById("selectedStudentId").value;
        const violationTypeId = this.value;
        const descriptionTemplate =
            violationDescriptionTemplates.get(String(violationTypeId)) || "";

        renderSmartDescriptionFields(descriptionTemplate);

        if (!violationTypeId) {
            document.getElementById("description").value = "";
            return;
        }

        if (!studentNumber || !violationTypeId) {
            return;
        }

        fetch(window.ViolationRoutes.previewViolation, {
            method: "POST",
            headers: {
                "Content-Type": "application/json",
                Accept: "application/json",
                "X-CSRF-TOKEN": document.querySelector(
                    'meta[name="csrf-token"]',
                ).content,
            },
            body: JSON.stringify({
                user_id: studentNumber,
                violation_type_id: violationTypeId,
            }),
        })
            .then(async (response) => {
                const data = await response.json();

                if (!response.ok) {
                    throw new Error(
                        data.message || "Unable to preview violation details.",
                    );
                }

                return data;
            })
            .then((data) => {
                document.getElementById("previewOffenseLevel").value =
                    data.offense_level ?? "-";
                document.getElementById("previewCategory").textContent =
                    data.category ?? "-";
                document.getElementById("previewViolationType").textContent =
                    data.violation_type ?? "-";
                document.getElementById(
                    "previewOffenseLevelDisplay",
                ).textContent = data.offense_level ?? "-";
                document.getElementById("previewSanction").textContent =
                    data.sanction ?? "-";
            })
            .catch((error) => {
                showAlert("error", "Preview failed", error.message);
            });
    });

    // ------------------------------------------------------------------
    // Submit
    // ------------------------------------------------------------------
    saveBtn.addEventListener("click", function () {
        // Ignore a second click while the first request is still in flight.
        if (saveBtn.disabled) {
            return;
        }

        // Refresh violation date/time to the current Philippine time.
        setCurrentPhTime();

        const studentNumber =
            document.getElementById("selectedStudentId").value;
        const violationTypeId = document.getElementById("violationType").value;
        const violationDate = document.getElementById("violationDate").value;
        const description = document.getElementById("description").value.trim();
        const identityConfirmation = document.getElementById(
            "identityConfirmation",
        ).checked;

        if (
            !studentNumber ||
            !violationTypeId ||
            !violationDate ||
            !description
        ) {
            showAlert(
                "warning",
                "Missing required fields",
                "Complete all required fields before saving.",
            );
            return;
        }
        if (!identityConfirmation) {
            showAlert(
                "warning",
                "Identity confirmation required",
                "Please confirm that you have verified the selected student's identity before submitting the violation.",
            );
            return;
        }

        const formData = new FormData();
        formData.append("user_id", studentNumber);
        formData.append(
            "student_number",
            document.getElementById("selectedStudentNumber").value || "",
        );
        formData.append("violation_type_id", violationTypeId);
        formData.append("violation_date", violationDate);
        formData.append("description", description);
        formData.append(
            "identity_confirmation",
            identityConfirmation ? "1" : "0",
        );
        // Correlate the submitted evidence to the camera/capture session.
        if (captureSessionId) {
            formData.append("capture_session_id", captureSessionId);
        }
        evidenceItems.forEach(function (item, index) {
            formData.append("evidence[]", item.file, item.file.name);
            formData.append("capture_methods[" + index + "]", item.method);
            formData.append(
                "captured_ats[" + index + "]",
                item.capturedAt || "",
            );
            formData.append(
                "watermarked[" + index + "]",
                item.watermarked ? "1" : "0",
            );
        });

        saveBtn.disabled = true;

        // Show the processing state immediately (no artificial delay) and
        // keep it until the request settles.
        const originalSaveLabel = saveBtn.innerHTML;
        saveBtn.innerHTML =
            '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Recording Violation...';

        fetch(window.ViolationRoutes.store, {
            method: "POST",
            headers: {
                Accept: "application/json",
                "X-CSRF-TOKEN": document.querySelector(
                    'meta[name="csrf-token"]',
                ).content,
            },
            body: formData,
        })
            .then(async (response) => {
                const data = await response.json();

                if (!response.ok) {
                    throw new Error(
                        data.message || "Unable to submit violation.",
                    );
                }

                const modal = bootstrap.Modal.getInstance(modalElement);
                modal.hide();

                await Swal.fire({
                    icon: "success",
                    title: "Violation submitted for review",
                    text:
                        data.message ||
                        "The violation was sent to the administrator for confirmation.",
                });

                loadManagementTable();
            })
            .catch((error) => {
                showAlert("error", "Submit failed", error.message);
            })
            .finally(() => {
                // Restore on success AND on validation/server failure so the
                // officer can correct the form and retry.
                saveBtn.innerHTML = originalSaveLabel;
                saveBtn.disabled = false;
            });
    });

    modalElement.addEventListener("hidden.bs.modal", resetModal);

    function loadManagementTable() {
        fetch(window.location.href)
            .then((response) => response.text())
            .then((html) => {
                const parser = new DOMParser();
                const doc = parser.parseFromString(html, "text/html");
                const newTable = doc.querySelector("#managementTableContainer");
                const currentTable = document.querySelector(
                    "#managementTableContainer",
                );

                if (newTable && currentTable) {
                    currentTable.innerHTML = newTable.innerHTML;
                } else {
                    window.location.reload();
                }
            })
            .catch(() => {
                window.location.reload();
            });
    }
});
