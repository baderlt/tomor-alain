<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>{{ __('admin.forgot_password_title') }}</title>@vite(['resources/css/app.css','resources/js/app.js'])</head>
<body class="login-page">
<form class="login-card" method="POST" action="{{ route('admin.password.email') }}">
    @csrf
    <div class="login-logo">✦</div>
    <div class="admin-language-switcher" aria-label="{{ __('admin.language') }}">
        @foreach(['en' => 'EN', 'ar' => 'ع'] as $localeCode => $label)
            <a class="{{ app()->getLocale() === $localeCode ? 'active' : '' }}" href="{{ route('locale', $localeCode) }}" hreflang="{{ $localeCode }}">{{ $label }}</a>
        @endforeach
    </div>
    <h1>{{ __('admin.forgot_password_title') }}</h1>
    <p>{{ __('admin.forgot_password_help') }}</p>
    @if(session('status'))<div class="flash success">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="flash error">{{ $errors->first() }}</div>@endif
    <label>{{ __('admin.admin_email') }}<input type="email" name="email" value="{{ old('email') }}" autocomplete="email" required autofocus></label>
    <button class="btn btn-wide">{{ __('admin.send_reset_link') }}</button>
    <a class="auth-back-link" href="{{ route('admin.login') }}">{{ __('admin.back_to_login') }}</a>
</form>
</body>
</html>
