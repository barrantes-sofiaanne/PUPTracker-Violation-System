@extends('layouts.auth-portal', ['title' => 'Choose Your Portal', 'portal' => 'access'])

@section('ap-content')
    <div class="ap-login ap-portal-selection">
        <span class="ap-icon" aria-hidden="true">
            <i class="bi bi-grid-1x2-fill"></i>
        </span>

        <h2 class="ap-heading">Choose Your Portal</h2>
        <p class="ap-subtitle">
            Select the module you will log in to and continue to your designated portal.
        </p>

        <div class="ap-portal-options">
            <a href="{{ route('student.login') }}" class="ap-btn" data-soft-nav data-portal-theme="student">
                <span><i class="bi bi-mortarboard-fill me-2" aria-hidden="true"></i>Student Portal</span>
                <i class="bi bi-arrow-right" aria-hidden="true"></i>
            </a>

            <a href="{{ route('security.login') }}" class="ap-btn" data-soft-nav data-portal-theme="security">
                <span><i class="bi bi-shield-fill me-2" aria-hidden="true"></i>Security Portal</span>
                <i class="bi bi-arrow-right" aria-hidden="true"></i>
            </a>

            <a href="{{ route('oss.login') }}" class="ap-btn" data-soft-nav data-portal-theme="oss">
                <span><i class="bi bi-people-fill me-2" aria-hidden="true"></i>OSS Staff Portal</span>
                <i class="bi bi-arrow-right" aria-hidden="true"></i>
            </a>

            <a href="{{ route('admin.login') }}" class="ap-btn" data-soft-nav data-portal-theme="admin">
                <span><i class="bi bi-gear-fill me-2" aria-hidden="true"></i>Administrator Portal</span>
                <i class="bi bi-arrow-right" aria-hidden="true"></i>
            </a>
        </div>

        <p class="ap-note mt-3">
            Choose the portal assigned to your account. Access is subject to your account permissions.
        </p>

        <a href="{{ route('home') }}" class="ap-back">
            <i class="bi bi-arrow-left" aria-hidden="true"></i>
            <span>Back to Home</span>
        </a>
    </div>
@endsection
