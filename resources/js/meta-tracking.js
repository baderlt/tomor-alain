const sent = new Set();
const allowed = new Set(['PageView', 'ViewContent', 'AddToCart', 'InitiateCheckout', 'AddPaymentInfo', 'Purchase']);

export function trackMetaProductPreview(container) {
    try {
        if (!window.storeMetaConfig) return;
        const url = container.querySelector('[data-meta-view-url]')?.dataset.metaViewUrl;
        const token = document.querySelector('meta[name="csrf-token"]')?.content;
        if (!url || !token) return;
        fetch(url, { method: 'POST', credentials: 'same-origin', headers: {
            Accept: 'application/json', 'X-CSRF-TOKEN': token,
        } }).then((response) => response.ok ? response.json() : null)
            .then((payload) => trackMetaEvent(payload?.meta_event)).catch(() => {});
    } catch {
        // Preview interactions remain independent of analytics.
    }
}

export function trackMetaEvent(event) {
    try {
        const config = window.storeMetaConfig;
        if (!config || !event || !allowed.has(event.event_name) || !event.event_id || sent.has(event.event_id)) return;
        if (typeof window.fbq !== 'function') return;
        window.fbq('trackSingle', config.pixelId, event.event_name, event.custom_data || {}, { eventID: event.event_id });
        sent.add(event.event_id);
    } catch {
        // Analytics must never interrupt cart UI or navigation.
    }
}

try {
    const config = window.storeMetaConfig;
    if (config && /^\d+$/.test(config.pixelId)) {
        if (!window.fbq) {
            const fbq = function (...args) {
                if (fbq.callMethod) fbq.callMethod(...args);
                else fbq.queue.push(args);
            };
            window.fbq = fbq;
            if (!window._fbq) window._fbq = fbq;
            fbq.push = fbq;
            fbq.loaded = true;
            fbq.version = '2.0';
            fbq.queue = [];
            const script = document.createElement('script');
            script.async = true;
            script.src = 'https://connect.facebook.net/en_US/fbevents.js';
            document.head.append(script);
        }
        if (!window.storeMetaInitialized) {
            window.fbq('set', 'autoConfig', false, config.pixelId);
            window.fbq('init', config.pixelId);
            window.storeMetaInitialized = true;
        }
        config.events.forEach(trackMetaEvent);
    }
} catch {
    // Missing/blocked Pixel is independent of storefront functionality.
}
