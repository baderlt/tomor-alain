<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>{{ __('admin.login') }}</title>@vite(['resources/css/app.css','resources/js/app.js'])</head>
<body class="login-page">
<form class="login-card" method="POST" action="{{ route('admin.login.store') }}">
    @csrf
    <div class="login-logo">✦</div>
    <div class="admin-language-switcher" aria-label="{{ __('admin.language') }}">
        @foreach(['en' => 'EN', 'ar' => 'ع'] as $localeCode => $label)
            <a class="{{ app()->getLocale() === $localeCode ? 'active' : '' }}" href="{{ route('locale', $localeCode) }}" hreflang="{{ $localeCode }}">{{ $label }}</a>
        @endforeach
    </div>
    <h1>{{ __('admin.login') }}</h1>
    <p>{{ __('admin.login_help') }}</p>
    @if(session('status'))<div class="flash success">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="flash error">{{ $errors->first() }}</div>@endif
    <label>{{ __('admin.email') }}<input type="email" name="email" value="{{ old('email') }}" autocomplete="username" required autofocus></label>
    <label>{{ __('admin.password') }}<input type="password" name="password" autocomplete="current-password" required></label>
    <div class="login-options">
        <label class="checkbox"><input type="checkbox" name="remember" value="1"> {{ __('admin.remember_me') }}</label>
        <a href="{{ route('admin.password.request') }}">{{ __('admin.forgot_password') }}</a>
    </div>
    <button class="btn btn-wide">{{ __('admin.login') }}</button>
</form>
</body>
</html>
