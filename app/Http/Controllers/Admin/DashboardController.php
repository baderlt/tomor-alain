<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\ContactMessage;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(): View
    {
        $today = now()->startOfDay();
        $chartStart = now()->subDays(6)->startOfDay();
        $currency = Setting::currencyCode();
        $chartOrders = Order::query()
            ->where('created_at', '>=', $chartStart)
            ->where('currency', $currency)
            ->get(['created_at', 'total', 'status']);
        $dailySales = collect(range(0, 6))->map(function (int $offset) use ($chartStart, $chartOrders) {
            $date = $chartStart->copy()->addDays($offset);
            $orders = $chartOrders->filter(fn (Order $order) => $order->created_at->isSameDay($date));
            $validOrders = $orders->where('status', '!=', 'cancelled');

            return [
                'label' => $date->translatedFormat('d M'),
                'date' => $date->toDateString(),
                'orders' => $orders->count(),
                'revenue' => (float) $validOrders->sum('total'),
            ];
        });
        $maxDailyRevenue = max(1, (float) $dailySales->max('revenue'));
        $statusCounts = Order::query()
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');
        $totalStatusCount = max(1, (int) $statusCounts->sum());

        return view('admin.dashboard', [
            'stats' => [
                'orders' => Order::count(),
                'pending_orders' => Order::where('status', 'pending')->count(),
                'revenue' => Order::where('currency', $currency)->whereNot('status', 'cancelled')->sum('total'),
                'today_orders' => Order::where('created_at', '>=', $today)->count(),
                'today_revenue' => Order::where('currency', $currency)->where('created_at', '>=', $today)->whereNot('status', 'cancelled')->sum('total'),
                'avg_order' => Order::where('currency', $currency)->whereNot('status', 'cancelled')->avg('total') ?: 0,
                'delivered_orders' => Order::where('status', 'delivered')->count(),
                'cancelled_orders' => Order::where('status', 'cancelled')->count(),
                'products' => Product::count(),
                'low_stock' => Product::where('has_variants', false)->where('stock', '<=', 5)->count()
                    + ProductVariant::where('stock', '<=', 5)->count(),
                'categories' => Category::count(),
                'unread_messages' => ContactMessage::where('is_read', false)->count(),
            ],
            'recentOrders' => Order::latest()->take(8)->get(),
            'recentMessages' => ContactMessage::latest()->take(5)->get(),
            'currency' => $currency,
            'dailySales' => $dailySales,
            'maxDailyRevenue' => $maxDailyRevenue,
            'statusCounts' => $statusCounts,
            'totalStatusCount' => $totalStatusCount,
            'topProducts' => OrderItem::query()
                ->whereHas('order', fn ($query) => $query
                    ->where('currency', $currency)
                    ->whereNot('status', 'cancelled'))
                ->select('product_name', DB::raw('SUM(quantity) as quantity_sold'), DB::raw('SUM(line_total) as revenue'))
                ->groupBy('product_name')
                ->orderByDesc('quantity_sold')
                ->take(5)
                ->get(),
        ]);
    }
}
