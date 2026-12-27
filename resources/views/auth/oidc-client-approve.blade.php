@extends('layouts.guest')

@section('title', __('auth.approve_sign_in'))

@section('content')
    <div class="card">

        <div class="card-header rd-auth-head py-3 text-center d-flex align-items-center justify-content-center">
            <a href="{{ url('/') }}" class="rd-auth-brand mb-0">
                <img src="{{ asset('assets/images/cortendesk-sm.svg') }}" alt="CortenDesk" width="60" height="60" class="rd-auth-brand-logo">
                <span class="rd-auth-brand-wordmark">Corten<span>Desk</span></span>
            </a>
        </div>

        <div class="card-body p-4">
            <div class="text-center mb-4">
                <h4 class="rd-auth-title">{{ __('auth.approve_sign_in') }}</h4>
                <p class="rd-auth-sub mb-0">{{ __('auth.client_wants_to_sign_in', ['name' => $pending->user->displayName()]) }}</p>
            </div>

            <dl class="row mb-3">
                @foreach ([
                    __('common.device') => $pending->device_name,
                    __('devices.col_id') => $pending->device_id,
                    __('common.os') => $pending->device_os,
                ] as $label => $value)
                    <dt class="col-4 text-muted fw-normal">{{ $label }}</dt>
                    <dd class="col-8 mb-1 text-break">{{ $value ?: '-' }}</dd>
                @endforeach
            </dl>

            <div class="alert alert-warning" role="alert">{{ __('auth.approve_only_if_you_started') }}</div>

            <form method="POST" action="{{ route('login.oidc.client-approve') }}">
                @csrf
                <input type="hidden" name="token" value="{{ $token }}">
                <div class="d-grid gap-2">
                    <button class="btn btn-primary" type="submit" name="decision" value="approve">
                        <i class="ri-check-line me-1"></i> {{ __('devices.approve') }}
                    </button>
                    <button class="btn btn-light" type="submit" name="decision" value="deny">
                        <i class="ri-close-line me-1"></i> {{ __('devices.reject') }}
                    </button>
                </div>
            </form>
        </div>
    </div>
@endsection
