@php
    $currency = $order->currency ?: __('reporting.unknown_currency');
    $adminUrl = route('admin.orders.show', $order);
    $isRtl = app()->getLocale() === 'ar';
    $textStart = $isRtl ? 'right' : 'left';
    $textEnd = $isRtl ? 'left' : 'right';
@endphp
<!doctype html>
<html lang="{{ app()->getLocale() }}" dir="{{ $isRtl ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('admin.new_order_subject', ['number' => $order->number]) }}</title>
</head>
<body style="margin:0;background:#f6f4ef;color:#24211c;font-family:Arial,Helvetica,sans-serif;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f6f4ef;padding:24px 12px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:760px;background:#ffffff;border-radius:18px;overflow:hidden;border:1px solid #ebe2d1;">
                    <tr>
                        <td style="padding:26px 28px;background:#17120a;color:#ffffff;">
                            <p style="margin:0 0 8px;color:#f6bd37;font-size:13px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;">{{ __('admin.new_order') }}</p>
                            <h1 style="margin:0;font-size:26px;line-height:1.25;">{{ $order->number }}</h1>
                            <p style="margin:8px 0 0;color:#f4ead8;">{{ $order->created_at?->format('d/m/Y H:i') }} · {{ __('admin.total') }}: {{ \App\Support\AdminOrderDisplay::amount($order->total, $order->currency) }} {{ $currency }}</p>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:24px 28px;">
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0">
                                <tr>
                                    <td style="vertical-align:top;padding:0 0 18px;">
                                        <h2 style="margin:0 0 10px;font-size:17px;">{{ __('admin.customer') }}</h2>
                                        <p style="margin:0;line-height:1.7;">
                                            <strong>{{ $order->customer_name }}</strong><br>
                                            {{ __('admin.phone') }}: {{ $order->phone }}<br>
                                            @if($order->email) {{ __('admin.email') }}: {{ $order->email }}<br>@endif
                                            {{ __('admin.city') }}: {{ $order->city }}<br>
                                            {{ __('admin.address') }}: {{ $order->address }}
                                        </p>
                                        @if($order->note)
                                            <p style="margin:12px 0 0;padding:12px;border-radius:12px;background:#fff7e5;line-height:1.6;"><strong>{{ __('admin.note') }}:</strong> {{ $order->note }}</p>
                                        @endif
                                    </td>
                                </tr>
                            </table>

                            <h2 style="margin:8px 0 12px;font-size:17px;">{{ __('admin.ordered_products') }}</h2>
                            <table width="100%" cellspacing="0" cellpadding="0" style="border-collapse:collapse;border:1px solid #eee4d2;border-radius:12px;overflow:hidden;">
                                <thead>
                                    <tr style="background:#faf7ef;">
                                        <th align="{{ $textStart }}" style="padding:12px;border-bottom:1px solid #eee4d2;font-size:12px;color:#6e6252;">{{ __('admin.product') }}</th>
                                        <th align="center" style="padding:12px;border-bottom:1px solid #eee4d2;font-size:12px;color:#6e6252;">{{ __('admin.qty') }}</th>
                                        <th align="{{ $textEnd }}" style="padding:12px;border-bottom:1px solid #eee4d2;font-size:12px;color:#6e6252;">{{ __('admin.total') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($order->items as $item)
                                        <tr>
                                            <td style="padding:13px 12px;border-bottom:1px solid #f2eadc;vertical-align:top;">
                                                <strong>{{ $item->product_name }}</strong>
                                                @if($item->variant_name)
                                                    <br><span style="color:#7a6b58;">{{ __('admin.variant') }}: {{ $item->variant_name }}</span>
                                                @endif
                                                @if($item->sku)
                                                    <br><span style="color:#9a8b77;font-size:12px;">{{ __('admin.sku') }}: {{ $item->sku }}</span>
                                                @endif
                                                <br><span style="color:#7a6b58;font-size:12px;">{{ __('admin.unit_price') }}: {{ \App\Support\AdminOrderDisplay::amount($item->unit_price, $order->currency) }} {{ $currency }}</span>
                                            </td>
                                            <td align="center" style="padding:13px 12px;border-bottom:1px solid #f2eadc;">{{ $item->quantity }}</td>
                                            <td align="{{ $textEnd }}" style="padding:13px 12px;border-bottom:1px solid #f2eadc;"><strong>{{ \App\Support\AdminOrderDisplay::amount($item->line_total, $order->currency) }} {{ $currency }}</strong></td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>

                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin-top:18px;">
                                <tr>
                                    <td align="{{ $textEnd }}">
                                        <table role="presentation" cellspacing="0" cellpadding="0" style="min-width:260px;">
                                            <tr><td style="padding:5px 0;color:#7a6b58;">{{ __('admin.subtotal') }}</td><td align="{{ $textEnd }}" style="padding:5px 0;">{{ \App\Support\AdminOrderDisplay::amount($order->subtotal, $order->currency) }} {{ $currency }}</td></tr>
                                            <tr><td style="padding:5px 0;color:#7a6b58;">{{ __('admin.shipping') }}</td><td align="{{ $textEnd }}" style="padding:5px 0;">{{ \App\Support\AdminOrderDisplay::amount($order->shipping_total, $order->currency) }} {{ $currency }}</td></tr>
                                            <tr><td style="padding:5px 0;color:#7a6b58;">{{ __('admin.discount') }}</td><td align="{{ $textEnd }}" style="padding:5px 0;">{{ \App\Support\AdminOrderDisplay::amount($order->discount_total, $order->currency) }} {{ $currency }}</td></tr>
                                            <tr><td style="padding:12px 0 0;font-size:18px;font-weight:700;border-top:1px solid #eee4d2;">{{ __('admin.total') }}</td><td align="{{ $textEnd }}" style="padding:12px 0 0;font-size:18px;font-weight:700;border-top:1px solid #eee4d2;">{{ \App\Support\AdminOrderDisplay::amount($order->total, $order->currency) }} {{ $currency }}</td></tr>
                                        </table>
                                    </td>
                                </tr>
                            </table>

                            <p style="margin:24px 0 0;">
                                <a href="{{ $adminUrl }}" style="display:inline-block;padding:13px 18px;border-radius:12px;background:#f6bd37;color:#211606;text-decoration:none;font-weight:700;">{{ __('admin.view_order_in_admin') }}</a>
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
