{{-- Security and OSS Staff share the same authentication logic but have distinct login URLs. --}}
@extends('layouts.auth-portal', [
    'title' => (($portal ?? request()->query('portal')) === 'oss' || request()->is('oss/login')) ? 'OSS Staff Portal' : 'Security Portal',
    'portal' => (($portal ?? request()->query('portal')) === 'oss' || request()->is('oss/login')) ? 'oss' : 'security',
])
@php
    $isOssPortal = ($portal ?? request()->query('portal')) === 'oss' || request()->is('oss/login');
@endphp

@section('ap-content')
    <div class="ap-login">

        <span class="ap-icon" aria-hidden="true">
            <i class="bi {{ $isOssPortal ? 'bi-people-fill' : 'bi-shield-fill-check' }}"></i>
        </span>

        <h2 class="ap-heading">
            {{ $isOssPortal ? 'OSS Staff Portal' : 'Security Portal' }}
        </h2>
        <p class="ap-subtitle">Sign in to your account.</p>

        {{-- Password-reset confirmation: the server's own message, shown only
             after a reset completed (it is flashed by the reset action). --}}
        @if(session('status'))
            <div class="ap-alert ap-alert--success" role="status">
                <i class="bi bi-check-circle-fill" aria-hidden="true"></i>
                <span>{{ session('status') }}</span>
            </div>
        @endif

        <form action="{{ $isOssPortal ? route('oss.login.post') : route('security.login.post') }}"
              method="POST"
              autocomplete="off"
              class="ap-form">

            @csrf

            {{-- The server enforces which account type this page accepts.
                 Security mode (default) rejects OSS Staff accounts, and OSS
                 mode rejects Security accounts, so a crafted POST cannot
                 cross modules. --}}
            <input type="hidden"
                   name="portal"
                   value="{{ $isOssPortal ? 'oss' : 'security' }}">

            @if($errors->has('login'))
                <div class="ap-alert" role="alert">
                    <i class="bi bi-exclamation-octagon-fill" aria-hidden="true"></i>
                    <span>{{ $errors->first('login') }}</span>
                </div>
            @endif

            @php
                $expiredReason =
                    \App\Support\Auth\SessionExpiryNotice::pullFromCurrentRequest();
            @endphp

            @if($expiredReason)
                <div class="ap-alert" role="alert">
                    <i class="bi bi-clock-history" aria-hidden="true"></i>
                    <span>{{ $expiredReason }}</span>
                </div>
            @endif

            <div class="ap-field-group">
                <label class="ap-sr" for="email">Email</label>

                <div class="ap-field @error('email') has-error @enderror">
                    <i class="bi bi-envelope ap-field-icon" aria-hidden="true"></i>
                    <input id="email"
                           type="email"
                           name="email"
                           placeholder="Email address"
                           value="{{ old('email') }}"
                           autocomplete="email"
                           required>
                </div>

                @error('email')
                    <p class="ap-field-error">{{ $message }}</p>
                @enderror
            </div>

            <div class="ap-field-group">
                <label class="ap-sr" for="password">Password</label>

                <div class="ap-field ap-field--password @error('password') has-error @enderror">
                    <i class="bi bi-lock ap-field-icon" aria-hidden="true"></i>
                    <input id="password"
                           type="password"
                           name="password"
                           placeholder="Password"
                           autocomplete="current-password"
                           required>

                    <button type="button"
                            class="ap-toggle"
                            data-toggle-password
                            aria-controls="password"
                            aria-label="Show password">
                        <i class="bi bi-eye" aria-hidden="true"></i>
                    </button>
                </div>

                @error('password')
                    <p class="ap-field-error">{{ $message }}</p>
                @enderror
            </div>

            {{-- Remember Me remains on the existing MFA verification screen. --}}

            <div class="ap-row">
                <a href="{{ route('password.request', ['guard' => 'security'] + ($isOssPortal ? ['portal' => 'oss'] : [])) }}" class="ap-link">
                    Forgot password?
                </a>
            </div>

            <button type="submit" class="ap-btn">
                <span>Sign In</span>
                <i class="bi bi-arrow-right" aria-hidden="true"></i>
            </button>
        </form>

        <a href="{{ route('login') }}"
           class="ap-back"
           data-soft-nav
           data-portal-theme="access">
            <i class="bi bi-arrow-left" aria-hidden="true"></i>
            <span>Back to portal selection</span>
        </a>

    </div>
@endsection
