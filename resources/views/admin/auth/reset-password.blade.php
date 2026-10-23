<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>{{ __('admin.new_password_title') }}</title>@vite(['resources/css/app.css','resources/js/app.js'])</head>
<body class="login-page">
<form class="login-card" method="POST" action="{{ route('admin.password.update') }}">
    @csrf
    <input type="hidden" name="token" value="{{ $token }}">
    <div class="login-logo">✦</div>
    <div class="admin-language-switcher" aria-label="{{ __('admin.language') }}">
        @foreach(['en' => 'EN', 'ar' => 'ع'] as $localeCode => $label)
            <a class="{{ app()->getLocale() === $localeCode ? 'active' : '' }}" href="{{ route('locale', $localeCode) }}" hreflang="{{ $localeCode }}">{{ $label }}</a>
        @endforeach
    </div>
    <h1>{{ __('admin.new_password_title') }}</h1>
    <p>{{ __('admin.new_password_help') }}</p>
    @if($errors->any())<div class="flash error">{{ $errors->first() }}</div>@endif
    <label>{{ __('admin.admin_email') }}<input type="email" name="email" value="{{ old('email', $email) }}" autocomplete="email" required autofocus></label>
    <label>{{ __('admin.new_password') }}<input type="password" name="password" autocomplete="new-password" required></label>
    <label>{{ __('admin.confirm_password') }}<input type="password" name="password_confirmation" autocomplete="new-password" required></label>
    <button class="btn btn-wide">{{ __('admin.change_password') }}</button>
    <a class="auth-back-link" href="{{ route('admin.login') }}">{{ __('admin.back_to_login') }}</a>
</form>
</body>
</html>
