@if($introSection === 'head')
<style>
    #storefront-intro[hidden] { display: none; }
    .storefront-intro {
        position: fixed;
        inset: 0;
        z-index: 1000;
        display: grid;
        place-items: center;
        background: radial-gradient(ellipse at 50% 44%, #503417, #1b1710 72%);
    }
    .storefront-intro-content { display: grid; justify-items: center; gap: 24px; }
    .storefront-intro-logo { display: block; width: 96px; height: 96px; object-fit: contain; }
    .storefront-intro-track {
        display: block;
        width: min(170px, 56vw);
        height: 3px;
        overflow: hidden;
        border-radius: 999px;
        background: #6c5630;
        direction: ltr;
    }
    .storefront-intro-fill {
        display: block;
        height: 100%;
        border-radius: inherit;
        background: linear-gradient(90deg, #c8881e, #f6cd6b);
        transform-origin: left;
        animation: storefront-intro-fill 3s ease-out forwards;
    }
    @keyframes storefront-intro-fill { from { transform: scaleX(.05); } to { transform: scaleX(1); } }
    @media (prefers-reduced-motion: reduce) {
        .storefront-intro-fill { animation: none; transform: scaleX(.65); }
    }
</style>
@else
<div id="storefront-intro" class="storefront-intro" hidden aria-hidden="true">
    <div class="storefront-intro-content">
        <img class="storefront-intro-logo" width="96" height="96" alt="تمور العين الفاخرة"
            src="{{ !empty($storeSettings['logo']) ? app(\App\Services\ImageService::class)->url($storeSettings['logo'], 160) : asset('images/tomor-alain-logo.webp') }}">
        <span class="storefront-intro-track"><span class="storefront-intro-fill"></span></span>
    </div>
</div>
<script>
    (() => {
        const intro = document.getElementById('storefront-intro');
        const visitKey = 'tomor-alain:storefront-visited';
        try {
            if (localStorage.getItem(visitKey)) return;
            localStorage.setItem(visitKey, '1');
        } catch {
            return;
        }

        const dismiss = () => {
            intro.hidden = true;
            clearTimeout(deadline);
        };
        const deadline = setTimeout(dismiss, 3000);
        intro.hidden = false;
        window.addEventListener('pagehide', dismiss, { once: true });
        document.addEventListener('focusin', dismiss, { once: true });

        document.addEventListener('DOMContentLoaded', async () => {
            if (intro.hidden) return;
            const stylesheet = document.querySelector('[data-intro-stylesheet]');
            // The home page loads its main CSS as print media, then enables it for the screen.
            const stylesReady = stylesheet?.media === 'print' ? new Promise(resolve => {
                stylesheet.addEventListener('load', resolve, { once: true });
            }) : Promise.resolve();
            const hero = document.querySelector('.premium-slide.active img');
            const heroReady = hero?.decode?.().catch(() => {});
            await Promise.all([stylesReady, heroReady]);
            requestAnimationFrame(() => requestAnimationFrame(dismiss));
        }, { once: true });
    })();
</script>
@endif
