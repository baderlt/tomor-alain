@use('App\Support\AdminOrderDisplay')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    @php
        $settings = \App\Models\Setting::allCached();
        $storeName = $settings['store_name'] ?? config('app.name');
        $currency = $order->currency ?: __('reporting.unknown_currency');
        $deliveryCountry = AdminOrderDisplay::country($order->delivery_country_code);
    @endphp
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('admin.invoice') }} {{ $order->number }}</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; background: #f3f4f6; color: #111827; font-family: Arial, "Tajawal", sans-serif; }
        .print-toolbar { position: sticky; top: 0; z-index: 5; display: flex; justify-content: center; gap: 10px; padding: 12px; background: #111827; }
        .print-toolbar button, .print-toolbar a { border: 0; border-radius: 8px; padding: 10px 18px; background: #d99a16; color: #111; font-weight: 800; text-decoration: none; cursor: pointer; }
        .sheet { width: min(210mm, calc(100% - 24px)); min-height: 297mm; margin: 18px auto; padding: 12mm; background: #fff; box-shadow: 0 20px 60px rgba(15, 23, 42, .18); }
        .invoice-head { display: grid; grid-template-columns: 1fr auto; gap: 20px; align-items: start; padding-bottom: 14px; border-bottom: 3px solid #111827; }
        .brand { display: flex; gap: 12px; align-items: center; }
        .brand img { width: 58px; height: 58px; object-fit: contain; }
        .brand-mark { display: grid; place-items: center; width: 58px; height: 58px; border-radius: 16px; background: #f59e0b; color: #111; font-size: 26px; font-weight: 900; }
        h1, h2, h3, p { margin-top: 0; }
        h1 { margin-bottom: 4px; font-size: 28px; }
        h2 { margin-bottom: 8px; font-size: 17px; text-transform: uppercase; letter-spacing: .04em; }
        .invoice-meta { text-align: right; }
        [dir="rtl"] .invoice-meta { text-align: left; }
        .invoice-meta strong { display: block; font-size: 24px; }
        .barcode { margin-top: 8px; padding: 8px 10px; border: 2px solid #111827; font-family: "Courier New", monospace; font-size: 18px; letter-spacing: 2px; text-align: center; direction: ltr; }
        .grid { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-top: 16px; }
        .box { border: 2px solid #111827; border-radius: 10px; padding: 12px; }
        .box.soft { border-color: #d1d5db; }
        .info-line { display: grid; grid-template-columns: 105px 1fr; gap: 8px; padding: 5px 0; border-bottom: 1px solid #e5e7eb; }
        .info-line:last-child { border-bottom: 0; }
        .info-line span { color: #6b7280; font-size: 12px; font-weight: 800; text-transform: uppercase; }
        .info-line strong { font-size: 15px; }
        .cod-box { display: grid; place-items: center; margin-top: 16px; padding: 16px; border: 4px solid #111827; border-radius: 14px; text-align: center; }
        .cod-box span { font-size: 13px; font-weight: 800; text-transform: uppercase; }
        .cod-box strong { font-size: 34px; }
        table { width: 100%; margin-top: 16px; border-collapse: collapse; }
        th, td { padding: 9px; border: 1px solid #d1d5db; text-align: left; vertical-align: top; }
        [dir="rtl"] th, [dir="rtl"] td { text-align: right; }
        th { background: #111827; color: #fff; font-size: 12px; text-transform: uppercase; }
        td small { display: block; margin-top: 3px; color: #6b7280; }
        .totals { width: min(340px, 100%); margin: 16px 0 0 auto; border: 2px solid #111827; border-radius: 10px; overflow: hidden; }
        [dir="rtl"] .totals { margin: 16px auto 0 0; }
        .totals div { display: flex; justify-content: space-between; gap: 12px; padding: 9px 12px; border-bottom: 1px solid #d1d5db; }
        .totals div:last-child { border-bottom: 0; background: #111827; color: #fff; font-size: 18px; }
        .footer-note { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-top: 18px; }
        .signature { height: 75px; border: 1px dashed #9ca3af; border-radius: 10px; padding: 8px; color: #6b7280; }
        .compact-label { margin-top: 18px; padding: 12px; border: 3px dashed #111827; border-radius: 12px; }
        .compact-label h2 { margin-bottom: 10px; text-align: center; font-size: 20px; }
        .compact-label-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
        .compact-label .cod-box { margin-top: 10px; padding: 10px; }
        @media print {
            @page { size: A4; margin: 8mm; }
            body { background: #fff; }
            .print-toolbar { display: none; }
            .sheet { width: auto; min-height: auto; margin: 0; padding: 0; box-shadow: none; }
            a { color: inherit; text-decoration: none; }
            .box, .cod-box, .compact-label { break-inside: avoid; }
        }
        @media screen and (max-width: 760px) {
            .sheet { padding: clamp(10px, 3vw, 18px); overflow-wrap: anywhere; }
            .print-toolbar { flex-wrap: wrap; }
            .invoice-head, .grid, .footer-note, .compact-label-grid { grid-template-columns: minmax(0, 1fr); }
            .info-line { grid-template-columns: minmax(0, 105px) minmax(0, 1fr); }
            table { table-layout: fixed; }
            th, td { padding: clamp(3px, 1vw, 9px); }
            .invoice-meta { text-align: left; }
            [dir="rtl"] .invoice-meta { text-align: right; }
        }
    </style>
</head>
<body>
    <div class="print-toolbar">
        <button type="button" onclick="window.print()">{{ __('admin.print_invoice_delivery') }}</button>
        <a href="{{ route('admin.orders.show', $order) }}">{{ __('admin.back_to_orders') }}</a>
    </div>

    <main class="sheet">
        <header class="invoice-head">
            <div class="brand">
                @if(! empty($settings['logo']))
                    <img src="{{ asset('storage/'.$settings['logo']) }}" alt="{{ $storeName }}">
                @else
                    <span class="brand-mark">M</span>
                @endif
                <div>
                    <h1>{{ $storeName }}</h1>
                    <p>{{ $settings['address'] ?? '' }}</p>
                    <p>{{ $settings['phone'] ?? '' }} @if(! empty($settings['email'])) · {{ $settings['email'] }} @endif</p>
                </div>
            </div>
            <div class="invoice-meta">
                <span>{{ __('admin.invoice_delivery_note') }}</span>
                <strong>{{ $order->number }}</strong>
                <small>{{ $order->created_at->format('d/m/Y H:i') }}</small>
                <div class="barcode">{{ $order->number }}</div>
            </div>
        </header>

        <section class="grid">
            <div class="box">
                <h2>{{ __('admin.sender') }}</h2>
                <div class="info-line"><span>{{ __('admin.store') }}</span><strong>{{ $storeName }}</strong></div>
                <div class="info-line"><span>{{ __('admin.phone') }}</span><strong>{{ $settings['phone'] ?? $settings['whatsapp'] ?? '—' }}</strong></div>
                <div class="info-line"><span>{{ __('admin.address') }}</span><strong>{{ $settings['address'] ?? '—' }}</strong></div>
            </div>

            <div class="box">
                <h2>{{ __('admin.customer_delivery') }}</h2>
                <div class="info-line"><span>{{ __('admin.name') }}</span><strong>{{ $order->customer_name }}</strong></div>
                <div class="info-line"><span>{{ __('admin.phone') }}</span><strong>{{ $order->phone }}</strong></div>
                <div class="info-line"><span>{{ __('admin.delivery_country') }}</span><strong>{{ $deliveryCountry }}</strong></div>
                <div class="info-line"><span>{{ __('admin.city') }}</span><strong>{{ $order->city }}</strong></div>
                <div class="info-line"><span>{{ __('admin.address') }}</span><strong>{{ $order->address }}</strong></div>
            </div>
        </section>

        <section class="cod-box">
            <span>{{ __('admin.amount_collect_delivery') }}</span>
            <strong><bdi dir="ltr">{{ AdminOrderDisplay::amount($order->total, $currency) }} {{ $currency }}</bdi></strong>
        </section>

        <table>
            <thead>
                <tr>
                    <th>{{ __('admin.product') }}</th>
                    <th>{{ __('admin.sku') }}</th>
                    <th>{{ __('admin.qty') }}</th>
                    <th>{{ __('admin.price') }}</th>
                    <th>{{ __('admin.total') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach($order->items as $item)
                    <tr>
                        <td>
                            {{ $item->product_name }}
                            @if($item->variant_name)<small>{{ __('admin.variant') }}: {{ $item->variant_name }}</small>@endif
                        </td>
                        <td>{{ $item->sku }}</td>
                        <td>{{ $item->quantity }}</td>
                        <td>{{ AdminOrderDisplay::amount($item->unit_price, $currency) }} {{ $currency }}</td>
                        <td>{{ AdminOrderDisplay::amount($item->line_total, $currency) }} {{ $currency }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        <section class="totals">
            <div><span>{{ __('admin.subtotal') }}</span><strong>{{ AdminOrderDisplay::amount($order->subtotal, $currency) }} {{ $currency }}</strong></div>
            <div><span>{{ __('admin.shipping') }}</span><strong>{{ (float) $order->shipping_total > 0 ? AdminOrderDisplay::amount($order->shipping_total, $currency).' '.$currency : __('admin.free') }}</strong></div>
            <div><span>{{ __('admin.total_cod') }}</span><strong>{{ AdminOrderDisplay::amount($order->total, $currency) }} {{ $currency }}</strong></div>
        </section>

        <section class="footer-note">
            <div class="box soft">
                <h2>{{ __('admin.note') }}</h2>
                <p>{{ $order->note ?: __('admin.no_customer_note') }}</p>
            </div>
            <div class="signature">{{ __('admin.delivery_signature') }}</div>
        </section>

        <section class="compact-label">
            <h2>{{ __('admin.package_label') }}</h2>
            <div class="compact-label-grid">
                <div>
                    <div class="info-line"><span>{{ __('admin.order') }}</span><strong>{{ $order->number }}</strong></div>
                    <div class="info-line"><span>{{ __('admin.customer') }}</span><strong>{{ $order->customer_name }}</strong></div>
                    <div class="info-line"><span>{{ __('admin.phone') }}</span><strong>{{ $order->phone }}</strong></div>
                </div>
                <div>
                    <div class="info-line"><span>{{ __('admin.delivery_country') }}</span><strong>{{ $deliveryCountry }}</strong></div>
                    <div class="info-line"><span>{{ __('admin.city') }}</span><strong>{{ $order->city }}</strong></div>
                    <div class="info-line"><span>{{ __('admin.address') }}</span><strong>{{ $order->address }}</strong></div>
                    <div class="info-line"><span>{{ __('admin.articles') }}</span><strong>{{ $order->items->sum('quantity') }}</strong></div>
                </div>
            </div>
            <div class="cod-box">
                <span>COD</span>
                <strong><bdi dir="ltr">{{ AdminOrderDisplay::amount($order->total, $currency) }} {{ $currency }}</bdi></strong>
            </div>
        </section>
    </main>
</body>
</html>
