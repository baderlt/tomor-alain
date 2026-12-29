@extends('layouts.admin')
@section('title', __('admin.messages'))

@section('content')
<section class="admin-card message-index-card">
    <div class="card-header">
        <div>
            <h2>{{ __('admin.customer_messages') }}</h2>
            <p>{{ __('admin.customer_messages_help') }}</p>
        </div>
    </div>

    @if($messages->isEmpty())
        <div class="admin-empty-state">
            <strong>{{ __('admin.no_messages') }}</strong>
            <p>{{ __('admin.messages_from_contact_page') }}</p>
        </div>
    @else
        <div class="table-wrap responsive-table">
            <table>
                <thead>
                    <tr>
                        <th>{{ __('admin.from') }}</th>
                        <th>{{ __('admin.subject') }}</th>
                        <th>{{ __('admin.status') }}</th>
                        <th>{{ __('admin.date') }}</th>
                        <th>{{ __('admin.actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($messages as $message)
                        <tr class="{{ $message->is_read ? '' : 'unread' }}">
                            <td data-label="{{ __('admin.from') }}">
                                <a href="{{ route('admin.messages.show', $message) }}"><strong>{{ $message->name }}</strong></a>
                                <small>{{ $message->email ?: $message->phone ?: __('admin.without_contact') }}</small>
                            </td>
                            <td data-label="{{ __('admin.subject') }}">{{ $message->subject ?: \Illuminate\Support\Str::limit($message->message, 70) }}</td>
                            <td data-label="{{ __('admin.status') }}"><span class="status {{ $message->is_read ? 'status-active' : 'status-pending' }}">{{ $message->is_read ? __('admin.read') : __('admin.new') }}</span></td>
                            <td data-label="{{ __('admin.date') }}">{{ $message->created_at->format('d/m/Y H:i') }}</td>
                            <td data-label="{{ __('admin.actions') }}" class="actions">
                                <a class="btn btn-secondary btn-sm" href="{{ route('admin.messages.show', $message) }}">{{ __('admin.details') }}</a>
                                <form method="POST" action="{{ route('admin.messages.destroy', $message) }}" data-confirm="{{ __('admin.confirm_delete') }}">
                                    @csrf @method('DELETE')
                                    <button class="danger" type="submit">{{ __('admin.delete') }}</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{ $messages->onEachSide(1)->links('admin.partials.pagination') }}
    @endif
</section>
@endsection
