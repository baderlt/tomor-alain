@extends('layouts.admin')

@section('title', __('admin.admin_account'))

@section('content')
<section class="editor-hero">
    <div>
        <span class="admin-kicker">{{ __('admin.security') }}</span>
        <h2>{{ __('admin.admin_account_title') }}</h2>
        <p>{{ __('admin.admin_account_help') }}</p>
    </div>
</section>

<div class="account-grid">
    <form class="admin-card admin-form account-card" method="POST" action="{{ route('admin.account.update') }}" data-safe-submit>
        @csrf
        @method('PATCH')
        <div class="card-title">
            <span>＠</span>
            <div>
                <h2>{{ __('admin.email_and_name') }}</h2>
                <p>{{ __('admin.current_password_required_help') }}</p>
            </div>
        </div>
        <div class="account-form-body">
            <label><span>{{ __('admin.admin_name') }}</span><input name="name" value="{{ old('name', $admin->name) }}" required>@error('name')<small class="field-error">{{ $message }}</small>@enderror</label>
            <label><span>{{ __('admin.admin_email') }}</span><input type="email" name="email" value="{{ old('email', $admin->email) }}" autocomplete="email" required>@error('email')<small class="field-error">{{ $message }}</small>@enderror</label>
            <label><span>{{ __('admin.current_password') }}</span><input type="password" name="current_password" autocomplete="current-password" required>@error('current_password')<small class="field-error">{{ $message }}</small>@enderror</label>
            <button class="btn" type="submit" data-submit-label="{{ __('admin.save_account') }}">{{ __('admin.save_account') }}</button>
        </div>
    </form>

    <form class="admin-card admin-form account-card" method="POST" action="{{ route('admin.account.password') }}" data-safe-submit>
        @csrf
        @method('PUT')
        <div class="card-title">
            <span>●</span>
            <div>
                <h2>{{ __('admin.change_password') }}</h2>
                <p>{{ __('admin.password_help') }}</p>
            </div>
        </div>
        <div class="account-form-body">
            <label><span>{{ __('admin.current_password') }}</span><input type="password" name="current_password" autocomplete="current-password" required>@error('current_password')<small class="field-error">{{ $message }}</small>@enderror</label>
            <label><span>{{ __('admin.new_password') }}</span><input type="password" name="password" autocomplete="new-password" required>@error('password')<small class="field-error">{{ $message }}</small>@enderror</label>
            <label><span>{{ __('admin.confirm_new_password') }}</span><input type="password" name="password_confirmation" autocomplete="new-password" required></label>
            <button class="btn" type="submit" data-submit-label="{{ __('admin.change_password') }}">{{ __('admin.change_password') }}</button>
        </div>
    </form>
</div>
@endsection
