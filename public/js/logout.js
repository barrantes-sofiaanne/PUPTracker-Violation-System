document.addEventListener("DOMContentLoaded", function () {
    document
        .querySelectorAll("[data-puptracker-logout-form]")
        .forEach(function (form) {
            if (form.dataset.logoutHandlerAttached === "1") {
                return;
            }

            form.dataset.logoutHandlerAttached = "1";

            form.addEventListener("submit", async function (event) {
                if (form.dataset.logoutSubmitting === "1") {
                    event.preventDefault();
                    return;
                }

                event.preventDefault();
                form.dataset.logoutSubmitting = "1";

                // Show an accessible full-screen loading state immediately.
                // This is especially useful for Student IDP logout.
                const isStudentLogout =
                    new URL(form.action, window.location.origin).pathname ===
                    "/logout";

                showLogoutLoadingScreen(isStudentLogout);

                const submitButton = form.querySelector(
                    'button[type="submit"]',
                );

                if (submitButton) {
                    submitButton.disabled = true;
                }

                try {
                    const response = await fetch("/csrf-token", {
                        method: "GET",
                        credentials: "same-origin",
                        cache: "no-store",
                        headers: {
                            Accept: "application/json",
                            "X-Requested-With": "XMLHttpRequest",
                        },
                    });

                    if (!response.ok) {
                        throw new Error(
                            "Unable to refresh CSRF token. HTTP " +
                                response.status,
                        );
                    }

                    const data = await response.json();

                    if (!data.token) {
                        throw new Error("CSRF token was not returned.");
                    }

                    // Update this logout form's CSRF token.
                    let tokenInput = form.querySelector('input[name="_token"]');

                    if (!tokenInput) {
                        tokenInput = document.createElement("input");
                        tokenInput.type = "hidden";
                        tokenInput.name = "_token";
                        form.appendChild(tokenInput);
                    }

                    tokenInput.value = data.token;

                    // Also update the global CSRF meta token.
                    const meta = document.querySelector(
                        'meta[name="csrf-token"]',
                    );

                    if (meta) {
                        meta.setAttribute("content", data.token);
                    }

                    // Submit normally so Laravel receives a normal POST request.
                    HTMLFormElement.prototype.submit.call(form);
                } catch (error) {
                    console.error(
                        "PUPTracker logout CSRF refresh failed:",
                        error,
                    );

                    form.dataset.logoutSubmitting = "0";

                    if (submitButton) {
                        submitButton.disabled = false;
                    }

                    // Do NOT submit the potentially stale token.
                    // Reload the page so Laravel can render a fresh token.
                    window.location.reload();
                }
            });
        });
});

function showLogoutLoadingScreen(isStudentLogout = false) {
    if (document.getElementById("puptrackerLogoutLoading")) {
        return;
    }

    if (!document.getElementById("puptrackerLogoutLoadingStyles")) {
        const style = document.createElement("style");
        style.id = "puptrackerLogoutLoadingStyles";

        style.textContent = `
            #puptrackerLogoutLoading {
                position: fixed;
                inset: 0;
                z-index: 20000;
                display: flex;
                align-items: center;
                justify-content: center;
                padding: 24px;
                background: rgba(20, 17, 19, .78);
                backdrop-filter: blur(5px);
                -webkit-backdrop-filter: blur(5px);
            }

            #puptrackerLogoutLoading .logout-loading-card {
                width: min(100%, 390px);
                padding: 34px 28px;
                border-radius: 18px;
                background: #fff;
                color: #292329;
                text-align: center;
                box-shadow: 0 18px 55px rgba(0, 0, 0, .25);
            }

            #puptrackerLogoutLoading .logout-loading-spinner {
                width: 48px;
                height: 48px;
                margin: 0 auto 18px;
                border: 4px solid #eadde2;
                border-top-color: #800000;
                border-radius: 50%;
                animation: puptrackerLogoutSpin .8s linear infinite;
            }

            #puptrackerLogoutLoading h2 {
                margin: 0 0 8px;
                font-size: 1.15rem;
                font-weight: 700;
            }

            #puptrackerLogoutLoading p {
                margin: 0;
                color: #716970;
                font-size: .92rem;
                line-height: 1.5;
            }

            @keyframes puptrackerLogoutSpin {
                to {
                    transform: rotate(360deg);
                }
            }

            @media (prefers-reduced-motion: reduce) {
                #puptrackerLogoutLoading .logout-loading-spinner {
                    animation-duration: 1.8s;
                }
            }
        `;

        document.head.appendChild(style);
    }

    const overlay = document.createElement("div");
    overlay.id = "puptrackerLogoutLoading";
    overlay.setAttribute("role", "status");
    overlay.setAttribute("aria-live", "polite");

    const heading = isStudentLogout
        ? "Signing out of PUPTracker and PUP IDP..."
        : "Logging out...";

    const message = isStudentLogout
        ? "Please wait while we securely end your PUPTracker and university account sessions."
        : "Please wait while we securely end your PUPTracker session.";

    overlay.innerHTML = `
        <div class="logout-loading-card">
            <div class="logout-loading-spinner" aria-hidden="true"></div>
            <h2>${heading}</h2>
            <p>${message}</p>
        </div>
    `;

    document.body.appendChild(overlay);
}
