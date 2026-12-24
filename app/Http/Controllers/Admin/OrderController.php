<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\PaymentException;
use App\Http\Controllers\Controller;
use App\Http\Requests\OrderStatusRequest;
use App\Support\AdminOrderReports;
use App\Models\Order;
use App\Services\Payments\BnplOrderActions;
use App\Services\Payments\LegacyPaymentBoundary;
use App\Services\Storefront\MarketNotifications;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class OrderController extends Controller
{
    public function index(Request $request): View
    {
        $countries = AdminOrderReports::countries();
        $countryCodes = $countries->keys()->all();
        $previewAllowed = AdminOrderReports::previewAllowed();
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:190'],
            'status' => ['nullable', Rule::in(Order::STATUSES)],
            'country' => ['nullable', Rule::in([...$countryCodes, 'unrecorded'])],
            'currency' => ['nullable', 'string', 'regex:/^[A-Z]{3}$/D'],
            'source' => ['nullable', Rule::in($previewAllowed ? ['live', 'preview'] : ['live'])],
        ]);

        $country = $filters['country'] ?? null;
        $source = $filters['source'] ?? AdminOrderReports::defaultSource();
        $base = AdminOrderReports::orders($source);
        $orders = (clone $base)
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($country === 'unrecorded' && AdminOrderReports::has('delivery_country_code'), fn ($query) => $query->whereNull('delivery_country_code'))
            ->when($country !== 'unrecorded' ? $country : null, fn ($query, $code) => $query->where('delivery_country_code', $code))
            ->when($filters['currency'] ?? null, fn ($query, $currency) => $query->where('currency', $currency))
            ->when(filled($filters['q'] ?? null), function ($query) use ($filters) {
                $search = '%'.$filters['q'].'%';
                $query->where(fn ($inner) => $inner->where('number', 'like', $search)->orWhere('phone', 'like', $search));
            })
            ->latest()->orderByDesc('id')->paginate(25)->appends($filters);

        $currencies = AdminOrderReports::currencies($base, $countries);
        return view('admin.orders.index', compact('orders', 'filters', 'countryCodes', 'currencies', 'previewAllowed', 'source'));
    }

    public function show(Order $order): View
    {
        $readOnlyPreview = LegacyPaymentBoundary::marked($order);
        abort_if($readOnlyPreview && ! AdminOrderReports::previewAllowed(), 404);
        return view('admin.orders.show', ['readOnlyPreview' => $readOnlyPreview, 'order' => $order->load(['items.product.primaryImage', 'items.variant']),
            'canPreviewMarketNotifications' => MarketNotifications::accepts($order)]);
    }

    public function print(Order $order): View
    {
        abort_if(LegacyPaymentBoundary::marked($order) && ! AdminOrderReports::previewAllowed(), 404);
        return view('admin.orders.print', ['order' => $order->load(['items.product.primaryImage', 'items.variant'])]);
    }

    public function update(OrderStatusRequest $request, Order $order, BnplOrderActions $bnpl): RedirectResponse
    {
        if (LegacyPaymentBoundary::marked($order)) {
            abort(409, __('reporting.preview_readonly')); // A simulated order must use its own audited lifecycle.
        }
        $data = $request->validated();
        if (in_array($order->payment_method, ['tabby', 'tamara'], true)) {
            try {
                $bnpl->update($order, $data['status'], $data['payment_status']);
            } catch (PaymentException $exception) {
                return back()->withErrors(['payment_status' => $exception->getMessage()]);
            }

            return back()->with('success', __('admin.saved'));
        }
        if ($data['status'] === 'confirmed' && ! $order->confirmed_at) {
            $data['confirmed_at'] = now();
        }
        $order->update($data);

        return back()->with('success', __('admin.saved'));
    }
}
