const progress = document.querySelector('[data-storefront-progress]');
const track = progress?.querySelector(':scope > .storefront-progress-track');
const cover = progress?.querySelector('.storefront-progress-cover');
const announcement = progress?.querySelector('[data-progress-announcement]');
let timer;
let pending;
let fallback;

function clear() {
    cancel();
    window.clearTimeout(fallback);
    if (!progress) return;
    track.hidden = cover.hidden = true;
    announcement.textContent = '';
    document.querySelector('main')?.removeAttribute('aria-busy');
}

function cancel() {
    window.clearTimeout(timer);
    pending = null;
}

function start(kind) {
    if (!progress) return;
    if (pending === kind) return;
    if (kind === 'order' && !cover.hidden) return;
    if (kind === 'navigation' && !track.hidden) return;

    cancel();
    pending = kind;
    timer = window.setTimeout(() => {
        pending = null;
        if (kind === 'navigation' && !cover.hidden) return;
        window.clearTimeout(fallback);
        const order = kind === 'order';
        cover.hidden = !order;
        track.hidden = order;
        announcement.textContent = order ? progress.dataset.orderText : progress.dataset.loadingText;
        if (order) document.querySelector('main')?.setAttribute('aria-busy', 'true');
        // The browser can cancel a navigation or stay on an attachment/empty response.
        fallback = window.setTimeout(clear, order ? 55000 : 22000);
    }, kind === 'order' ? 80 : 180);
}

export function showNavigationProgress() {
    if (pending !== 'order' && cover?.hidden) start('navigation');
}

export const showOrderProgress = () => start('order');
export const hideStorefrontProgress = clear;

if (progress) {
    const baseTarget = document.querySelector('base[target]')?.target;
    const sameWindow = target => !target || target.toLowerCase() === '_self';
    const goesToLocalPage = url => url.origin === window.location.origin
        && (url.pathname !== location.pathname || url.search !== location.search || !url.hash);

    document.addEventListener('click', event => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const link = event.target.closest?.('a[href]');
        if (!link || link.hasAttribute('download') || !sameWindow(link.target || baseTarget)) return;
        if (goesToLocalPage(new URL(link.href, location.href))) showNavigationProgress();
    });

    document.addEventListener('submit', event => {
        if (event.defaultPrevented) return;
        const { target: form, submitter } = event;
        if ((submitter?.formMethod || form.method) === 'dialog' || !sameWindow(submitter?.formTarget || form.target || baseTarget)) return;
        const action = new URL(submitter?.getAttribute('formaction') || form.action, location.href);
        if (!goesToLocalPage(action)) return;
        if (form.id === 'checkout-order-form' || form.closest('[data-payment-actions]') || form.hasAttribute('data-payment-transition')) {
            showOrderProgress();
        } else {
            showNavigationProgress();
        }
    });

    window.addEventListener('pagehide', clear);
    window.addEventListener('pageshow', clear);
}
