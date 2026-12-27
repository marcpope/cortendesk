@extends('layouts.guest')

@section('title', __('auth.choose_new_password'))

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
                <h4 class="rd-auth-title">{{ __('auth.choose_new_password') }}</h4>
                <p class="rd-auth-sub">{{ __('auth.account_has_default_password', ['name' => auth()->user()->username]) }}</p>
            </div>

            @if ($errors->any())
                <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
            @endif

            <form method="POST" action="{{ route('password.change.save') }}">
                @csrf
                <div class="mb-3">
                    <label for="password" class="form-label">{{ __('common.new_password') }}</label>
                    <input type="password" id="password" name="password" class="form-control"
                           required autofocus autocomplete="new-password">
                    <div class="form-text">{{ __('common.at_least_8_characters') }}</div>
                </div>

                <div class="mb-3">
                    <label for="password_confirmation" class="form-label">{{ __('common.confirm_new_password') }}</label>
                    <input type="password" id="password_confirmation" name="password_confirmation"
                           class="form-control" required autocomplete="new-password">
                </div>

                <div class="mb-0 d-grid">
                    <button class="btn btn-primary" type="submit">
                        <i class="ri-key-2-line me-1"></i> {{ __('auth.set_password') }}
                    </button>
                </div>
            </form>

            <form method="POST" action="{{ route('logout') }}" class="rd-auth-foot">
                @csrf
                <button type="submit" class="btn btn-link p-0">{{ __('users.log_out') }}</button>
            </form>
        </div>
    </div>
@endsection
