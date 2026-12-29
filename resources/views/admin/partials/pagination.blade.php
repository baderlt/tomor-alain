@if($paginator->hasPages())
    <nav class="admin-pagination" aria-label="{{ __('pagination.navigation') }}">
        @if($paginator->firstItem() !== null)
            <p>{{ __('pagination.results', ['first' => $paginator->firstItem(), 'last' => $paginator->lastItem(), 'total' => $paginator->total()]) }}</p>
        @endif
        <div class="admin-pagination-links">
            @if($paginator->onFirstPage())
                <span aria-disabled="true">{{ __('pagination.previous') }}</span>
            @else
                <a href="{{ $paginator->previousPageUrl() }}" rel="prev">{{ __('pagination.previous') }}</a>
            @endif

            @foreach($elements as $element)
                @if(is_string($element))
                    <span aria-hidden="true">{{ $element }}</span>
                @else
                    @foreach($element as $page => $url)
                        @if($page === $paginator->currentPage())
                            <span aria-current="page">{{ $page }}</span>
                        @else
                            <a href="{{ $url }}" aria-label="{{ __('pagination.page', ['number' => $page]) }}">{{ $page }}</a>
                        @endif
                    @endforeach
                @endif
            @endforeach

            @if($paginator->hasMorePages())
                <a href="{{ $paginator->nextPageUrl() }}" rel="next">{{ __('pagination.next') }}</a>
            @else
                <span aria-disabled="true">{{ __('pagination.next') }}</span>
            @endif
        </div>
    </nav>
@endif
