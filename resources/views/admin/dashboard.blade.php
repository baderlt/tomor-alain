@extends('layouts.admin')
@section('title', __('admin.dashboard'))

@section('content')
<section class="dashboard-hero">
    <div>
        <span class="admin-kicker">{{ __('admin.overview') }}</span>
        <h2>{{ __('admin.store_performance') }}</h2>
        <p>{{ __('admin.dashboard_help') }}</p>
    </div>
    <div class="dashboard-hero-metrics">
        <div><small>{{ __('admin.today') }}</small><strong>{{ $stats['today_orders'] }}</strong><span>{{ __('admin.orders_count') }}</span></div>
        <div><small>{{ __('admin.today_revenue') }}</small><strong>{{ number_format((float) $stats['today_revenue'], 2) }}</strong><span>{{ $currency }}</span></div>
    </div>
</section>

<div class="stats-grid dashboard-stats-grid">
    @foreach([
        [__('admin.orders_label'), $stats['orders'], '⌑'],
        [__('admin.pending_orders'), $stats['pending_orders'], '◷'],
        [__('admin.revenue'), number_format((float) $stats['revenue'], 2).' '.$currency, '↗'],
        [__('admin.average_order'), number_format((float) $stats['avg_order'], 2).' '.$currency, '≈'],
        [__('admin.products_count'), $stats['products'], '□'],
        [__('admin.low_stock'), $stats['low_stock'], '!'],
        [__('admin.unread_messages'), $stats['unread_messages'], '✉'],
        [__('admin.categories_count'), $stats['categories'], '◇'],
    ] as [$label, $value, $icon])
        <article class="stat-card"><span>{{ $icon }}</span><div><small>{{ $label }}</small><strong>{{ $value }}</strong></div></article>
    @endforeach
</div>

<div class="dashboard-grid">
    <section class="admin-card dashboard-chart-card">
        <div class="card-header">
            <div>
                <h2>{{ __('admin.sales_chart') }}</h2>
                <p>{{ __('admin.sales_chart_help') }}</p>
            </div>
        </div>
        <div class="sales-chart" aria-label="{{ __('admin.sales_chart_aria') }}">
            @foreach($dailySales as $day)
                @php($height = max(8, round(((float) $day['revenue'] / $maxDailyRevenue) * 100)))
                <div class="sales-chart-day">
                    <div class="sales-bar-wrap">
                        <span class="sales-bar" style="height: {{ $height }}%" title="{{ number_format((float) $day['revenue'], 2) }} {{ $currency }}"></span>
                    </div>
                    <strong>{{ number_format((float) $day['revenue'], 0) }}</strong>
                    <small>{{ $day['label'] }}</small>
                    <em>{{ $day['orders'] }} {{ __('admin.short_orders') }}</em>
                </div>
            @endforeach
        </div>
    </section>

    <section class="admin-card dashboard-status-card">
        <div class="card-header">
            <div>
                <h2>{{ __('admin.order_statuses') }}</h2>
                <p>{{ __('admin.order_statuses_help') }}</p>
            </div>
        </div>
        <div class="status-chart">
            @foreach(\App\Models\Order::STATUSES as $status)
                @php($count = (int) ($statusCounts[$status] ?? 0))
                @php($width = round(($count / $totalStatusCount) * 100))
                <div class="status-chart-row">
                    <div><span class="status status-{{ $status }}">{{ __('admin.status_labels.'.$status) }}</span><strong>{{ $count }}</strong></div>
                    <span class="status-progress"><i style="width: {{ $width }}%"></i></span>
                </div>
            @endforeach
        </div>
    </section>
</div>

<div class="dashboard-grid">
    <section class="admin-card">
        <div class="card-header"><h2>{{ __('admin.recent_orders') }}</h2><a href="{{ route('admin.orders.index') }}">{{ __('admin.view_all') }}</a></div>
        <div class="table-wrap responsive-table">
            <table>
                <thead><tr><th>{{ __('admin.order') }}</th><th>{{ __('admin.customer') }}</th><th>{{ __('admin.total') }}</th><th>{{ __('admin.status') }}</th><th>{{ __('admin.date') }}</th></tr></thead>
                <tbody>
                    @forelse($recentOrders as $order)
                        <tr>
                            <td data-label="{{ __('admin.order') }}"><a href="{{ route('admin.orders.show', $order) }}"><strong>{{ $order->number }}</strong></a></td>
                            <td data-label="{{ __('admin.customer') }}">{{ $order->customer_name }}<small>{{ $order->phone }}</small></td>
                            <td data-label="{{ __('admin.total') }}"><strong>{{ number_format((float) $order->total, 2) }} {{ $order->currency }}</strong></td>
                            <td data-label="{{ __('admin.status') }}"><span class="status status-{{ $order->status }}">{{ __('admin.status_labels.'.$order->status) }}</span></td>
                            <td data-label="{{ __('admin.date') }}">{{ $order->created_at->format('d/m/Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5">{{ __('admin.no_orders_yet') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="admin-card">
        <div class="card-header"><h2>{{ __('admin.recent_messages') }}</h2><a href="{{ route('admin.messages.index') }}">{{ __('admin.view_all') }}</a></div>
        <div class="dashboard-message-list">
            @forelse($recentMessages as $message)
                <a class="{{ $message->is_read ? '' : 'unread' }}" href="{{ route('admin.messages.show', $message) }}">
                    <span><strong>{{ $message->name }}</strong><small>{{ $message->email ?: $message->phone ?: __('admin.without_contact') }}</small></span>
                    <em>{{ $message->subject ?: \Illuminate\Support\Str::limit($message->message, 48) }}</em>
                </a>
            @empty
                <div class="admin-empty-state"><strong>{{ __('admin.no_messages') }}</strong><p>{{ __('admin.customer_requests_here') }}</p></div>
            @endforelse
        </div>
    </section>
</div>

<section class="admin-card">
    <div class="card-header">
        <div>
            <h2>{{ __('admin.top_products') }}</h2>
            <p>{{ __('admin.top_products_help') }}</p>
        </div>
    </div>
    <div class="table-wrap responsive-table">
        <table>
            <thead><tr><th>{{ __('admin.product') }}</th><th>{{ __('admin.quantity_sold') }}</th><th>{{ __('admin.revenue') }}</th></tr></thead>
            <tbody>
                @forelse($topProducts as $item)
                    <tr>
                        <td data-label="{{ __('admin.product') }}"><strong>{{ $item->product_name }}</strong></td>
                        <td data-label="{{ __('admin.quantity_sold') }}">{{ (int) $item->quantity_sold }}</td>
                        <td data-label="{{ __('admin.revenue') }}">{{ number_format((float) $item->revenue, 2) }} {{ $currency }}</td>
                    </tr>
                @empty
                    <tr><td colspan="3">{{ __('admin.no_sales_yet') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
@endsection
