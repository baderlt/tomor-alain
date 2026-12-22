<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\OrderStatusRequest;
use App\Models\Order;
use App\Exceptions\PaymentException;
use App\Services\Payments\BnplOrderActions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class OrderController extends Controller
{
    public function index(Request $request): View
    {
        $orders = Order::query()->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('q'), fn ($q) => $q->where(fn ($inner) => $inner->where('number', 'like', '%'.$request->string('q').'%')->orWhere('phone', 'like', '%'.$request->string('q').'%')))
            ->latest()->paginate(25)->withQueryString();

        return view('admin.orders.index', compact('orders'));
    }

    public function show(Order $order): View
    {
        return view('admin.orders.show', ['order' => $order->load(['items.product.primaryImage', 'items.variant']),
            'canPreviewMarketNotifications'=>\App\Services\Storefront\MarketNotifications::accepts($order)]);
    }

    public function print(Order $order): View
    {
        return view('admin.orders.print', ['order' => $order->load(['items.product.primaryImage', 'items.variant'])]);
    }

    public function update(OrderStatusRequest $request, Order $order, BnplOrderActions $bnpl): RedirectResponse
    {
        if ($order->payment_method !== 'cod' && \App\Services\Payments\LegacyPaymentBoundary::marked($order)) {
            abort(409, __('store.payment_unavailable')); // Only verified simulator state may settle an online preview.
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
