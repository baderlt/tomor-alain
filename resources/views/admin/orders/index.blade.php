@extends('layouts.admin')

@section('title', __('admin.orders'))

@section('content')
<section class="admin-card">
    <form class="admin-filters" method="GET" action="{{ route('admin.orders.index') }}">
        <input name="q" value="{{ request('q') }}" placeholder="{{ __('admin.order_search_placeholder') }}">
        <select name="status">
            <option value="">{{ __('admin.all_statuses') }}</option>
            @foreach(\App\Models\Order::STATUSES as $status)
                <option value="{{ $status }}" @selected(request('status') === $status)>{{ __('admin.status_labels.'.$status) }}</option>
            @endforeach
        </select>
        <button class="btn" type="submit">{{ __('admin.filter') }}</button>
        <a class="btn btn-secondary" href="{{ route('admin.orders.index') }}">{{ __('admin.reset') }}</a>
    </form>
</section>

<section class="admin-card">
    @if($orders->isEmpty())
        <div class="admin-empty-state">
            <strong>{{ __('admin.no_orders_found') }}</strong>
            <p>{{ __('admin.new_orders_here') }}</p>
        </div>
    @else
        <div class="table-wrap responsive-table">
            <table>
                <thead>
                    <tr>
                        <th>{{ __('admin.order') }}</th>
                        <th>{{ __('admin.customer') }}</th>
                        <th>{{ __('admin.city') }}</th>
                        <th>{{ __('admin.total') }}</th>
                        <th>{{ __('admin.payment') }}</th>
                        <th>{{ __('admin.status') }}</th>
                        <th>{{ __('admin.date') }}</th>
                        <th>{{ __('admin.actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($orders as $order)
                        <tr>
                            <td data-label="{{ __('admin.order') }}">
                                <a href="{{ route('admin.orders.show', $order) }}"><strong>{{ $order->number }}</strong></a>
                                <small>{{ strtoupper($order->payment_method) }}</small>
                            </td>
                            <td data-label="{{ __('admin.customer') }}">
                                {{ $order->customer_name }}
                                <small><a href="tel:{{ $order->phone }}">{{ $order->phone }}</a></small>
                            </td>
                            <td data-label="{{ __('admin.city') }}">{{ $order->city }}</td>
                            <td data-label="{{ __('admin.total') }}"><strong>{{ number_format((float) $order->total, 2) }} {{ $order->currency }}</strong></td>
                            <td data-label="{{ __('admin.payment') }}"><span class="status status-{{ $order->payment_status }}">{{ __('admin.status_labels.'.$order->payment_status) }}</span></td>
                            <td data-label="{{ __('admin.status') }}"><span class="status status-{{ $order->status }}">{{ __('admin.status_labels.'.$order->status) }}</span></td>
                            <td data-label="{{ __('admin.date') }}">{{ $order->created_at->format('d/m/Y H:i') }}</td>
                            <td data-label="{{ __('admin.actions') }}" class="actions action-stack">
                                <a href="{{ route('admin.orders.show', $order) }}">{{ __('admin.details') }}</a>
                                <a href="{{ route('admin.orders.print', $order) }}" target="_blank" rel="noopener">{{ __('admin.invoice_print') }}</a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{ $orders->links() }}
    @endif
</section>
@endsection
