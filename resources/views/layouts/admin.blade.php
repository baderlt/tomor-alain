@use('App\Support\AdminOrderDisplay')
@use('App\Support\AdminOrderReports')
<!DOCTYPE html>
<html class="admin-document" lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', __('admin.dashboard')) — Admin</title>
    @vite(['resources/css/app.css','resources/js/app.js'])
</head>
<body class="admin-body">
@php
    $adminNavItems = [
        'admin.dashboard' => ['dashboard', __('admin.dashboard')],
        'admin.products.index' => ['box', __('admin.products')],
        'admin.categories.index' => ['tag', __('admin.categories')],
        'admin.orders.index' => ['receipt', __('admin.orders')],
        'admin.banners.index' => ['image', __('admin.banners')],
        'admin.pages.index' => ['file', __('admin.pages')],
        'admin.messages.index' => ['message', __('admin.messages')],
        'admin.settings.edit' => ['settings', __('admin.settings')],
        'admin.countries.edit' => ['globe', __('admin.country_settings')],
        'admin.account.edit' => ['user', __('admin.admin_account')],
    ];
@endphp
<div class="admin-shell">
    <aside class="admin-sidebar" data-admin-sidebar id="admin-sidebar">
        <div class="admin-sidebar-head">
            <a class="admin-brand" href="{{ route('admin.dashboard') }}">
                <span><x-admin-icon name="spark" size="19"/></span>
                <strong>{{ config('app.name') }}</strong>
            </a>
            <button class="admin-sidebar-close" type="button" data-admin-close aria-label="{{ __('admin.close_menu') }}">
                <x-admin-icon name="close" size="20"/>
            </button>
        </div>

        <nav class="admin-nav" aria-label="{{ __('admin.admin_menu') }}">
            @foreach($adminNavItems as $route => [$icon, $label])
                <a class="{{ request()->routeIs(str_replace('.index','.*',str_replace('.edit','.*',$route))) || request()->routeIs($route) ? 'active' : '' }}" href="{{ route($route) }}">
                    <span class="admin-nav-icon"><x-admin-icon :name="$icon" size="18"/></span>
                    <span class="admin-nav-label">{{ $label }}</span>
                </a>
            @endforeach
        </nav>

        <div class="admin-sidebar-language">
            <strong>{{ __('admin.language') }}</strong>
            <div class="admin-language-switcher" aria-label="{{ __('admin.language') }}">
                @foreach(['en' => 'EN', 'fr' => 'FR', 'ar' => 'ع'] as $localeCode => $label)
                    <a class="{{ app()->getLocale() === $localeCode ? 'active' : '' }}" href="{{ route('locale', $localeCode) }}" hreflang="{{ $localeCode }}">
                        {{ $label }}
                    </a>
                @endforeach
            </div>
        </div>

        <a class="view-store" href="{{ route('home') }}" target="_blank" rel="noopener">
            <span class="admin-nav-icon"><x-admin-icon name="external" size="18"/></span>
            <span class="admin-nav-label">{{ __('admin.view_store') }}</span>
        </a>
        <form method="POST" action="{{ route('admin.logout') }}">
            @csrf
            <button>
                <span class="admin-nav-icon"><x-admin-icon name="logout" size="18"/></span>
                <span class="admin-nav-label">{{ __('admin.logout') }}</span>
            </button>
        </form>
    </aside>
    <div class="admin-sidebar-backdrop" data-admin-sidebar-backdrop aria-hidden="true"></div>

    <div class="admin-main">
        @php
            $notificationSource = $source ?? AdminOrderReports::defaultSource();
            $recentOrdersForHeader = fn () => [
                AdminOrderReports::orders($notificationSource)->latest()->orderByDesc('id')->take(6)->get(),
                AdminOrderReports::orders($notificationSource)->where('status', 'pending')->count(),
            ];
            [$adminRecentOrders, $adminNewOrdersCount] = $notificationSource === 'preview'
                ? $recentOrdersForHeader()
                : \Illuminate\Support\Facades\Cache::remember('admin.header.real-orders.v2', now()->addSeconds(30), $recentOrdersForHeader);
        @endphp

        <header class="admin-header">
            <button class="admin-menu-toggle" type="button" data-admin-toggle aria-label="{{ __('admin.open_menu') }}" aria-controls="admin-sidebar" aria-expanded="false">
                <x-admin-icon name="menu" size="22"/>
            </button>
            <h1>@yield('title', __('admin.dashboard'))</h1>

            <div class="admin-header-actions">
                <details class="admin-notifications">
                    <summary aria-label="{{ __('admin.order_notifications') }}">
                        <x-admin-icon name="bell" size="18"/>
                        @if($adminNewOrdersCount > 0)
                            <b>{{ $adminNewOrdersCount }}</b>
                        @endif
                    </summary>
                    <div class="admin-notification-panel">
                        <div class="admin-notification-head">
                            <strong>{{ __('admin.new_orders') }}</strong>
                            <a href="{{ route('admin.orders.index', ['source' => $notificationSource]) }}">{{ __('admin.view_all') }}</a>
                        </div>
                        @forelse($adminRecentOrders as $notificationOrder)
                            <a class="admin-notification-item" href="{{ route('admin.orders.show', $notificationOrder) }}">
                                <span>
                                    <strong>{{ $notificationOrder->number }}</strong>
                                    <small>{{ $notificationOrder->customer_name }} · {{ $notificationOrder->city }}</small>
                                </span>
                                <em><bdi dir="ltr">{{ AdminOrderDisplay::amount($notificationOrder->total, $notificationOrder->currency) }} {{ $notificationOrder->currency }}</bdi></em>
                                <small>{{ $notificationOrder->created_at->diffForHumans() }}</small>
                            </a>
                        @empty
                            <div class="admin-notification-empty">{{ __('admin.no_orders_yet') }}</div>
                        @endforelse
                    </div>
                </details>

                <div class="admin-language-switcher" aria-label="{{ __('admin.language') }}">
                    @foreach(['en' => 'EN', 'fr' => 'FR', 'ar' => 'ع'] as $localeCode => $label)
                        <a class="{{ app()->getLocale() === $localeCode ? 'active' : '' }}" href="{{ route('locale', $localeCode) }}" hreflang="{{ $localeCode }}">
                            {{ $label }}
                        </a>
                    @endforeach
                </div>

                <a class="admin-account-link" href="{{ route('admin.account.edit') }}" title="{{ auth()->user()->name }}">
                    <span class="admin-account-initial">{{ mb_strtoupper(mb_substr(auth()->user()->name, 0, 1)) }}</span>
                    <span class="admin-account-name">{{ auth()->user()->name }}</span>
                </a>
            </div>
        </header>

        <main class="admin-content">
            @if(session('success'))
                <div class="flash success">{{ session('success') }}</div>
            @endif
            @if($errors->any())
                <div class="flash error">
                    <ul>
                        @foreach($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            @yield('content')
        </main>
    </div>
</div>
</body>
</html>
