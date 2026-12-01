<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use App\Models\User;
use App\Support\MfaService;

class LoginController extends Controller
{
    public function showLogin()
    {
        return view('student.login');
    }

    public function login(Request $request, MfaService $mfaService)
    {
        $validated = $request->validate([
            'student_number' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        $student = User::where('student_number', $validated['student_number'])->first();

        if (
            $student === null
            || ! Hash::check($validated['password'], (string) $student->password_hash)
            || ! $student->isActiveAccount()
        ) {
            return back()
                ->withErrors(['login' => 'The provided credentials are invalid.'])
                ->withInput($request->only('student_number'));
        }

        $mfaService->beginChallenge(
            $request,
            'student',
            (string) $student->student_number,
            (string) $student->email,
            null,
            false,
            null,
            null,
            false
        );

        return redirect()->route('mfa.verify.show');
    }

    public function logout(Request $request)
    {
        // Capture the IDP token and client ID before invalidating the local session.
        $idpAccessToken = (string) $request->session()->get('student.idp.access_token', '');
        $idpClientId = trim((string) config('services.idp.client_id', ''));
        $idpLogoutRedirect = null;

        // Revoke the student's IDP session server-to-server. Do not follow the
        // IDP's 302 automatically: its Location is the registered Logout URL
        // (https://puptvs.com/student/login), which must be visited by the browser.
        if ($idpAccessToken !== '' && $idpClientId !== '') {
            $idpBaseUrl = rtrim((string) config('services.idp.base_url', ''), '/');
            $idpLogoutPath = (string) config('services.idp.logout_path', '/auth/logout');
            $idpTimeout = (int) config('services.idp.timeout', 15);

            if ($idpBaseUrl !== '' && $idpLogoutPath !== '') {
                try {
                    $response = \Illuminate\Support\Facades\Http::baseUrl($idpBaseUrl)
                        ->acceptJson()
                        ->asJson()
                        ->withToken($idpAccessToken)
                        ->withOptions(['allow_redirects' => false])
                        ->timeout($idpTimeout)
                        ->post($idpLogoutPath . '?client_id=' . urlencode($idpClientId), [
                            'client_id' => $idpClientId,
                        ]);

                    $location = trim((string) $response->header('Location', ''));
                    $registeredLogoutUrl = trim((string) config('services.idp.logout_url', ''));
                    $localStudentLoginUrl = route('student.login');

                    // Only honor a redirect that exactly matches the URL
                    // registered in the IDP client settings or this app's own
                    // student login route. Never trust an arbitrary IDP Location.
                    if ($response->status() === 302 && $location !== '') {
                        if (
                            ($registeredLogoutUrl !== '' && hash_equals($registeredLogoutUrl, $location))
                            || hash_equals($localStudentLoginUrl, $location)
                        ) {
                            $idpLogoutRedirect = $location;
                        } else {
                            Log::warning('Student IDP logout returned an unregistered redirect URL.', [
                                'status' => $response->status(),
                            ]);
                        }
                    }

                    Log::info('Student IDP logout request completed', [
                        'status' => $response->status(),
                        'has_registered_redirect' => $idpLogoutRedirect !== null,
                    ]);
                } catch (\Throwable $exception) {
                    // Local logout must still succeed if the IDP is unavailable.
                    Log::warning('Student IDP logout failed', [
                        'error' => $exception->getMessage(),
                    ]);
                }
            }
        }

        // Always terminate the PUPTracker session, even if IDP logout fails.
        Auth::guard('student')->logout();
        $request->session()->forget([
            'student.idp.state',
            'student.idp.state_expires_at',
            'student.idp.student_number',
            'student.idp.access_token',
            'student.idp.refresh_token',
            'student.idp.pending_subject',
            'student.idp.pending_email',
            'student.idp.pending_profile',
        ]);
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // The IDP's registered Logout URL should be the student login page.
        // Fall back to the local login route if the IDP did not return that URL.
        if ($idpLogoutRedirect !== null) {
            return redirect()->away($idpLogoutRedirect);
        }

        return redirect()->route('student.login');
    }

}