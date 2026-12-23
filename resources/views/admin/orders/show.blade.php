@extends('layouts.admin')
@use('App\Support\AdminOrderDisplay')

@section('title', $order->number)

@section('content')
<div class="order-detail-page">
    <div class="order-command-bar">
        <a class="btn btn-secondary" href="{{ route('admin.orders.index') }}">← {{ __('admin.back_to_orders') }}</a>
        <div>
            @if($canPreviewMarketNotifications ?? false)
                <a class="btn btn-secondary" data-market-notice-link href="{{ route('admin.market-notifications.show', $order, false) }}">{{ __('market-notification-preview.title') }}</a>
            @endif
            <a class="btn btn-secondary" href="tel:{{ $order->phone }}"><x-admin-icon name="phone" size="18"/> {{ __('admin.call_customer') }}</a>
            <a class="btn" href="{{ route('admin.orders.print', $order) }}" target="_blank" rel="noopener"><x-admin-icon name="print" size="18"/> {{ __('admin.invoice_print') }}</a>
        </div>
    </div>

    <section class="order-hero-card">
        <div>
            <span class="admin-kicker">{{ __('admin.order') }}</span>
            <h2>{{ $order->number }}</h2>
            <p>{{ __('admin.created_on', ['date' => $order->created_at->format('d/m/Y H:i')]) }}</p>
        </div>
        <div class="order-hero-total">
            <span>{{ __('admin.amount_to_collect') }}</span>
            <strong><bdi dir="ltr">{{ AdminOrderDisplay::amount($order->total, $order->currency) }} {{ $order->currency }}</bdi></strong>
            <small>{{ strtoupper($order->payment_method) }} · {{ __('admin.status_labels.'.$order->payment_status) }}</small>
        </div>
    </section>

    <div class="order-admin-grid modern-order-grid">
        <main>
            <section class="admin-card order-card">
                <div class="card-title">
                    <span><x-admin-icon name="user" size="18"/></span>
                    <div>
                        <h2>{{ __('admin.customer_delivery') }}</h2>
                        <p>{{ __('admin.customer_delivery_help') }}</p>
                    </div>
                </div>

                <div class="customer-delivery-grid">
                    <article>
                        <small>{{ __('admin.customer') }}</small>
                        <strong>{{ $order->customer_name }}</strong>
                    </article>
                    <article>
                        <small>{{ __('admin.phone') }}</small>
                        <strong><a href="tel:{{ $order->phone }}">{{ $order->phone }}</a></strong>
                    </article>
                    <article>
                        <small>{{ __('admin.delivery_country') }}</small>
                        <strong>{{ AdminOrderDisplay::country($order->delivery_country_code) }}</strong>
                    </article>
                    <article>
                        <small>{{ __('admin.city') }}</small>
                        <strong>{{ $order->city }}</strong>
                    </article>
                    <article>
                        <small>{{ __('admin.email') }}</small>
                        <strong>{{ $order->email ?: '—' }}</strong>
                    </article>
                    <article class="wide">
                        <small>{{ __('admin.full_address') }}</small>
                        <strong>{{ $order->address }}</strong>
                    </article>
                    <article class="wide">
                        <small>{{ __('admin.customer_note') }}</small>
                        <strong>{{ $order->note ?: __('admin.no_note') }}</strong>
                    </article>
                </div>
            </section>

            <section class="admin-card order-card">
                <div class="card-title">
                    <span><x-admin-icon name="box" size="18"/></span>
                    <div>
                        <h2>{{ __('admin.ordered_products') }}</h2>
                        <p>{{ __('admin.ordered_products_help') }}</p>
                    </div>
                </div>

                <div class="order-items-list">
                    @foreach($order->items as $item)
                        @php($imagePath = $item->imagePath())
                        <article class="order-item-card">
                            <div class="admin-order-product">
                                <span class="admin-order-product-image">
                                    @if($imagePath)
                                        <img src="{{ app(\App\Services\ImageService::class)->url($imagePath, 160) }}" alt="{{ $item->product_name }}" loading="lazy" decoding="async" width="64" height="64">
                                    @else
                                        <span>{{ mb_substr($item->product_name, 0, 1) }}</span>
                                    @endif
                                </span>
                                <span>
                                    <strong>{{ $item->product_name }}</strong>
                                    @if($item->variant_name)
                                        <small>{{ __('admin.variant') }}: {{ $item->variant_name }}</small>
                                    @endif
                                    <code>{{ $item->sku }}</code>
                                </span>
                            </div>
                            <div>
                                <small>{{ __('admin.quantity') }}</small>
                                <strong>{{ $item->quantity }}</strong>
                            </div>
                            <div>
                                <small>{{ __('admin.price') }}</small>
                                <strong>{{ AdminOrderDisplay::amount($item->unit_price, $order->currency) }} {{ $order->currency }}</strong>
                            </div>
                            <div>
                                <small>{{ __('admin.total') }}</small>
                                <strong>{{ AdminOrderDisplay::amount($item->line_total, $order->currency) }} {{ $order->currency }}</strong>
                            </div>
                        </article>
                    @endforeach
                </div>

                <div class="modern-admin-totals">
                    <div><span>{{ __('admin.subtotal') }}</span><strong>{{ AdminOrderDisplay::amount($order->subtotal, $order->currency) }} {{ $order->currency }}</strong></div>
                    <div><span>{{ __('admin.shipping') }}</span><strong>{{ (float) $order->shipping_total > 0 ? AdminOrderDisplay::amount($order->shipping_total, $order->currency).' '.$order->currency : __('admin.free') }}</strong></div>
                    @if((float) $order->payment_fee_amount > 0)<div><span>{{ __('admin.payment_fee_label', ['provider' => __('store.payment_methods.'.$order->payment_method.'.name'), 'percentage' => number_format((float) $order->payment_fee_percentage, 2)]) }}</span><strong>{{ AdminOrderDisplay::amount($order->payment_fee_amount, $order->currency) }} {{ $order->currency }}</strong></div>@endif
                    <div><span>{{ __('admin.discount') }}</span><strong>{{ AdminOrderDisplay::amount($order->discount_total, $order->currency) }} {{ $order->currency }}</strong></div>
                    <div class="grand-total"><span>{{ __('admin.total') }}</span><strong>{{ AdminOrderDisplay::amount($order->total, $order->currency) }} {{ $order->currency }}</strong></div>
                </div>
            </section>
        </main>

        <aside class="order-side-panel">
            @if($readOnlyPreview)
                <p class="admin-card">{{ __('reporting.preview_readonly') }}</p>
            @else
            <form class="admin-card admin-form status-form modern-status-form" method="POST" action="{{ route('admin.orders.update', $order) }}">
                @csrf
                @method('PATCH')
                <h2><x-admin-icon name="edit" size="19"/> {{ __('admin.change_status') }}</h2>
                <p>{{ __('admin.change_status_help') }}</p>

                <label>
                    <span>{{ __('admin.order_status') }}</span>
                    <select name="status" required>
                        @foreach(\App\Models\Order::STATUSES as $status)
                            <option value="{{ $status }}" @selected(old('status', $order->status) === $status)>{{ __('admin.status_labels.'.$status) }}</option>
                        @endforeach
                    </select>
                    @error('status')<small class="field-error">{{ $message }}</small>@enderror
                </label>

                <label>
                    <span>{{ __('admin.payment_status') }}</span>
                    <select name="payment_status" required>
                        @foreach(['pending', 'paid', 'failed', 'refunded'] as $status)
                            <option value="{{ $status }}" @selected(old('payment_status', $order->payment_status) === $status)>{{ __('admin.status_labels.'.$status) }}</option>
                        @endforeach
                    </select>
                    @error('payment_status')<small class="field-error">{{ $message }}</small>@enderror
                </label>

                <button class="btn btn-wide" type="submit"><x-admin-icon name="save" size="18"/> {{ __('admin.save_status') }}</button>
            </form>
            @endif

            <section class="admin-card order-timeline-card">
                <h2><x-admin-icon name="list" size="19"/> {{ __('admin.summary') }}</h2>
                <div><span>{{ __('admin.order') }}</span><strong class="status status-{{ $order->status }}">{{ __('admin.status_labels.'.$order->status) }}</strong></div>
                <div><span>{{ __('admin.payment') }}</span><strong class="status status-{{ $order->payment_status }}">{{ __('admin.status_labels.'.$order->payment_status) }}</strong></div>
                <div><span>{{ __('admin.confirmed_at') }}</span><strong>{{ $order->confirmed_at?->format('d/m/Y H:i') ?: '—' }}</strong></div>
                <div><span>{{ __('admin.language_label') }}</span><strong>{{ strtoupper($order->locale) }}</strong></div>
            </section>

            <section class="admin-card delivery-print-card">
                <h2><x-admin-icon name="truck" size="19"/> {{ __('admin.delivery') }}</h2>
                <p>{{ __('admin.print_for_delivery_help') }}</p>
                <a class="btn btn-wide" href="{{ route('admin.orders.print', $order) }}" target="_blank" rel="noopener"><x-admin-icon name="print" size="18"/> {{ __('admin.open_print_invoice') }}</a>
            </section>
        </aside>
    </div>
</div>
@endsection
