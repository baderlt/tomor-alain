@extends('layouts.admin')
@section('title', $message->subject ?: __('admin.customer_message'))

@section('content')
<div class="page-actions message-page-actions">
    <a class="btn btn-secondary" href="{{ route('admin.messages.index') }}">← {{ __('admin.back_to_messages') }}</a>
    @if($message->email)
        <a class="btn" href="mailto:{{ $message->email }}?subject={{ rawurlencode('Re: '.($message->subject ?: __('admin.customer_message'))) }}">{{ __('admin.reply_by_email') }}</a>
    @endif
    @if($message->phone)
        <a class="btn btn-secondary" href="tel:{{ $message->phone }}">{{ __('admin.call') }}</a>
    @endif
</div>

<section class="admin-card message-detail-card">
    <div class="message-detail-head">
        <div>
            <span class="admin-kicker">{{ $message->is_read ? __('admin.message_read') : __('admin.message_new') }}</span>
            <h2>{{ $message->subject ?: __('admin.message_without_subject') }}</h2>
            <p>{{ __('admin.received_on', ['date' => $message->created_at->format('d/m/Y H:i')]) }}</p>
        </div>
        <span class="status {{ $message->is_read ? 'status-active' : 'status-pending' }}">{{ $message->is_read ? __('admin.read') : __('admin.new') }}</span>
    </div>

    <div class="message-contact-grid">
        <article><small>{{ __('admin.name') }}</small><strong>{{ $message->name }}</strong></article>
        <article><small>{{ __('admin.email') }}</small><strong>@if($message->email)<a href="mailto:{{ $message->email }}">{{ $message->email }}</a>@else — @endif</strong></article>
        <article><small>{{ __('admin.phone') }}</small><strong>@if($message->phone)<a href="tel:{{ $message->phone }}">{{ $message->phone }}</a>@else — @endif</strong></article>
        <article><small>{{ __('admin.status') }}</small><strong>{{ $message->is_read ? __('admin.read') : __('admin.new') }}</strong></article>
    </div>

    <div class="message-body">
        {!! nl2br(e($message->message)) !!}
    </div>

    <form method="POST" action="{{ route('admin.messages.destroy', $message) }}" data-confirm="{{ __('admin.confirm_delete') }}">
        @csrf @method('DELETE')
        <button class="btn btn-danger" type="submit">{{ __('admin.delete') }}</button>
    </form>
</section>
@endsection
