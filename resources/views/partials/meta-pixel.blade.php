@inject('metaTracking', 'App\Services\MetaTracking')
@if($metaTracking->enabled())
    <script>
        window.storeMetaConfig = {{ Illuminate\Support\Js::from([
            'pixelId' => (string) config('meta.pixel_id'),
            'events' => $metaTracking->pageEvents(),
        ]) }};
    </script>
@endif
