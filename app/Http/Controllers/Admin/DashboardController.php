<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\ContactMessage;
use App\Models\Country;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Services\Storefront\MarketPreview;
use App\Support\AdminOrderReports;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(Request $request): View
    {
        $today = now()->startOfDay();
        $tomorrow = $today->copy()->addDay();
        $chartStart = $today->copy()->subDays(6);
        $countries = AdminOrderReports::countries();
        $previewAllowed = AdminOrderReports::previewAllowed();
        $filters = $request->validate([
            'country' => ['nullable', Rule::in([...$countries->keys()->all(), 'unrecorded'])],
            'currency' => ['nullable', 'string', 'regex:/^[A-Z]{3}$/D'],
            'source' => ['nullable', Rule::in($previewAllowed ? ['live', 'preview'] : ['live'])],
        ]);
        $defaultSource = AdminOrderReports::defaultSource();
        $source = $filters['source'] ?? $defaultSource;
        $defaultToUae = ($source === 'preview' && $defaultSource === 'preview') || MarketPreview::publicCatalogEnabled();
        $uaeCurrency = $countries->get(Country::DEFAULT_CODE);
        $selectedCountry = $filters['country'] ?? ($defaultToUae && $uaeCurrency !== null
            && ($filters['currency'] ?? $uaeCurrency) === $uaeCurrency ? Country::DEFAULT_CODE : 'unrecorded');
        $orders = AdminOrderReports::orders($source);
        $currencies = AdminOrderReports::currencies($orders, $countries);
        $currency = $filters['currency'] ?? $countries->get($selectedCountry) ?? Setting::currencyCode();
        $currencies = $currencies->push($currency)->unique()->sort()->values();
        $orders->where('currency', $currency);
        if (AdminOrderReports::has('delivery_country_code')) {
            $selectedCountry === 'unrecorded' ? $orders->whereNull('delivery_country_code') : $orders->where('delivery_country_code', $selectedCountry);
        }
        $sales = (clone $orders)->where('status', '!=', 'cancelled');

        $dailyTotals = (clone $orders)
            ->where('created_at', '>=', $chartStart)
            ->where('created_at', '<', $tomorrow)
            ->selectRaw('DATE(created_at) AS day, COUNT(*) AS orders')
            ->selectRaw('SUM(CASE WHEN status != ? THEN total ELSE 0 END) AS revenue', ['cancelled'])
            ->groupByRaw('DATE(created_at)')
            ->toBase()->get()->keyBy('day');
        $dailySales = collect(range(0, 6))->map(function (int $offset) use ($chartStart, $dailyTotals) {
            $date = $chartStart->copy()->addDays($offset);
            $day = $dailyTotals->get($date->toDateString());

            return [
                'label' => $date->translatedFormat('d M'),
                'date' => $date->toDateString(),
                'orders' => (int) ($day->orders ?? 0),
                'revenue' => $day->revenue ?? 0,
            ];
        });
        $maxDailyRevenue = max(1, (float) $dailySales->max(fn (array $day) => (float) $day['revenue']));
        $statusCounts = (clone $orders)
            ->select('status')->selectRaw('COUNT(*) AS order_count')
            ->groupBy('status')
            ->pluck('order_count', 'status');
        $totalStatusCount = max(1, (int) $statusCounts->sum());
        $todayOrders = (clone $orders)->where('created_at', '>=', $today)->where('created_at', '<', $tomorrow);
        $salesTotals = (clone $sales)
            ->selectRaw('SUM(total) AS revenue, AVG(total) AS average_order')
            ->selectRaw('SUM(CASE WHEN created_at >= ? AND created_at < ? THEN total ELSE 0 END) AS today_revenue',
                [$today, $tomorrow])
            ->toBase()->first();

        return view('admin.dashboard', [
            'stats' => [
                'orders' => (int) $statusCounts->sum(),
                'pending_orders' => (int) ($statusCounts['pending'] ?? 0),
                'revenue' => $salesTotals->revenue ?? 0,
                'today_orders' => $todayOrders->count(),
                'today_revenue' => $salesTotals->today_revenue ?? 0,
                'avg_order' => $salesTotals->average_order ?? 0,
                'delivered_orders' => (int) ($statusCounts['delivered'] ?? 0),
                'cancelled_orders' => (int) ($statusCounts['cancelled'] ?? 0),
                'products' => Product::count(),
                'low_stock' => Product::where('has_variants', false)->where('stock', '<=', 5)->count()
                    + ProductVariant::where('stock', '<=', 5)->count(),
                'categories' => Category::count(),
                'unread_messages' => ContactMessage::where('is_read', false)->count(),
            ],
            'recentOrders' => (clone $orders)->latest()->orderByDesc('id')->take(8)->get(),
            'recentMessages' => ContactMessage::latest()->take(5)->get(),
            'currency' => $currency,
            'countries' => $countries,
            'selectedCountry' => $selectedCountry,
            'includesPreviewOrders' => $source === 'preview',
            'source' => $source,
            'previewAllowed' => $previewAllowed,
            'currencies' => $currencies,
            'explicitCurrency' => $filters['currency'] ?? null,
            'dailySales' => $dailySales,
            'maxDailyRevenue' => $maxDailyRevenue,
            'statusCounts' => $statusCounts,
            'totalStatusCount' => $totalStatusCount,
            'topProducts' => OrderItem::query()
                ->whereIn('order_id', (clone $sales)->select('id'))
                ->select('product_name')->selectRaw('SUM(quantity) AS quantity_sold, SUM(line_total) AS revenue')
                ->groupBy('product_name')
                ->orderByDesc('quantity_sold')
                ->take(5)
                ->get(),
        ]);
    }
}
