<div class="{{ $drawer ? 'drawer-item-controls' : 'cart-quantity' }}">
        @if($editable && $available && $quantity >= 1)
            <form method="POST" action="{{ $quantity > 1 ? \App\Support\MarketLinks::route('cart.update', $key) : \App\Support\MarketLinks::route('cart.destroy', $key) }}" @if($drawer)data-cart-mutation @endif>
                @csrf @include('partials.market-cart-marker')
                @if($quantity > 1) @method('PATCH') <input type="hidden" name="quantity" value="{{ $quantity - 1 }}"> @else @method('DELETE') @endif
                <button type="submit" aria-label="{{ __('store.decrease_quantity') }}"><x-store-icon name="minus" size="16"/></button>
            </form>
        @else
            <button type="button" disabled aria-label="{{ __('store.decrease_quantity') }}"><x-store-icon name="minus" size="16"/></button>
        @endif
        <span aria-label="{{ __('store.quantity') }}">{{ $quantity ?? '–' }}</span>
        @if($editable && $available && (!$quoted || $quantity < 100))
            <form method="POST" action="{{ \App\Support\MarketLinks::route('cart.update', $key) }}" @if($drawer)data-cart-mutation @endif>
                @csrf @include('partials.market-cart-marker') @method('PATCH')
                <input type="hidden" name="quantity" value="{{ $quantity + 1 }}">
                <button type="submit" aria-label="{{ __('store.increase_quantity') }}"><x-store-icon name="plus" size="16"/></button>
            </form>
        @else
            <button type="button" disabled aria-label="{{ __('store.increase_quantity') }}"><x-store-icon name="plus" size="16"/></button>
        @endif
</div>
