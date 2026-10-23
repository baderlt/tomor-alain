<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
<body style="margin:0;padding:28px;background:#f6f2e9;color:#171510;font-family:Arial,sans-serif;">
    <div style="max-width:640px;margin:auto;padding:28px;border:1px solid #e9e3d8;border-radius:18px;background:#fff;">
        <h1 style="margin:0 0 22px;font-size:24px;">{{ __('store.complaints_suggestions') }}</h1>
        <p><strong>{{ __('store.customer_name') }}:</strong> {{ $contactMessage->name }}</p>
        @if($contactMessage->email)<p><strong>{{ __('store.email') }}:</strong> <a href="mailto:{{ $contactMessage->email }}">{{ $contactMessage->email }}</a></p>@endif
        @if($contactMessage->phone)<p><strong>{{ __('store.phone') }}:</strong> <a href="tel:{{ $contactMessage->phone }}">{{ $contactMessage->phone }}</a></p>@endif
        @if($contactMessage->subject)<p><strong>{{ __('store.subject') }}:</strong> {{ $contactMessage->subject }}</p>@endif
        <div style="margin-top:20px;padding:18px;border-radius:12px;background:#faf7f0;white-space:pre-wrap;">{{ $contactMessage->message }}</div>
        <p style="margin:22px 0 0;"><a href="{{ route('admin.messages.show', $contactMessage) }}">{{ __('store.open_message_admin') }}</a></p>
    </div>
</body>
</html>
