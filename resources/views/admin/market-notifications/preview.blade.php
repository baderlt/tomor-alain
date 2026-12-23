<!doctype html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer">
    <title>{{ __('market-notification-preview.title') }}</title>
    @vite('resources/css/app.css')
</head>
<body class="market-notice-page"><main class="market-notice-wrap" data-market-notice>
    @php
        $allowedEvents = ['order_confirmed', 'myfatoorah_pending_review', 'payment_failed', 'payment_cancelled', 'payment_needs_review'];
        $allowedStatuses = ['pending', 'retryable', 'processing', 'simulated', 'blocked', 'uncertain','suppressed','accepted','delivered','not_delivered'];
        $reasonLabels = [
            'recipient_missing'=>'recipient_missing', 'recipient_invalid'=>'recipient_missing', 'recipient_unavailable'=>'recipient_missing',
            'recipient_changed'=>'recipient_changed', 'transport_unavailable'=>'configuration', 'configuration'=>'configuration', 'event_obsolete'=>'event_obsolete',
            'claim_uncertain'=>'reason_uncertain', 'outcome_unknown'=>'reason_uncertain', 'unknown_outcome'=>'reason_uncertain',
            'retry_exhausted'=>'reason_retries', 'invalid_state'=>'reason_event', 'invalid_event'=>'reason_event', 'invalid_snapshot'=>'reason_event',
            'invalid_destination'=>'reason_routing', 'market_mismatch'=>'reason_routing', 'pre_accept_failure'=>'reason_preaccept',
        ];
        $masked = (string) ($noticePreview['recipient_masked'] ?? '');
        // The view accepts only a short, already-masked display value, never a phone number.
        $masked = preg_match('/^\+(?:971|974|968)[\x20\x{00A0}]*[•*]{2,8}[\x20\x{00A0}]*[0-9]{1,2}$/uD', $masked) === 1 ? $masked : null;
        $countryCode = in_array($noticePreview['country'] ?? '', ['AE','QA','OM'], true) ? $noticePreview['country'] : null;
    @endphp
    <a class="btn btn-secondary" href="{{ route('admin.orders.index', [], false) }}">{{ __('market-notification-preview.back') }}</a>
    <header class="market-notice-heading">
        <span class="admin-kicker">{{ __('market-notification-preview.kicker') }}</span>
        <h1>{{ __('market-notification-preview.title') }}</h1>
        <p>{{ __('market-notification-preview.intro') }}</p>
    </header>
    <section class="admin-card" aria-label="{{ __('market-notification-preview.order') }}">
        <dl class="market-notice-facts">
            <div><dt>{{ __('market-notification-preview.order') }}</dt><dd><bdi dir="ltr">{{ $noticePreview['number'] }}</bdi></dd></div>
            <div><dt>{{ __('market-notification-preview.market') }}</dt><dd>{{ $countryCode ? __('admin.countries.'.$countryCode) : '—' }}</dd></div>
            <div><dt>{{ __('market-notification-preview.amount') }}</dt><dd><bdi dir="ltr" data-notice-amount>{{ $noticePreview['amount'] }} {{ $noticePreview['currency'] }}</bdi></dd></div>
            <div><dt>{{ __('market-notification-preview.recipient') }}</dt><dd data-notice-recipient>@if($masked)<bdi dir="ltr">{{ $masked }}</bdi>@else{{ __('market-notification-preview.not_shown') }}@endif</dd></div>
        </dl>
    </section>
    <section class="admin-card" aria-labelledby="market-notice-events"><h2 id="market-notice-events">{{ __('market-notification-preview.events') }}</h2>
        @forelse(($noticePreview['events'] ?? []) as $row)
            @php
                $event = in_array($row['event'] ?? '', $allowedEvents, true) ? $row['event'] : 'unknown_event';
                $status = in_array($row['status'] ?? '', $allowedStatuses, true) ? $row['status'] : 'unknown_status';
                $reason = (string) ($row['reason'] ?? '');
            @endphp
            <article class="market-notice-event" data-notice-event="{{ $event }}" data-notice-state="{{ $status }}">
                <h3>{{ __('market-notification-preview.'.$event) }}</h3>
                <dl class="market-notice-facts">
                    <div><dt>{{ __('market-notification-preview.'.(($noticePreview['simulation'] ?? true) ? 'state' : 'provider_state')) }}</dt><dd>{{ __('market-notification-preview.'.(!($noticePreview['simulation'] ?? true) && in_array($status,['pending','processing','retryable'],true) ? 'provider_'.$status : $status)) }}</dd></div>
                    <div><dt>{{ __('market-notification-preview.attempts') }}</dt><dd>{{ max(0, (int) ($row['attempts'] ?? 0)) }}</dd></div>
                </dl>
                @if($reason !== '')<p>{{ __('market-notification-preview.'.($reasonLabels[$reason] ?? 'unknown_reason')) }}</p>@endif
            </article>
        @empty<p data-notice-empty>{{ __('market-notification-preview.none') }}</p>@endforelse
        <p class="market-notice-template">{{ __('market-notification-preview.'.(($noticePreview['simulation'] ?? true) ? 'template_help' : 'provider_help')) }}</p>
    </section>
</main></body></html>
