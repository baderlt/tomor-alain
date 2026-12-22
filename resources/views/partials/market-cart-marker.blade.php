@if($marketCartPreview ?? false)
    <input type="hidden" name="storefront_market" value="{{ $marketCode ?? 'none' }}">
    <input type="hidden" name="cart_revision" value="{{ $marketCartRevision ?? $marketCartQuote['revision'] ?? '' }}">
@elseif($marketPreview ?? false)
    <input type="hidden" name="storefront_market" value="AE">
@endif
