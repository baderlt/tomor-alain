import { trackMetaEvent, trackMetaProductPreview } from './meta-tracking';
import { hideStorefrontProgress, showNavigationProgress } from './storefront-activity';

const body = document.body;
const header = document.querySelector('[data-store-header]');
const menuButton = document.querySelector('[data-menu-toggle]');
const mobileMenu = document.querySelector('[data-menu]');
const mobileSearchButton = document.querySelector('[data-mobile-search-toggle]');
const mobileSearchPanel = document.querySelector('[data-mobile-search-panel]');
const drawer = document.querySelector('[data-cart-drawer]');
const overlay = document.querySelector('[data-cart-overlay]');
const drawerContent = document.querySelector('[data-cart-drawer-content]');
const quickView = document.querySelector('[data-product-quick-view-modal]');
const quickViewDialog = quickView?.querySelector('.product-quick-view-dialog');
const quickViewContent = quickView?.querySelector('[data-quick-view-content]');
const quickViewLoader = quickView?.querySelector('[data-quick-view-loader]');
const quickViewDesktopQuery = window.matchMedia('(min-width: 821px)');
const syncQuickViewPayments = () => {
    const details = quickViewContent?.querySelector('[data-quick-view-payment-details]');
    if (details) details.open = !quickViewDesktopQuery.matches;
};
quickViewDesktopQuery.addEventListener('change', syncQuickViewPayments);
const feedbackModal = document.querySelector('[data-feedback-modal]');
const feedbackDialog = feedbackModal?.querySelector('.feedback-modal-dialog');
const paymentInfoModal = document.querySelector('[data-payment-info-modal]');
const paymentInfoDialog = paymentInfoModal?.querySelector('.store-payment-modal-dialog');
const productFallbackImage = body.dataset.productFallbackImage || '';
let previousFocus = null;
let quickViewPreviousFocus = null;
let feedbackPreviousFocus = null;
let paymentInfoPreviousFocus = null;
let quickViewRequest = null;
let quickViewPrefetchTimer = null;
const quickViewCache = new Map();

// Market selection is explicit: background requests and query hints never change the session.
const marketPickers = [...document.querySelectorAll('[data-market-picker]')];
const checkoutDeliveryForm = document.querySelector('[data-delivery-review-form]');
let marketSaving = false;
const inMarketPreview = body.hasAttribute('data-market-code');
const notifyMarketSwitch = () => {
    try { localStorage.setItem('storefront-country-switch', String(Date.now())); } catch { /* Storage may be disabled. */ }
};
const checkoutUrl = checkoutDeliveryForm?.dataset.checkoutUrl;
const deliveryPostPage = checkoutUrl && (checkoutDeliveryForm.hasAttribute('data-delivery-refreshed')
    || /\/checkout\/delivery\/(country|review)\/?$/.test(location.pathname));
if (deliveryPostPage) {
    history.replaceState(history.state, '', checkoutUrl);
    if (checkoutDeliveryForm.hasAttribute('data-map-country-return')) notifyMarketSwitch();
}
const refreshCheckoutMarket = () => {
    const request = new Event('checkout:refresh', { cancelable: true });
    if (checkoutDeliveryForm && !checkoutDeliveryForm.dispatchEvent(request)) {
        marketSaving = false;
        return;
    }
    if (location.href === checkoutUrl) window.location.reload();
    else window.location.replace(checkoutUrl);
};
const refreshMarketPage = () => {
    if (checkoutUrl) {
        refreshCheckoutMarket();
        return;
    }
    const destination = new URL(location.href);
    destination.searchParams.delete('country');
    for (const key of ['price_min', 'price_max', 'min_price', 'max_price', 'city', 'city_country']) destination.searchParams.delete(key);
    if (location.href === destination.href) location.reload();
    else location.replace(destination.href);
};
const showStaleCart = () => {
    const url = body.dataset.cartReviewUrl;
    if (!url) return false;
    let notice = document.querySelector('[data-cart-conflict]');
    if (!notice) {
        notice = document.createElement('div');
        notice.dataset.cartConflict = '';
        notice.className = 'market-cart-conflict';
        notice.setAttribute('role', 'alert');
        const copy = document.createElement('span');
        copy.textContent = body.dataset.cartStaleText;
        const review = document.createElement('a');
        review.href = url;
        review.textContent = body.dataset.cartReviewText;
        notice.append(copy, review);
        body.append(notice);
    }
    notice.querySelector('a')?.focus();
    return true;
};
const matchesPageMarket = (response) => {
    if (!inMarketPreview || response.headers.get('X-Storefront-Market') === (body.dataset.marketCode || 'none')) return true;
    refreshMarketPage();
    return false;
};
if (inMarketPreview) {
    if (body.hasAttribute('data-cart-market')) document.addEventListener('submit', (event) => {
        if (document.querySelector('[data-cart-conflict]') && event.target.querySelector('[name="cart_revision"]')) {
            event.preventDefault(); event.stopImmediatePropagation(); showStaleCart();
        }
    }, true);
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            if (checkoutUrl) refreshCheckoutMarket();
            else location.reload();
        }
    });
    window.addEventListener('storage', (event) => {
        if (event.key === 'storefront-country-switch' && !marketSaving) refreshMarketPage();
    });
}
marketPickers.forEach((picker) => {
    picker.addEventListener('toggle', () => {
        if (picker.open) marketPickers.forEach((other) => { if (other !== picker) other.open = false; });
    });
    const form = picker.querySelector('[data-market-form]');
    form.addEventListener('submit', async (event) => {
        const button = event.submitter;
        if (!button?.value) return;
        event.preventDefault();
        if (marketSaving) return;
        marketSaving = true;
        const data = new FormData(form);
        data.set('country', button.value);
        const checkout = checkoutDeliveryForm;
        if (checkout && checkout.elements.delivery_country.value === button.value) {
            picker.open = false;
            marketSaving = false;
            return;
        }
        if (checkout && checkout.elements.delivery_country.value !== button.value &&
            (checkout.elements.address.value || checkout.elements.city.value || checkout.elements.note.value || checkout.elements.phone.value)) {
            if (!window.confirm(form.dataset.confirm)) { marketSaving = false; return; }
            data.set('confirm_change', '1');
        }
        const error = form.querySelector('[data-market-error]');
        error.hidden = true;
        form.setAttribute('aria-busy', 'true');
        showNavigationProgress();
        let navigating = false;
        try {
            const save = () => fetch(form.action, {
                method: 'POST', headers: { Accept: 'application/json' }, credentials: 'same-origin', body: data,
            });
            let response = await save();
            if (response.status === 409 && !data.has('confirm_change')
                && (await response.clone().json().catch(() => ({}))).code === 'delivery_country_confirmation_required') {
                if (!window.confirm(form.dataset.confirm)) return;
                data.set('confirm_change', '1');
                response = await save();
            }
            if (response.status === 409) {
                const retry = await response.json().catch(() => ({}));
                if (retry.code === 'market_cart_changed') {
                    if (checkoutUrl) {
                        navigating = true;
                        refreshCheckoutMarket();
                        return;
                    }
                    if (showStaleCart()) return;
                }
                throw new Error(retry.message || form.dataset.error);
            }
            if (response.status !== 204) throw new Error('Selection not saved');
            navigating = true;
            notifyMarketSwitch();
            if (checkoutUrl) {
                refreshCheckoutMarket();
                return;
            }
            const destination = new URL(window.location.href);
            destination.searchParams.delete('country');
            if (document.body.dataset.marketCode !== button.value) {
                // Price bounds are monetary values; never reinterpret them in the new currency.
                for (const key of ['price_min', 'price_max', 'min_price', 'max_price', 'city', 'city_country']) destination.searchParams.delete(key);
            }
            // Always reload, even when the selected URL or fragment is unchanged.
            if (destination.href === window.location.href) window.location.reload();
            else window.location.assign(destination.href);
        } catch (problem) {
            error.textContent = problem.message && problem.message !== 'Selection not saved' && !(problem instanceof TypeError) ? problem.message : form.dataset.error;
            error.hidden = false;
            button.focus();
        } finally {
            if (!navigating) {
                hideStorefrontProgress();
                marketSaving = false;
                form.removeAttribute('aria-busy');
            }
        }
    });
});
if (marketPickers.length) {
    document.addEventListener('pointerdown', (event) => {
        marketPickers.forEach((picker) => { if (!picker.contains(event.target)) picker.open = false; });
    });
    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape') return;
        marketPickers.filter((picker) => picker.open).forEach((picker) => {
            picker.open = false;
            picker.querySelector('summary').focus();
        });
    });
}

const tabbyScripts = new Map();
const tabbyScript = (kind) => {
    if (!tabbyScripts.has(kind)) {
        tabbyScripts.set(kind, new Promise((resolve, reject) => {
            const script = document.createElement('script');
            script.src = `https://checkout.tabby.ai/tabby-${kind === 'card' ? 'card' : 'promo'}.js`;
            script.async = true;
            script.onload = resolve;
            script.onerror = reject;
            document.head.append(script);
        }));
    }
    return tabbyScripts.get(kind);
};
const renderTabbySnippet = async (element) => {
    if (inMarketPreview) return;
    if (!element?.isConnected || element.hidden || !element.dataset.price || !element.dataset.publicKey || !element.dataset.merchantCode) return;
    const price = Number(element.dataset.price).toFixed(2);
    if (!Number.isFinite(Number(price)) || Number(price) <= 0 || element.dataset.renderedPrice === price) return;
    const kind = element.dataset.tabbySnippet;
    element.dataset.renderedPrice = price;
    try {
        await tabbyScript(kind);
        if (!element.isConnected || element.hidden || element.dataset.renderedPrice !== price) return;
        element.replaceChildren();
        const options = { selector: `#${element.id}`, currency: element.dataset.currency, price,
            lang: element.dataset.lang, publicKey: element.dataset.publicKey, merchantCode: element.dataset.merchantCode };
        if (kind === 'promo') new window.TabbyPromo({ ...options, source: element.dataset.source });
        else new window.TabbyCard(options);
    } catch (_) {
        delete element.dataset.renderedPrice;
    }
};
const observeTabbySnippets = (root = document) => {
    root.querySelectorAll('[data-tabby-snippet]').forEach((element) => {
        if (element.dataset.tabbyObserved === '1') return;
        element.dataset.tabbyObserved = '1';
        if (!('IntersectionObserver' in window)) { renderTabbySnippet(element); return; }
        const observer = new IntersectionObserver((entries) => {
            if (entries[0]?.isIntersecting) { observer.disconnect(); renderTabbySnippet(element); }
        }, { rootMargin: '150px' });
        observer.observe(element);
    });
};
const updateProductTabbyPrice = (scope, unitPrice) => {
    const promo = scope.querySelector('[data-tabby-snippet="promo"][data-source="product"]');
    if (!promo) return;
    if (unitPrice !== undefined) promo.dataset.unitPrice = unitPrice;
    const quantity = Math.max(1, Number(scope.querySelector('input[name="quantity"]')?.value) || 1);
    promo.dataset.price = (Number(promo.dataset.unitPrice) * quantity).toFixed(2);
    renderTabbySnippet(promo);
};
observeTabbySnippets();
document.querySelectorAll('.modern-product-detail input[name="quantity"]').forEach((input) => {
    input.addEventListener('input', () => updateProductTabbyPrice(interactionScope(input)));
});

const useFallbackImage = (image) => {
    if (!productFallbackImage || image.dataset.fallbackActive === '1') return;
    image.dataset.fallbackActive = '1';
    image.removeAttribute('srcset');
    image.classList.add('image-fallback-active');
    image.src = productFallbackImage;
};

const bindProductFallbackImages = (root = document) => {
    root.querySelectorAll('img[data-product-image-fallback]').forEach((image) => {
        if (image.dataset.fallbackBound !== '1') {
            image.dataset.fallbackBound = '1';
            image.addEventListener('error', () => useFallbackImage(image));
        }
        if (image.complete && image.naturalWidth === 0) useFallbackImage(image);
    });
};

const setProductImageSource = (image, source) => {
    if (!image || !source) return;
    image.dataset.fallbackActive = '0';
    image.classList.remove('image-fallback-active');
    image.removeAttribute('srcset');
    image.removeAttribute('sizes');
    image.src = source;
};

bindProductFallbackImages();

document.querySelectorAll('[data-category-swiper]').forEach((swiper) => {
    const track = swiper.querySelector('[data-category-track]');
    const items = [...swiper.querySelectorAll('[data-category-item]')];
    const sections = [...document.querySelectorAll('[data-catalog-section]')];
    if (!track || !items.length) return;

    let pointerId = null;
    let pointerStart = 0;
    let scrollStart = 0;
    let dragged = false;

    const prefersReducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
    const centerItem = (item, behavior = 'auto') => {
        if (!item) return;
        const trackRect = track.getBoundingClientRect();
        const itemRect = item.getBoundingClientRect();
        const delta = (itemRect.left + (itemRect.width / 2)) - (trackRect.left + (trackRect.width / 2));
        track.scrollBy({ left: delta, behavior });
    };
    const scrollToSection = (target, behavior = 'auto') => {
        if (!target) return;
        const stickyTop = Number.parseFloat(getComputedStyle(swiper).top) || 0;
        const offset = stickyTop + swiper.offsetHeight;
        const top = window.scrollY + target.getBoundingClientRect().top - offset;
        window.scrollTo({ top: Math.max(0, top), behavior });
    };
    const setActive = (key, center = false) => {
        const activeItem = items.find((item) => item.dataset.categoryTarget === key);
        if (!activeItem) return;
        items.forEach((item) => {
            const isActive = item === activeItem;
            item.classList.toggle('active', isActive);
            if (isActive) item.setAttribute('aria-current', 'location');
            else item.removeAttribute('aria-current');
        });
        if (center) centerItem(activeItem, prefersReducedMotion.matches ? 'auto' : 'smooth');
    };
    const centerActive = (behavior = 'auto') => centerItem(items.find((item) => item.classList.contains('active')), behavior);
    requestAnimationFrame(() => centerActive());
    window.addEventListener('pageshow', () => {
        centerActive();
        const target = document.getElementById(window.location.hash.slice(1));
        if (target) {
            requestAnimationFrame(() => {
                setActive(target.dataset.categoryKey, true);
                scrollToSection(target);
            });
        }
    });

    track.addEventListener('pointerdown', (event) => {
        if (event.pointerType === 'mouse' && event.button !== 0) return;
        if (track.scrollWidth <= track.clientWidth + 1) return;
        pointerId = event.pointerId;
        pointerStart = event.clientX;
        scrollStart = track.scrollLeft;
        dragged = false;
    });
    track.addEventListener('pointermove', (event) => {
        if (event.pointerId !== pointerId) return;
        const distance = event.clientX - pointerStart;
        if (Math.abs(distance) > 8) {
            if (!dragged) track.setPointerCapture(pointerId);
            dragged = true;
            track.classList.add('dragging');
            track.scrollLeft = scrollStart - distance;
        }
    });
    const endDrag = (event) => {
        if (event.pointerId !== pointerId) return;
        track.classList.remove('dragging');
        pointerId = null;
    };
    track.addEventListener('pointerup', endDrag);
    track.addEventListener('pointercancel', endDrag);
    track.addEventListener('click', (event) => {
        if (dragged) {
            if (event.detail !== 0) event.preventDefault();
            dragged = false;
        }
    }, true);
    items.forEach((item) => item.addEventListener('click', (event) => {
        if (event.defaultPrevented) return;
        const target = document.getElementById(item.dataset.categoryTarget || '');
        if (!target) return;
        event.preventDefault();
        const hash = `#${target.id}`;
        if (window.location.hash !== hash) window.history.pushState(null, '', hash);
        setActive(target.id, true);
        scrollToSection(target, prefersReducedMotion.matches ? 'auto' : 'smooth');
    }));
    track.addEventListener('keydown', (event) => {
        if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
        event.preventDefault();
        const direction = getComputedStyle(track).direction === 'rtl' ? -1 : 1;
        const current = Math.max(0, items.indexOf(document.activeElement));
        const next = event.key === 'Home'
            ? 0
            : event.key === 'End'
                ? items.length - 1
                : Math.min(items.length - 1, Math.max(0, current + (event.key === 'ArrowRight' ? direction : -direction)));
        items[next].focus();
        centerItem(items[next], prefersReducedMotion.matches ? 'auto' : 'smooth');
    });

    if (sections.length) {
        let scrollFrame;
        const updateActiveFromScroll = () => {
            scrollFrame = null;
            const activationLine = swiper.getBoundingClientRect().bottom + 140;
            let current = sections[0];
            sections.forEach((section) => {
                if (section.getBoundingClientRect().top <= activationLine) current = section;
            });
            setActive(current.dataset.categoryKey);
        };
        window.addEventListener('scroll', () => {
            if (!scrollFrame) scrollFrame = requestAnimationFrame(updateActiveFromScroll);
        }, { passive: true });
        window.addEventListener('popstate', () => {
            const target = document.getElementById(window.location.hash.slice(1));
            if (target) {
                setActive(target.dataset.categoryKey, true);
                scrollToSection(target, prefersReducedMotion.matches ? 'auto' : 'smooth');
            }
        });
        requestAnimationFrame(() => {
            const target = document.getElementById(window.location.hash.slice(1));
            if (target) setActive(target.dataset.categoryKey, true);
            else updateActiveFromScroll();
        });
    }
});

window.addEventListener('scroll', () => header?.classList.toggle('scrolled', window.scrollY > 12), { passive: true });

const closeMobileSearch = () => {
    if (!mobileSearchPanel || !mobileSearchButton) return;
    mobileSearchPanel.hidden = true;
    mobileSearchButton.setAttribute('aria-expanded', 'false');
    body.classList.remove('mobile-search-open');
};

menuButton?.addEventListener('click', () => {
    const open = mobileMenu.hasAttribute('hidden');
    if (open) closeMobileSearch();
    mobileMenu.toggleAttribute('hidden', !open);
    menuButton.setAttribute('aria-expanded', String(open));
});

mobileSearchButton?.addEventListener('click', () => {
    if (!mobileSearchPanel) return;
    const open = mobileSearchPanel.hasAttribute('hidden');
    if (open && mobileMenu && menuButton) {
        mobileMenu.hidden = true;
        menuButton.setAttribute('aria-expanded', 'false');
    }
    mobileSearchPanel.toggleAttribute('hidden', !open);
    mobileSearchButton.setAttribute('aria-expanded', String(open));
    body.classList.toggle('mobile-search-open', open);
    if (open) requestAnimationFrame(() => mobileSearchPanel.querySelector('input[name="q"]')?.focus());
});

document.addEventListener('click', (event) => {
    const link = event.target.closest('[data-header-category-target]');
    if (!link) return;
    const catalogItem = [...document.querySelectorAll('[data-category-item]')]
        .find((item) => item.dataset.categoryTarget === link.dataset.headerCategoryTarget);
    if (!catalogItem) return;
    event.preventDefault();
    if (mobileMenu && menuButton) {
        mobileMenu.hidden = true;
        menuButton.setAttribute('aria-expanded', 'false');
    }
    catalogItem.click();
});

const openDrawer = () => {
    if (!drawer || !overlay) return;
    previousFocus = document.activeElement;
    overlay.hidden = false;
    requestAnimationFrame(() => {
        overlay.classList.add('visible');
        drawer.classList.add('open');
        drawer.setAttribute('aria-hidden', 'false');
        document.querySelectorAll('[data-cart-open]').forEach((button) => button.setAttribute('aria-expanded', 'true'));
        body.classList.add('drawer-open');
        drawer.querySelector('[data-cart-close]')?.focus();
    });
};

const closeDrawer = () => {
    if (!drawer || !overlay) return;
    overlay.classList.remove('visible');
    drawer.classList.remove('open');
    drawer.setAttribute('aria-hidden', 'true');
    document.querySelectorAll('[data-cart-open]').forEach((button) => button.setAttribute('aria-expanded', 'false'));
    body.classList.remove('drawer-open');
    window.setTimeout(() => { overlay.hidden = true; }, 300);
    previousFocus?.focus?.();
};

const closeQuickView = (restoreFocus = true) => {
    if (!quickView || quickView.hidden) return;
    quickViewRequest?.abort();
    quickViewRequest = null;
    quickView.classList.remove('visible');
    body.classList.remove('quick-view-open');
    window.setTimeout(() => {
        if (quickView.classList.contains('visible')) return;
        quickView.hidden = true;
        quickViewContent?.replaceChildren();
        if (restoreFocus) quickViewPreviousFocus?.focus?.();
    }, 260);
};

const openFeedbackModal = (trigger = null) => {
    if (!feedbackModal || !feedbackDialog) return;
    feedbackPreviousFocus = trigger || document.activeElement;
    feedbackModal.hidden = false;
    body.classList.add('feedback-modal-open');
    requestAnimationFrame(() => {
        feedbackModal.classList.add('visible');
        feedbackDialog.focus();
    });
};

const closeFeedbackModal = () => {
    if (!feedbackModal || feedbackModal.hidden) return;
    feedbackModal.classList.remove('visible');
    body.classList.remove('feedback-modal-open');
    window.setTimeout(() => {
        if (feedbackModal.classList.contains('visible')) return;
        feedbackModal.hidden = true;
        feedbackPreviousFocus?.focus?.();
    }, 240);
};

const openPaymentInfo = (trigger) => {
    if (!paymentInfoModal || !paymentInfoDialog) return;
    paymentInfoPreviousFocus = trigger;
    paymentInfoModal.classList.remove('store-payment-modal-cod', 'store-payment-modal-myfatoorah', 'store-payment-modal-tabby', 'store-payment-modal-tamara');
    if (['cod', 'myfatoorah', 'tabby', 'tamara'].includes(trigger.dataset.paymentCode)) {
        paymentInfoModal.classList.add(`store-payment-modal-${trigger.dataset.paymentCode}`);
    }
    paymentInfoModal.querySelector('[data-payment-info-title]').textContent = trigger.dataset.paymentName || '';
    paymentInfoModal.querySelector('[data-payment-info-description]').textContent = trigger.dataset.paymentDescription || '';
    paymentInfoModal.querySelector('[data-payment-info-flow]').textContent = trigger.dataset.paymentFlow || '';
    paymentInfoModal.querySelector('[data-payment-info-note]').textContent = trigger.dataset.paymentNote || '';
    [trigger.dataset.paymentStepOne, trigger.dataset.paymentStepTwo, trigger.dataset.paymentStepThree].forEach((step, index) => {
        paymentInfoModal.querySelector(`[data-payment-info-step="${index}"]`).textContent = step || '';
    });
    const logo = paymentInfoModal.querySelector('[data-payment-info-logo]');
    logo.replaceChildren(trigger.querySelector('.store-payment-logo')?.cloneNode(true) || document.createTextNode(''));
    logo.classList.toggle('myfatoorah', trigger.classList.contains('store-payment-card-myfatoorah'));
    paymentInfoModal.hidden = false;
    body.classList.add('payment-info-open');
    requestAnimationFrame(() => {
        paymentInfoModal.classList.add('visible');
        paymentInfoDialog.focus();
    });
};

const closePaymentInfo = () => {
    if (!paymentInfoModal || paymentInfoModal.hidden) return;
    paymentInfoModal.classList.remove('visible');
    body.classList.remove('payment-info-open');
    window.setTimeout(() => {
        if (paymentInfoModal.classList.contains('visible')) return;
        paymentInfoModal.hidden = true;
        paymentInfoPreviousFocus?.focus?.();
    }, 240);
};

const loadQuickView = (url, signal) => {
    if (!inMarketPreview && quickViewCache.has(url)) return quickViewCache.get(url);
    const request = fetch(url, {
        signal, ...(inMarketPreview ? { cache: 'no-store' } : {}),
        headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
    }).then(async (response) => {
        if (!response.ok) throw new Error('Unable to load product.');
        if (!matchesPageMarket(response)) throw new DOMException('Market changed', 'AbortError');

        return response.text();
    }).catch((error) => {
        quickViewCache.delete(url);
        throw error;
    });
    if (!inMarketPreview) quickViewCache.set(url, request);

    return request;
};

const openQuickView = async (trigger) => {
    const productUrl = trigger.href || trigger.dataset.productUrl;
    if (!quickView || !quickViewDialog || !quickViewContent || !quickViewLoader) {
        if (productUrl) window.location.assign(productUrl);
        return;
    }

    quickViewRequest?.abort();
    quickViewRequest = new AbortController();
    quickViewPreviousFocus = trigger;
    quickView.hidden = false;
    quickViewContent.replaceChildren();
    quickViewLoader.hidden = false;
    quickViewLoader.classList.remove('error');
    quickViewLoader.textContent = quickViewLoader.dataset.loadingText || quickViewLoader.textContent;
    body.classList.add('quick-view-open');
    requestAnimationFrame(() => {
        quickView.classList.add('visible');
        quickViewDialog.focus();
    });

    try {
        const activeRequest = quickViewRequest;
        const html = await loadQuickView(trigger.dataset.quickViewUrl, activeRequest.signal);
        if (quickViewRequest !== activeRequest) return;
        quickViewContent.innerHTML = html;
        quickViewLoader.hidden = true;
        syncQuickViewPayments();
        bindProductFallbackImages(quickViewContent);
        initializeProductInteractions(quickViewContent);
        if (!quickView.hidden) trackMetaProductPreview(quickViewContent);
    } catch (error) {
        if (error.name === 'AbortError') return;
        quickViewLoader.replaceChildren();
        quickViewLoader.hidden = false;
        quickViewLoader.classList.add('error');
        const message = document.createElement('span');
        message.textContent = quickView.dataset.errorText || 'Unable to load product details.';
        const fallback = document.createElement('a');
        fallback.href = productUrl || '#';
        fallback.textContent = quickView.dataset.viewText || 'View full product details';
        quickViewLoader.append(message, fallback);
    }
};

document.querySelectorAll('[data-cart-open]').forEach((button) => button.addEventListener('click', openDrawer));
document.querySelector('[data-cart-close]')?.addEventListener('click', closeDrawer);
overlay?.addEventListener('click', closeDrawer);
quickView?.querySelectorAll('[data-quick-view-close]').forEach((button) => button.addEventListener('click', () => closeQuickView()));
document.querySelectorAll('[data-feedback-open]').forEach((button) => button.addEventListener('click', () => openFeedbackModal(button)));
feedbackModal?.querySelectorAll('[data-feedback-close]').forEach((button) => button.addEventListener('click', closeFeedbackModal));
paymentInfoModal?.querySelectorAll('[data-payment-info-close]').forEach((button) => button.addEventListener('click', closePaymentInfo));
if (feedbackModal?.dataset.openOnLoad === '1') requestAnimationFrame(() => openFeedbackModal());
document.addEventListener('click', (event) => {
    const paymentTrigger = event.target.closest('[data-payment-info-open]');
    if (paymentTrigger) {
        openPaymentInfo(paymentTrigger);
        return;
    }
    const trigger = event.target.closest('[data-product-quick-view]');
    if (!trigger || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    const nestedControl = event.target.closest('a, button, input, select, textarea, label, form');
    if (nestedControl && nestedControl !== trigger && !nestedControl.hasAttribute('data-product-quick-view')) return;
    event.preventDefault();
    openQuickView(trigger);
});
document.addEventListener('pointerover', (event) => {
    if (inMarketPreview || event.pointerType !== 'mouse') return;
    const trigger = event.target.closest('[data-product-quick-view]');
    if (!trigger?.dataset.quickViewUrl || quickViewCache.has(trigger.dataset.quickViewUrl)) return;
    window.clearTimeout(quickViewPrefetchTimer);
    quickViewPrefetchTimer = window.setTimeout(() => loadQuickView(trigger.dataset.quickViewUrl).catch(() => {}), 120);
});
document.addEventListener('pointerout', () => window.clearTimeout(quickViewPrefetchTimer));
document.addEventListener('keydown', (event) => {
    if (paymentInfoModal?.classList.contains('visible')) {
        if (event.key === 'Escape') { closePaymentInfo(); return; }
        if (event.key === 'Tab') {
            const focusable = [...paymentInfoDialog.querySelectorAll('button, a[href], [tabindex]:not([tabindex="-1"])')].filter((element) => !element.disabled && !element.hidden);
            const first = focusable[0];
            const last = focusable.at(-1);
            if (first && (event.shiftKey && (document.activeElement === first || document.activeElement === paymentInfoDialog))) { event.preventDefault(); last.focus(); }
            else if (first && !event.shiftKey && (document.activeElement === last || document.activeElement === paymentInfoDialog)) { event.preventDefault(); first.focus(); }
        }
        return;
    }
    if (event.key === 'Escape' && feedbackModal?.classList.contains('visible')) {
        closeFeedbackModal();
        return;
    }
    if (event.key === 'Escape' && quickView?.classList.contains('visible')) {
        closeQuickView();
        return;
    }
    if (event.key === 'Escape' && !mobileSearchPanel?.hasAttribute('hidden')) closeMobileSearch();
    if (event.key === 'Escape' && drawer?.classList.contains('open')) closeDrawer();
    if (event.key === 'Tab' && quickView?.classList.contains('visible')) {
        const focusable = [...quickViewDialog.querySelectorAll('a, button, input, select, textarea, [tabindex]:not([tabindex="-1"])')].filter((element) => !element.disabled && !element.hidden);
        if (!focusable.length) return;
        const first = focusable[0];
        const last = focusable.at(-1);
        if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
        if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
    }
    if (event.key === 'Tab' && drawer?.classList.contains('open')) {
        const focusable = [...drawer.querySelectorAll('a, button, input, select, textarea, [tabindex]:not([tabindex="-1"])')].filter((element) => !element.disabled);
        if (!focusable.length) return;
        const first = focusable[0];
        const last = focusable.at(-1);
        if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
        if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
    }
    if (event.key === 'Tab' && feedbackModal?.classList.contains('visible')) {
        const focusable = [...feedbackDialog.querySelectorAll('button, input, select, textarea, a[href], [tabindex]:not([tabindex="-1"])')].filter((element) => !element.disabled && !element.hidden);
        if (!focusable.length) return;
        const first = focusable[0];
        const last = focusable.at(-1);
        if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
        if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
    }
});

const showDrawerNotice = (message, isError = false) => {
    if (!drawer || !message) return;
    drawer.querySelector('.drawer-notice')?.remove();
    const notice = document.createElement('div');
    notice.className = `drawer-notice${isError ? ' error' : ''}`;
    notice.textContent = message;
    drawer.append(notice);
    window.setTimeout(() => notice.remove(), 2600);
};

const updateCartUI = (payload) => {
    if (drawerContent && payload.html !== undefined) {
        drawerContent.innerHTML = payload.html;
        bindProductFallbackImages(drawerContent);
        observeTabbySnippets(drawerContent);
    }
    document.querySelectorAll('[data-cart-count]').forEach((element) => { element.textContent = payload.count; });
    document.querySelectorAll('[data-cart-count-text]').forEach((element) => { element.textContent = `(${payload.count})`; });
    document.querySelectorAll('[data-cart-subtotal]').forEach((element) => { element.textContent = payload.formatted_subtotal; });
    document.querySelectorAll('[data-cart-product-count]').forEach((element) => {
        const count = Number(payload.product_counts?.[element.dataset.cartProductCount] || 0);
        element.textContent = count;
        element.hidden = count < 1;
    });
    const headerTotal = document.querySelector('.header-cart-copy strong');
    if (headerTotal) headerTotal.textContent = payload.formatted_subtotal;
    const mobileCart = document.querySelector('[data-mobile-cart]');
    if (mobileCart) mobileCart.hidden = payload.count < 1;
};

let cartConfirmationTimer;
const animateCartConfirmation = (message) => {
    const mobileCart = document.querySelector('[data-mobile-cart]');
    if (!mobileCart) return;

    const label = mobileCart.querySelector('[data-mobile-cart-label]');
    window.clearTimeout(cartConfirmationTimer);
    mobileCart.classList.remove('cart-confirmed');
    void mobileCart.offsetWidth;
    if (label && message) label.textContent = message;
    mobileCart.classList.add('cart-confirmed');
    cartConfirmationTimer = window.setTimeout(() => {
        mobileCart.classList.remove('cart-confirmed');
        if (label) label.textContent = mobileCart.dataset.defaultLabel || label.textContent;
    }, 1800);
};

const debounce = (callback, delay = 250) => {
    let timer;
    return (...args) => {
        window.clearTimeout(timer);
        timer = window.setTimeout(() => callback(...args), delay);
    };
};

document.querySelectorAll('[data-live-search]').forEach((wrapper) => {
    const input = wrapper.querySelector('input[name="q"]');
    const suggestionsUrl = wrapper.dataset.suggestionsUrl;
    if (!input || !suggestionsUrl) return;
    let searchController;

    const panel = document.createElement('div');
    panel.className = 'search-suggestions';
    panel.hidden = true;
    wrapper.append(panel);

    const hide = () => {
        searchController?.abort();
        searchController = null;
        wrapper.removeAttribute('aria-busy');
        panel.hidden = true;
        panel.replaceChildren();
    };

    const dismissSuggestions = () => {
        window.clearTimeout(suggestionTimer);
        hide();
    };

    const render = (items) => {
        panel.replaceChildren();
        if (!items.length) {
            const empty = document.createElement('div');
            empty.className = 'search-suggestion-empty';
            empty.textContent = wrapper.dataset.emptyText || 'No products found';
            panel.append(empty);
            panel.hidden = false;
            return;
        }

        items.forEach((item) => {
            const link = document.createElement('a');
            link.className = 'search-suggestion-item';
            link.href = item.url;
            link.dataset.productQuickView = '';
            const quickUrl = new URL(item.url, window.location.href);
            quickUrl.pathname = quickUrl.pathname.replace(/\/$/, '') + '/quick-view';
            link.dataset.quickViewUrl = item.quick_view_url || quickUrl.href;
            link.setAttribute('aria-haspopup', 'dialog');
            const media = document.createElement('span');
            media.className = 'search-suggestion-media';
            if (item.image) {
                const image = document.createElement('img');
                image.src = item.image;
                image.alt = item.name;
                image.width = 56;
                image.height = 56;
                image.loading = 'lazy';
                image.decoding = 'async';
                image.dataset.productImageFallback = '';
                media.append(image);
            } else {
                media.textContent = 'M';
            }
            const copy = document.createElement('span');
            copy.className = 'search-suggestion-copy';
            const name = document.createElement('strong');
            name.textContent = item.name;
            const meta = document.createElement('small');
            meta.textContent = [item.category, item.status].filter(Boolean).join(' · ');
            copy.append(name, meta);
            const price = document.createElement('b');
            price.textContent = item.price;
            link.append(media, copy, price);
            panel.append(link);
        });
        panel.hidden = false;
        bindProductFallbackImages(panel);
    };

    let suggestionTimer;
    const fetchSuggestions = async () => {
        const query = input.value.trim();
        if (query.length < 2) {
            hide();
            return;
        }

        searchController?.abort();
        const controller = new AbortController();
        searchController = controller;
        const loading = document.createElement('div');
        loading.className = 'search-suggestion-empty search-suggestion-loading';
        loading.setAttribute('role', 'status');
        loading.textContent = body.dataset.searchLoading;
        panel.replaceChildren(loading);
        panel.hidden = false;
        wrapper.setAttribute('aria-busy', 'true');
        try {
            const url = new URL(suggestionsUrl, window.location.origin);
            url.searchParams.set('q', query);
            const response = await fetch(url, { signal: controller.signal, ...(inMarketPreview ? { cache: 'no-store' } : {}), headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
            if (!response.ok) throw new Error('Search failed.');
            if (!matchesPageMarket(response)) return;
            const payload = await response.json();
            if (searchController === controller) render(payload.items || []);
        } catch (error) {
            if (error.name !== 'AbortError' && searchController === controller) hide();
        } finally {
            if (searchController === controller) wrapper.removeAttribute('aria-busy');
        }
    };

    const scheduleSuggestions = () => {
        dismissSuggestions();
        suggestionTimer = window.setTimeout(fetchSuggestions, 260);
    };
    input.addEventListener('input', scheduleSuggestions);
    input.addEventListener('focus', scheduleSuggestions);
    document.addEventListener('click', (event) => {
        if (!wrapper.contains(event.target)) dismissSuggestions();
    });
    input.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') dismissSuggestions();
    });
});

const setSubmitButtonBusy = (button, loadingLabel = '') => {
    if (!(button instanceof HTMLButtonElement)) return () => {};

    let restored = false;
    const originalNodes = [...button.childNodes].map((node) => node.cloneNode(true));
    const originalWidth = button.style.width;
    const originalAriaLabel = button.getAttribute('aria-label');
    const width = button.getBoundingClientRect().width;
    const spinner = document.createElement('span');
    spinner.className = 'submit-spinner';
    spinner.setAttribute('aria-hidden', 'true');
    button.style.width = width > 0 ? `${width}px` : originalWidth;
    button.disabled = true;
    button.classList.add('loading');
    button.setAttribute('aria-busy', 'true');

    if (loadingLabel) {
        const label = document.createElement('span');
        label.textContent = loadingLabel;
        button.replaceChildren(spinner, label);
        button.setAttribute('aria-label', loadingLabel);
    } else {
        button.replaceChildren(spinner);
        button.setAttribute('aria-label', body.dataset.loadingLabel || originalAriaLabel || 'Working');
    }

    return () => {
        if (restored) return;
        restored = true;
        button.replaceChildren(...originalNodes);
        button.style.width = originalWidth;
        button.disabled = false;
        button.classList.remove('loading');
        button.removeAttribute('aria-busy');
        if (originalAriaLabel === null) button.removeAttribute('aria-label');
        else button.setAttribute('aria-label', originalAriaLabel);
    };
};

const submitCartForm = async (form, submitter, confirmAfter = false, checkoutUrl = '') => {
    if (!drawer) return;
    if (form.dataset.submitting === '1') return;

    form.dataset.submitting = '1';
    const restoreButton = setSubmitButtonBusy(submitter, submitter?.dataset.loadingLabel);
    let navigating = false;
    drawer.classList.add('loading');
    drawer.setAttribute('aria-busy', 'true');
    try {
        const response = await fetch(form.action, {
            method: 'POST',
            body: new FormData(form),
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        });
        const contentType = response.headers.get('content-type') || '';
        const payload = contentType.includes('application/json') ? await response.json() : {};
        if (response.status === 409 && payload.code === 'market_cart_changed' && showStaleCart()) return;
        if (!response.ok) {
            const message = Object.values(payload.errors || {}).flat()[0] || payload.message;
            throw new Error(message || body.dataset.cartError);
        }
        if (body.hasAttribute('data-cart-market')) {
            if (response.headers.has('X-Storefront-Market') && !matchesPageMarket(response)) return;
            // A cart or checkout page has line quantities bound to the old quote.
            // Never promote those stale forms to a fresh revision.
            if (form.closest('[data-cart-drawer]') && document.querySelector('[data-store-market-cart="page"], #checkout-order-form')) {
                navigating = true;
                window.location.reload();
                return;
            }
            const revision = response.headers.get('X-Storefront-Cart-Revision') || payload.cart_revision || payload.revision;
            if (!revision) { showStaleCart(); return; }
            document.querySelectorAll('input[name="cart_revision"]').forEach((input) => { input.value = revision; });
            if (payload.notice) showDrawerNotice(payload.notice);
        }
        restoreButton();
        updateCartUI(payload);
        trackMetaEvent(payload.meta_event);
        if (form.closest('[data-product-quick-view-modal]')) closeQuickView(false);
        if (checkoutUrl) {
            navigating = true;
            showNavigationProgress();
            window.location.assign(checkoutUrl);
            return;
        }
        if (confirmAfter) animateCartConfirmation(payload.message);
        else showDrawerNotice(payload.message);
    } catch (error) {
        if (confirmAfter) openDrawer();
        showDrawerNotice(error.message || body.dataset.cartError, true);
    } finally {
        drawer.classList.remove('loading');
        drawer.removeAttribute('aria-busy');
        if (!navigating) {
            restoreButton();
            delete form.dataset.submitting;
        }
    }
};

const checkoutForm = document.querySelector('#checkout-order-form');
const checkoutPhone = checkoutForm?.querySelector('.checkout-phone-input');
if (checkoutPhone && !checkoutForm.hasAttribute('data-delivery-review-form')) {
    const normalizeCheckoutPhone = () => {
        const phone = checkoutPhone.value
            .replace(/[٠-٩]/g, (digit) => String(digit.charCodeAt(0) - 0x0660))
            .replace(/[۰-۹]/g, (digit) => String(digit.charCodeAt(0) - 0x06f0))
            .replace(/[\s().-]+/g, '');
        const match = phone.match(/^(?:\+971|00971|971|0)?(5[024568][0-9]{7})$/);
        if (match) checkoutPhone.value = match[1];
        checkoutPhone.setCustomValidity(checkoutPhone.validity.patternMismatch ? checkoutPhone.title : '');
    };
    checkoutPhone.addEventListener('input', normalizeCheckoutPhone);
    checkoutPhone.addEventListener('change', normalizeCheckoutPhone);
    normalizeCheckoutPhone();
}
const checkoutDetailsModal = checkoutForm?.querySelector('[data-bnpl-modal]');
const checkoutCalculator = document.querySelector('[data-shipping-calculator]');
const checkoutPaymentFee = (provider) => ['tabby', 'tamara'].includes(provider)
    ? Number(checkoutCalculator?.dataset[`${provider}Fee`] || 0) : 0;
const checkoutAmount = (provider = null) => Number(checkoutCalculator?.dataset.baseTotal || 0)
    + checkoutPaymentFee(provider);
const refreshBnplMinimumChoices = () => {
    checkoutForm?.querySelectorAll('[data-bnpl-minimum]').forEach((card) => {
        const belowMinimum = checkoutAmount(card.querySelector('[name="payment_method"]').value) < Number(card.dataset.bnplMinimum);
        card.classList.toggle('payment-choice-minimum', belowMinimum);
        const caption = card.querySelector('[data-payment-minimum-caption]');
        if (caption) caption.hidden = !belowMinimum;
    });
};
if (checkoutForm && checkoutDetailsModal) {
    const dialog = checkoutDetailsModal.querySelector('.checkout-details-dialog');
    const minimumModal = checkoutForm.querySelector('[data-bnpl-minimum-modal]');
    const minimumDialog = minimumModal?.querySelector('.checkout-minimum-dialog');
    const money = (value) => `${value.toFixed(2)} ${checkoutCalculator?.dataset.currency || 'AED'}`;
    const nameInput = checkoutForm.querySelector('[name="customer_name"]');
    const fields = {
        name: {wrapper: checkoutDetailsModal.querySelector('[data-bnpl-name-field]'), input: checkoutDetailsModal.querySelector('[data-bnpl-name-input]')},
        email: {wrapper: checkoutDetailsModal.querySelector('[data-bnpl-email-field]'), input: checkoutDetailsModal.querySelector('[data-bnpl-email-input]')},
        postal: {wrapper: checkoutDetailsModal.querySelector('[data-bnpl-postal-field]'), input: checkoutDetailsModal.querySelector('[data-bnpl-postal-input]')},
    };
    const continueButton = checkoutDetailsModal.querySelector('[data-bnpl-continue]');
    const selectedProvider = () => checkoutForm.querySelector('[name="payment_method"]:checked')?.value;
    const generatedName = (value) => /^client_[0-9]{9}$/.test(value);
    let previousCheckoutFocus = null;
    let restoreContinueButton = null;
    let closeTimer = null;
    let minimumCloseTimer = null;
    let minimumTrigger = null;

    const openMinimumModal = (card, trigger) => {
        if (!minimumModal) return;
        if (minimumCloseTimer) window.clearTimeout(minimumCloseTimer);
        minimumTrigger = trigger;
        const provider = card.querySelector('[name="payment_method"]').value;
        const minimum = Number(card.dataset.bnplMinimum);
        const current = checkoutAmount(provider);
        const key = provider[0].toUpperCase() + provider.slice(1);
        minimumModal.querySelector('[data-bnpl-minimum-title]').textContent = minimumModal.dataset[`title${key}`];
        minimumModal.querySelector('[data-bnpl-minimum-message]').textContent = minimumModal.dataset[`message${key}`];
        minimumModal.querySelector('[data-bnpl-current-total]').textContent = money(current);
        minimumModal.querySelector('[data-bnpl-required-total]').textContent = money(minimum);
        minimumModal.querySelector('[data-bnpl-remaining]').textContent = minimumModal.dataset.remainingTemplate.replace(':amount', money(Math.max(0, minimum - current)));
        minimumModal.hidden = false;
        body.classList.add('checkout-details-open');
        requestAnimationFrame(() => {
            minimumModal.classList.add('visible');
            minimumDialog.focus();
        });
    };
    const closeMinimumModal = () => {
        if (!minimumModal || minimumModal.hidden) return;
        minimumModal.classList.remove('visible');
        body.classList.remove('checkout-details-open');
        minimumCloseTimer = window.setTimeout(() => {
            if (minimumModal.classList.contains('visible')) return;
            minimumModal.hidden = true;
            minimumTrigger?.focus?.();
        }, 220);
    };
    minimumModal?.querySelectorAll('[data-bnpl-minimum-close]').forEach((button) => button.addEventListener('click', closeMinimumModal));

    const validEmail = (value) => {
        const probe = document.createElement('input');
        probe.type = 'email';
        probe.value = value;
        return probe.checkValidity();
    };
    const syncOptionalInputs = () => {
        const provider = selectedProvider();
        const tabby = provider === 'tabby';
        fields.email.input.disabled = !tabby && !(provider === 'tamara' && fields.email.wrapper.querySelector('[data-server-error]'));
        fields.postal.input.disabled = !tabby;
    };
    const missingFields = (provider) => {
        const name = nameInput.value.trim();
        const missing = [];
        if (!name || generatedName(name) || name.length > 190 || fields.name.wrapper.querySelector('[data-server-error]')) missing.push('name');
        if (provider === 'tabby') {
            const email = fields.email.input.value.trim();
            const postal = fields.postal.input.value.trim();
            if (!email || email.length > 190 || !validEmail(email) || fields.email.wrapper.querySelector('[data-server-error]')) missing.push('email');
            if (!postal || postal.length > 32 || fields.postal.wrapper.querySelector('[data-server-error]')) missing.push('postal');
        } else if (fields.email.wrapper.querySelector('[data-server-error]')) {
            missing.push('email');
        }
        return missing;
    };
    const openCheckoutDetails = (provider, trigger = null) => {
        if (closeTimer) window.clearTimeout(closeTimer);
        previousCheckoutFocus = trigger || document.activeElement;
        fields.name.input.value = generatedName(nameInput.value.trim()) ? '' : nameInput.value;
        const missing = missingFields(provider);
        Object.entries(fields).forEach(([key, field]) => { field.wrapper.hidden = !missing.includes(key); });
        checkoutDetailsModal.querySelector('[data-bnpl-hint]').textContent = checkoutDetailsModal.dataset[`hint${provider[0].toUpperCase()}${provider.slice(1)}`];
        continueButton.textContent = checkoutDetailsModal.dataset[`continue${provider[0].toUpperCase()}${provider.slice(1)}`];
        checkoutDetailsModal.hidden = false;
        body.classList.add('checkout-details-open');
        requestAnimationFrame(() => {
            checkoutDetailsModal.classList.add('visible');
            fields[missing[0]]?.input.focus();
        });
    };
    const closeCheckoutDetails = () => {
        if (checkoutDetailsModal.hidden || checkoutForm.dataset.submitting === '1') return;
        checkoutDetailsModal.classList.remove('visible');
        body.classList.remove('checkout-details-open');
        closeTimer = window.setTimeout(() => {
            if (checkoutDetailsModal.classList.contains('visible')) return;
            checkoutDetailsModal.hidden = true;
            previousCheckoutFocus?.focus?.();
        }, 220);
    };
    const showFieldError = (key, message) => {
        const error = checkoutDetailsModal.querySelector(`[data-bnpl-error="${key}"]`);
        error.textContent = message;
        if (message) fields[key].input.setAttribute('aria-invalid', 'true');
        else fields[key].input.removeAttribute('aria-invalid');
    };

    checkoutForm.querySelectorAll('[name="payment_method"]').forEach((radio) => radio.addEventListener('change', () => {
        const card = radio.closest('[data-bnpl-minimum]');
        if (card && checkoutAmount(radio.value) < Number(card.dataset.bnplMinimum)) {
            syncOptionalInputs();
            openMinimumModal(card, radio);
            return;
        }
        syncOptionalInputs();
    }));
    checkoutForm.querySelectorAll('[data-bnpl-minimum]').forEach((card) => card.addEventListener('click', (event) => {
        const radio = card.querySelector('[name="payment_method"]');
        if (event.target !== radio && radio.checked && checkoutAmount(radio.value) < Number(card.dataset.bnplMinimum) && minimumModal.hidden) {
            openMinimumModal(card, radio);
        }
    }));
    syncOptionalInputs();
    refreshBnplMinimumChoices();
    checkoutForm.addEventListener('submit', (event) => {
        const provider = selectedProvider();
        if (checkoutForm.dataset.submitting === '1') return;
        const selectedCard = checkoutForm.querySelector('[name="payment_method"]:checked')?.closest('[data-bnpl-minimum]');
        if (selectedCard && checkoutAmount(provider) < Number(selectedCard.dataset.bnplMinimum)) {
            event.preventDefault();
            event.stopImmediatePropagation();
            openMinimumModal(selectedCard, event.submitter);
            return;
        }
        if (!['tabby', 'tamara'].includes(provider)) return;
        const missing = missingFields(provider);
        if (!missing.length) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        openCheckoutDetails(provider, event.submitter || document.querySelector('[form="checkout-order-form"][type="submit"]'));
    }, true);

    continueButton.addEventListener('click', () => {
        if (checkoutForm.dataset.submitting === '1' || restoreContinueButton) return;
        const provider = selectedProvider();
        let invalid = false;
        Object.entries(fields).forEach(([key, field]) => {
            if (field.wrapper.hidden) return;
            const value = field.input.value.trim();
            field.input.value = value;
            const message = !value ? checkoutDetailsModal.dataset.requiredMessage
                : key === 'name' && value.length > 190 ? checkoutDetailsModal.dataset.invalidNameMessage
                : key === 'email' && (value.length > 190 || !validEmail(value)) ? checkoutDetailsModal.dataset.invalidEmailMessage
                : key === 'postal' && value.length > 32 ? checkoutDetailsModal.dataset.invalidPostalMessage
                : '';
            showFieldError(key, message);
            invalid ||= Boolean(message);
            if (key === 'name' && !message) nameInput.value = value;
            field.wrapper.querySelector('[data-server-error]')?.removeAttribute('data-server-error');
        });
        if (invalid) {
            checkoutDetailsModal.querySelector('[aria-invalid="true"]')?.focus();
            return;
        }
        if (!checkoutForm.reportValidity()) {
            closeCheckoutDetails();
            return;
        }
        restoreContinueButton = setSubmitButtonBusy(continueButton, continueButton.dataset.loadingLabel);
        checkoutForm.requestSubmit(document.querySelector('[form="checkout-order-form"][type="submit"]'));
    });
    checkoutDetailsModal.querySelectorAll('[data-bnpl-close]').forEach((button) => button.addEventListener('click', closeCheckoutDetails));
    Object.values(fields).forEach(({input}) => input.addEventListener('input', () => {
        const error = input.parentElement.querySelector('[data-bnpl-error]');
        error.textContent = '';
        error.removeAttribute('data-server-error');
        input.removeAttribute('aria-invalid');
    }));
    document.addEventListener('keydown', (event) => {
        if (minimumModal?.classList.contains('visible')) {
            if (event.key === 'Escape') { event.preventDefault(); closeMinimumModal(); return; }
            if (event.key === 'Tab') {
                const focusable = [...minimumDialog.querySelectorAll('button, a[href]')].filter((element) => !element.disabled);
                if (event.shiftKey && (document.activeElement === focusable[0] || document.activeElement === minimumDialog)) { event.preventDefault(); focusable.at(-1).focus(); }
                else if (!event.shiftKey && document.activeElement === focusable.at(-1)) { event.preventDefault(); focusable[0].focus(); }
            }
            return;
        }
        if (!checkoutDetailsModal.classList.contains('visible')) return;
        if (event.key === 'Escape') { event.preventDefault(); closeCheckoutDetails(); return; }
        if (event.key !== 'Tab') return;
        const focusable = [...dialog.querySelectorAll('button, input')].filter((element) => !element.disabled && !element.closest('[hidden]'));
        if (!focusable.length) return;
        if (event.shiftKey && document.activeElement === focusable[0]) { event.preventDefault(); focusable.at(-1).focus(); }
        else if (!event.shiftKey && document.activeElement === focusable.at(-1)) { event.preventDefault(); focusable[0].focus(); }
    });
    if (checkoutDetailsModal.dataset.openOnLoad === '1' && ['tabby', 'tamara'].includes(selectedProvider())) {
        requestAnimationFrame(() => openCheckoutDetails(selectedProvider()));
    }
    window.addEventListener('pageshow', () => {
        restoreContinueButton?.();
        restoreContinueButton = null;
    });
}

document.querySelectorAll('[data-safe-submit]').forEach((form) => {
    form.addEventListener('submit', (event) => {
        const submitter = event.submitter instanceof HTMLButtonElement ? event.submitter : form.querySelector('button[type="submit"]');
        if (form.dataset.submitting === '1') {
            event.preventDefault();
            return;
        }
        form.dataset.submitting = '1';
        if (submitter) {
            form.restoreSubmitButton = setSubmitButtonBusy(submitter, submitter.dataset.loadingLabel);
        }
    });
});

window.addEventListener('pageshow', () => {
    document.querySelectorAll('[data-safe-submit]').forEach((form) => {
        form.restoreSubmitButton?.();
        delete form.restoreSubmitButton;
        delete form.dataset.submitting;
    });
});

document.addEventListener('submit', (event) => {
    const mutation = event.target.closest('[data-cart-mutation]');
    const addition = event.target.closest('[data-cart-add]');
    if (!mutation && !addition) return;
    event.preventDefault();
    const buyNow = event.submitter?.closest?.('[data-buy-now]');
    submitCartForm(event.target, event.submitter, Boolean(addition && !buyNow), buyNow?.dataset.checkoutUrl || '');
});

const slider = document.querySelector('[data-slider]');
if (slider) {
    const slides = [...slider.querySelectorAll('[data-slide]')];
    const dots = [...slider.querySelectorAll('[data-slide-dot]')];
    let current = 0;
    let timer;
    const loadSlideImages = (slide) => {
        slide.querySelectorAll('[data-srcset]').forEach((element) => {
            element.srcset = element.dataset.srcset;
            delete element.dataset.srcset;
        });
        slide.querySelectorAll('img[data-src]').forEach((image) => {
            image.src = image.dataset.src;
            delete image.dataset.src;
        });
    };
    const showSlide = (index) => {
        current = (index + slides.length) % slides.length;
        loadSlideImages(slides[current]);
        slides.forEach((slide, slideIndex) => {
            const active = slideIndex === current;
            slide.classList.toggle('active', active);
            slide.setAttribute('aria-hidden', String(!active));
            slide.toggleAttribute('inert', !active);
        });
        dots.forEach((dot, dotIndex) => {
            const active = dotIndex === current;
            dot.classList.toggle('active', active);
            dot.setAttribute('aria-pressed', String(active));
        });
    };
    const start = () => {
        window.clearInterval(timer);
        if (slides.length > 1 && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) timer = window.setInterval(() => showSlide(current + 1), 6000);
    };
    slider.querySelector('[data-slider-prev]')?.addEventListener('click', () => { showSlide(current - 1); start(); });
    slider.querySelector('[data-slider-next]')?.addEventListener('click', () => { showSlide(current + 1); start(); });
    dots.forEach((dot) => dot.addEventListener('click', () => { showSlide(Number(dot.dataset.slideDot)); start(); }));
    slider.addEventListener('mouseenter', () => window.clearInterval(timer));
    slider.addEventListener('mouseleave', start);
    start();
}

const interactionScope = (element) => element.closest('[data-product-interactions], .modern-product-detail') || document;

const syncMarketStock = (scope, inStock, unavailable = null) => {
    const label = scope.querySelector('[data-market-stock-label]');
    if (!label) return;
    label.textContent = unavailable || (inStock ? label.dataset.inStock : label.dataset.outOfStock);
    label.closest('.modern-stock, .quick-view-stock')?.classList.toggle('available', inStock);
};
const initializeProductInteractions = (root = document) => {
    root.querySelectorAll('[data-gallery-image]').forEach((button) => {
        if (button.dataset.interactionBound === '1') return;
        button.dataset.interactionBound = '1';
        button.addEventListener('click', () => {
            const scope = interactionScope(button);
            setProductImageSource(scope.querySelector('[data-main-image]'), button.dataset.galleryImage);
            scope.querySelectorAll('[data-gallery-image]').forEach((item) => item.classList.toggle('active', item === button));
        });
    });

    root.querySelectorAll('input[name="variant_id"][type="radio"]').forEach((input) => {
        if (input.dataset.interactionBound === '1') return;
        input.dataset.interactionBound = '1';
        input.addEventListener('change', () => {
            const scope = interactionScope(input);
            const price = scope.querySelector('[data-price]');
            const originalPrice = scope.querySelector('[data-original-price]');
            const sku = scope.querySelector('[data-sku]');
            if (price) price.textContent = input.dataset.price;
            updateProductTabbyPrice(scope, input.dataset.numericPrice);
            if (originalPrice) {
                originalPrice.textContent = input.dataset.originalPrice || '';
                originalPrice.hidden = input.dataset.hasPromo !== '1';
            }
            if (sku) sku.textContent = input.dataset.sku;
            setProductImageSource(scope.querySelector('[data-main-image]'), input.dataset.image);
            const sellable = input.dataset.marketAvailable !== '0' && input.dataset.marketStock !== '0';
            if (input.hasAttribute('data-market-stock')) syncMarketStock(scope, input.dataset.marketStock === '1');
            scope.querySelectorAll('[data-purchase-button]').forEach((button) => { button.disabled = !sellable; });
        });
    });

    root.querySelectorAll('[data-grouped-variant-picker]').forEach((groupedPicker) => {
        if (groupedPicker.dataset.interactionBound === '1') return;
        groupedPicker.dataset.interactionBound = '1';
        const scope = interactionScope(groupedPicker);
        const matrix = JSON.parse(groupedPicker.dataset.variants || '[]');
        const optionGroups = [...groupedPicker.querySelectorAll('[data-product-option]')];
        const selectedInput = groupedPicker.querySelector('[data-selected-variant]');
        const message = groupedPicker.querySelector('[data-variant-message]');
        const purchaseButtons = scope.querySelectorAll('[data-purchase-button]');
        const selectCombination = () => {
            const choices = Object.fromEntries(optionGroups.map((group) => {
                const activeButton = group.querySelector('[data-product-option-value].active');
                const select = group.matches('select') ? group : group.querySelector('select');
                return [group.dataset.productOption, activeButton?.dataset.productOptionValue || select?.value || ''];
            }));
            const complete = Object.values(choices).every(Boolean);
            const variant = complete ? matrix.find((item) => Object.entries(choices).every(([key, value]) => item.options?.[key] === value)) : null;
            if (selectedInput) selectedInput.value = variant?.available === false ? '' : (variant?.id || '');
            purchaseButtons.forEach((button) => { button.disabled = !variant || variant.available === false || variant.stock < 1; });
            message.textContent = !complete ? groupedPicker.dataset.selectText : (!variant || variant.available === false || variant.stock < 1 ? groupedPicker.dataset.unavailableText : '');
            if (groupedPicker.hasAttribute('data-market-unavailable')) {
                syncMarketStock(scope, Boolean(variant && variant.available !== false && variant.stock > 0), (!variant || variant.available === false) ? groupedPicker.dataset.marketUnavailable : null);
                if (!variant || variant.available === false) {
                    const price = scope.querySelector('[data-price]');
                    const old = scope.querySelector('[data-original-price]');
                    if (price) price.textContent = groupedPicker.dataset.marketUnavailable;
                    if (old) { old.hidden = true; old.textContent = ''; }
                }
            }
            if (variant) {
                const price = scope.querySelector('[data-price]');
                const originalPrice = scope.querySelector('[data-original-price]');
                const sku = scope.querySelector('[data-sku]');
                if (price) price.textContent = variant.available === false ? groupedPicker.dataset.marketUnavailable : variant.price;
                updateProductTabbyPrice(scope, variant.numeric_price);
                if (originalPrice) {
                    originalPrice.textContent = variant.original_price || '';
                    originalPrice.hidden = !variant.has_promo;
                }
                if (sku) sku.textContent = variant.sku;
                setProductImageSource(scope.querySelector('[data-main-image]'), variant.image);
            }
        };
        optionGroups.forEach((group) => {
            group.querySelectorAll('[data-product-option-value]').forEach((button) => {
                button.addEventListener('click', () => {
                    group.querySelectorAll('[data-product-option-value]').forEach((item) => {
                        item.classList.toggle('active', item === button);
                        item.setAttribute('aria-pressed', String(item === button));
                    });
                    selectCombination();
                });
            });
            group.querySelector('select')?.addEventListener('change', selectCombination);
        });
        selectCombination();
    });

    root.querySelectorAll('[data-quantity-decrease], [data-quantity-increase]').forEach((button) => {
        if (button.dataset.interactionBound === '1') return;
        button.dataset.interactionBound = '1';
        button.addEventListener('click', () => {
            const input = button.parentElement?.querySelector('input[name="quantity"]');
            if (!input) return;
            const min = Number(input.min || 1);
            const max = Number(input.max || 100);
            const change = button.hasAttribute('data-quantity-increase') ? 1 : -1;
            input.value = String(Math.min(max, Math.max(min, Number(input.value || min) + change)));
            input.dispatchEvent(new Event('change', { bubbles: true }));
        });
    });
};

initializeProductInteractions();

const shippingCalculator = document.querySelector('[data-shipping-calculator]');
if (shippingCalculator) {
    const cityInputs = [...shippingCalculator.querySelectorAll('[data-shipping-city]')];
    const totals = shippingCalculator.querySelectorAll('[data-checkout-total]');
    const currency = shippingCalculator.dataset.currency || 'MAD';
    const marketDelivery = shippingCalculator.hasAttribute('data-delivery-root');
    const precision = marketDelivery && currency === 'OMR' ? 3 : 2;
    const normalizeCity = (value) => marketDelivery ? String(value || '').trim().toLowerCase().replace(/\s+/g, ' ') : String(value || '')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .replace(/[^\p{L}\p{N}]+/gu, ' ')
        .trim()
        .replace(/\s+/g, ' ');
    const money = (value) => Number(value).toFixed(precision) + ' ' + currency;

    const updateShipping = () => {
        const { subtotal, shippingFee, freeThreshold, freeCities } = shippingCalculator.dataset;
        const subtotalValue = Number(subtotal || 0);
        const standardFee = Number(shippingFee || 0);
        const threshold = Number(freeThreshold || 0);
        const amount = shippingCalculator.querySelector('[data-shipping-amount]');
        const message = shippingCalculator.querySelector('[data-shipping-message]');
        const cityInput = cityInputs.find((input) => !input.disabled);
        const cityIsFree = JSON.parse(freeCities || '[]').map(normalizeCity).includes(normalizeCity(cityInput?.value));
        const thresholdReached = threshold > 0 && subtotalValue >= threshold;
        const isFree = cityIsFree || thresholdReached || standardFee <= 0;
        const fee = isFree ? 0 : standardFee;
        const selectedMethod = checkoutForm?.querySelector('[name="payment_method"]:checked')?.value;
        const paymentFee = checkoutPaymentFee(selectedMethod);
        shippingCalculator.dataset.baseTotal = (subtotalValue + fee).toFixed(precision);
        shippingCalculator.dataset.currentTotal = (subtotalValue + fee + paymentFee).toFixed(precision);
        const tabbyDetails = shippingCalculator.querySelector('[data-tabby-checkout-details]');
        if (tabbyDetails) tabbyDetails.hidden = selectedMethod !== 'tabby';
        const tabbyCard = shippingCalculator.querySelector('[data-tabby-snippet="card"]');
        if (tabbyCard) {
            tabbyCard.dataset.price = (subtotalValue + fee + checkoutPaymentFee('tabby')).toFixed(2);
            tabbyCard.hidden = selectedMethod !== 'tabby';
            if (!tabbyCard.hidden) renderTabbySnippet(tabbyCard);
        }

        if (amount) amount.textContent = isFree ? shippingCalculator.dataset.freeLabel : money(fee);
        totals.forEach((total) => { total.textContent = money(subtotalValue + fee + paymentFee); });
        shippingCalculator.querySelectorAll('[data-payment-fee-row]').forEach((element) => { element.hidden = element.dataset.paymentFeeRow !== selectedMethod; });
        shippingCalculator.querySelectorAll('[data-payment-fee-notice]').forEach((element) => {
            element.hidden = element.closest('.payment-choice')?.querySelector('[name="payment_method"]')?.value !== selectedMethod;
        });
        refreshBnplMinimumChoices();
        if (message) {
            let shippingMessage = '';
            if (cityIsFree) shippingMessage = shippingCalculator.dataset.messageCity;
            else if (thresholdReached || standardFee <= 0) shippingMessage = shippingCalculator.dataset.messageThreshold;
            else if (threshold > subtotalValue) shippingMessage = shippingCalculator.dataset.messageRemaining.replace(':amount', money(threshold - subtotalValue));
            message.textContent = shippingMessage;
            message.hidden = shippingMessage === '';
        }
    };

    cityInputs.forEach((cityInput) => {
        cityInput.addEventListener('input', updateShipping);
        cityInput.addEventListener('change', updateShipping);
    });
    checkoutForm?.querySelectorAll('[name="payment_method"]').forEach((radio) => radio.addEventListener('change', updateShipping));
    shippingCalculator.addEventListener('checkout:quote-refreshed', updateShipping);
    updateShipping();
}

const locationPicker = document.querySelector('[data-location-picker]');
if (locationPicker) {
    const form = locationPicker.closest('form');
    const mapPanel = locationPicker.querySelector('[data-map-panel]');
    const mapCanvas = locationPicker.querySelector('[data-location-map-canvas]');
    const mapLoading = locationPicker.querySelector('[data-map-loading]');
    const manualFields = document.querySelector('[data-manual-fields]');
    const manualInputs = [...(manualFields?.querySelectorAll('[data-manual-input]') || [])];
    const cityInput = manualInputs.find((input) => input.name === 'city');
    const marketMap = JSON.parse(locationPicker.dataset.mapConfig || 'null');
    const addressInput = manualInputs.find((input) => input.matches('textarea'));
    const currentLocationButton = locationPicker.querySelector('[data-use-current-location]');
    const manualModeButton = locationPicker.querySelector('[data-use-manual-address]');
    const mapModeButton = manualFields?.querySelector('[data-use-map-location]');
    const status = locationPicker.querySelector('[data-location-status]');
    const mapLink = locationPicker.querySelector('[data-location-map]');
    const streetsButton = locationPicker.querySelector('[data-map-streets]');
    const privateButton = locationPicker.querySelector('[data-map-private]');
    const lookupButton = locationPicker.querySelector('[data-map-resolve]');
    const countryDialog = locationPicker.querySelector('[data-map-country-dialog]');
    const deliveryCountries = JSON.parse(countryDialog?.dataset.countries || '{}');
    const boundaries = JSON.parse(locationPicker.querySelector('[data-delivery-boundaries]')?.textContent || '{}');
    let streetTiles = null;
    let localPlaces = null;
    let currentPin = null;
    let pendingCountry = null;
    let locationAttempt = 0;
    let lastMapCity = '', lastMapAddress = '';
    function removeStreetTiles() {
        if (streetTiles) { streetTiles.off(); streetTiles.remove(); streetTiles = null; }
        if (map && localPlaces && !map.hasLayer(localPlaces)) localPlaces.addTo(map);
        if (streetsButton) streetsButton.hidden = false;
        if (privateButton) privateButton.hidden = true;
    }
    let map = null;
    let marker = null;
    let mapLibrary = null;
    let manualMode = locationPicker.dataset.initialMode === 'manual';
    let selectedOnMap = !manualMode && (marketMap
        ? Boolean(form.elements.latitude.value && form.elements.longitude.value)
        : /[?&]q=-?\d/.test(addressInput?.value || ''));
    let reverseLookupTimer = null;
    let reverseLookupController = null;
    let localityController = null;

    if (marketMap && !manualMode && (!selectedOnMap || locationPicker.hasAttribute('data-map-country-pin'))) {
        lastMapCity = cityInput?.value || '';
    }

    const emirates = [
        { value: 'أبوظبي', latitude: 24.4539, longitude: 54.3773 },
        { value: 'دبي', latitude: 25.2048, longitude: 55.2708 },
        { value: 'الشارقة', latitude: 25.3463, longitude: 55.4209 },
        { value: 'عجمان', latitude: 25.4052, longitude: 55.5136 },
        { value: 'أم القيوين', latitude: 25.5647, longitude: 55.5552 },
        { value: 'رأس الخيمة', latitude: 25.8007, longitude: 55.9762 },
        { value: 'الفجيرة', latitude: 25.1288, longitude: 56.3265 },
        { value: 'العين', latitude: 24.2075, longitude: 55.7447 },
    ];

    const places = marketMap && marketMap.code !== 'AE'
        ? Object.entries(marketMap.places).map(([value, [latitude, longitude]], i) => ({
            value: cityInput.list?.options[i]?.value || value, latitude, longitude,
        })) : emirates;
    const nearestCity = (lat, lng) => {
        const candidates = places.map(({ value, latitude, longitude }) => ({
            value,
            distance: 111.2 * Math.hypot(lat - latitude, (lng - longitude) * Math.cos((lat + latitude) * Math.PI / 360)),
        })).sort((a, b) => a.distance - b.distance);
        const [closest, next] = candidates;
        if (marketMap && (closest.distance > 12 || (next && next.distance - closest.distance < 1))) return '';
        return closest.value;
    };

    // Natural Earth uses [longitude, latitude]; a point inside a hole is outside the polygon.
    const insideRing = (ring, lat, lng) => {
        let inside = false;
        let [previousLng, previousLat] = ring[ring.length - 1];
        for (const [x, y] of ring) {
            if ((y > lat) !== (previousLat > lat) && lng < (previousLng - x) * (lat - y) / (previousLat - y) + x) inside = !inside;
            [previousLng, previousLat] = [x, y];
        }
        return inside;
    };
    const countryAt = (lat, lng) => {
        const matches = Object.entries(boundaries).filter(([, polygons]) => polygons.some(([outer, ...holes]) =>
            insideRing(outer, lat, lng) && !holes.some((hole) => insideRing(hole, lat, lng))));
        return matches.length === 1 ? matches[0][0] : null;
    };

    countryDialog?.querySelector('[data-map-country-cancel]').addEventListener('click', () => countryDialog.close());
    countryDialog?.addEventListener('close', () => {
        if (!countryDialog.open) pendingCountry = null;
    });
    countryDialog?.querySelector('[data-map-country-apply]').addEventListener('click', (event) => {
        if (!pendingCountry || marketSaving) return;
        marketSaving = true;
        event.currentTarget.disabled = true;
        const { code, lat, lng } = pendingCountry;
        const change = document.createElement('form');
        change.hidden = true;
        change.method = 'POST';
        change.action = form.dataset.confirmUrl;
        const fields = { country: code, latitude: lat, longitude: lng, confirm_change: '1' };
        for (const name of ['_token', 'storefront_market', 'cart_revision', 'contact_country', 'phone', 'note']) {
            fields[name] = form.elements[name].value;
        }
        for (const [name, value] of Object.entries(fields)) {
            const input = document.createElement('input');
            Object.assign(input, { type: 'hidden', name, value });
            change.append(input);
        }
        document.body.append(change);
        showNavigationProgress();
        change.submit();
    });

    const dispatchShippingChange = () => {
        cityInput?.dispatchEvent(new Event('change', { bubbles: true }));
    };

    const setMode = (mode) => {
        manualMode = mode === 'manual';
        if (manualMode) {
            locationAttempt++;
            currentPin = null;
            if (lookupButton) lookupButton.hidden = true;
            removeStreetTiles();
        }
        if (marketMap && manualMode) {
            window.clearTimeout(reverseLookupTimer);
            reverseLookupController?.abort();
            localityController?.abort();
            form.elements.latitude.value = form.elements.longitude.value = '';
            selectedOnMap = false;
            if (marker) { marker.remove(); marker = null; }
            if (mapLink) mapLink.hidden = true;
            if (status) status.textContent = '';
            if (addressInput.value === lastMapAddress && lastMapAddress.includes('https://www.google.com/maps?q=')) addressInput.value = '';
            if (cityInput && cityInput.value === lastMapCity) cityInput.value = '';
            lastMapCity = '';
            lastMapAddress = '';
        }
        if (mapPanel) mapPanel.hidden = manualMode;
        const showAddressFields = manualMode || selectedOnMap;
        if (manualFields) manualFields.hidden = !showAddressFields;
        manualInputs.forEach((input) => { input.disabled = !showAddressFields; });
        if (!manualMode) requestAnimationFrame(() => {
            map?.invalidateSize();
            if (marketMap && map && !streetTiles && !tilesFailed) showStreetTiles(false);
        });
        dispatchShippingChange();
    };

    const finishLocationRequest = () => {
        if (currentLocationButton) currentLocationButton.disabled = false;
        locationPicker.removeAttribute('aria-busy');
    };

    const resolvedStreetAddress = (result) => {
        const details = result.address || {};
        const street = details.road || details.pedestrian || details.residential || details.street || details.path;
        const streetLine = [street, details.house_number].filter(Boolean).join(' ');
        const parts = [
            streetLine,
            details.building || details.house_name,
            details.neighbourhood || details.suburb || details.quarter,
            details.city_district,
            details.city || details.town || details.village || details.municipality,
            details.state,
            details.country,
        ].filter(Boolean);
        const uniqueParts = parts.filter((part, index) => parts.findIndex((candidate) => candidate.toLocaleLowerCase() === part.toLocaleLowerCase()) === index);

        return uniqueParts.join('، ') || result.display_name || '';
    };

    const lookupAddress = (latitude, longitude, mapUrl) => {
        window.clearTimeout(reverseLookupTimer);
        reverseLookupController?.abort();
        reverseLookupTimer = window.setTimeout(async () => {
            reverseLookupController = new AbortController();
            try {
                const language = document.documentElement.lang || 'ar';
                const response = await fetch(`https://nominatim.openstreetmap.org/reverse?format=jsonv2&addressdetails=1&zoom=18&layer=address&lat=${encodeURIComponent(latitude)}&lon=${encodeURIComponent(longitude)}&accept-language=${encodeURIComponent(language)}`, {
                    signal: reverseLookupController.signal,
                    credentials: 'omit', referrerPolicy: 'no-referrer', cache: 'no-store',
                    headers: { Accept: 'application/json' },
                });
                if (!response.ok) throw new Error('Unable to resolve address');
                const result = await response.json();
                const exactAddress = resolvedStreetAddress(result);
                if (addressInput && exactAddress && !manualMode && currentPin?.url === mapUrl &&
                    (!addressInput.value.trim() || addressInput.value === lastMapAddress)) {
                    addressInput.value = `${exactAddress}\n${locationPicker.dataset.addressPrefix}: ${mapUrl}`;
                    lastMapAddress = addressInput.value;
                    addressInput.dispatchEvent(new Event('input', { bubbles: true }));
                }
            } catch (error) {
                if (error.name !== 'AbortError' && status) status.textContent = locationPicker.dataset.successText;
            }
        }, 450);
    };

    const lookupLocality = async (pin) => {
        localityController?.abort();
        const controller = new AbortController();
        localityController = controller;
        const timeout = window.setTimeout(() => controller.abort(), 3000);
        if (status) status.textContent = locationPicker.dataset.localityLoading;

        let suggestion = null;
        try {
            const response = await fetch(locationPicker.dataset.localityUrl, {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                signal: controller.signal,
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': form.elements._token.value,
                },
                body: JSON.stringify({ latitude: pin.lat, longitude: pin.lng }),
            });
            if (response.ok) ({ suggestion } = await response.json());
        } catch {
            // The pin is still usable with a manually entered address.
        } finally {
            window.clearTimeout(timeout);
            if (localityController === controller) localityController = null;
        }
        if (currentPin !== pin || manualMode) return;

        if (suggestion && cityInput && (!cityInput.value || cityInput.value === lastMapCity)) {
            cityInput.value = suggestion.city;
            lastMapCity = cityInput.value;
            dispatchShippingChange();
        }
        if (addressInput && (!addressInput.value.trim() || addressInput.value === lastMapAddress)) {
            addressInput.value = suggestion
                ? [...suggestion.address_lines, `${locationPicker.dataset.addressPrefix}: ${pin.url}`].join('\n')
                : '';
            lastMapAddress = addressInput.value;
            addressInput.dispatchEvent(new Event('input', { bubbles: true }));
        }
        if (status) {
            status.textContent = !suggestion ? locationPicker.dataset.localityMissing
                : suggestion.has_district ? locationPicker.dataset.successText : locationPicker.dataset.localityArea;
        }
    };

    const saveMapLocation = (latitude, longitude, zoom = false, restoring = false) => {
        if (marketMap && marketSaving) return;
        const lat = Number(latitude).toFixed(6);
        const lng = Number(longitude).toFixed(6);
        const mapUrl = `https://www.google.com/maps?q=${lat},${lng}`;
        const detected = marketMap && countryAt(Number(lat), Number(lng));
        if (!restoring && detected && detected !== marketMap.code) {
            if (marker && currentPin) marker.setLatLng([currentPin.lat, currentPin.lng]);
            if (!deliveryCountries[detected]) {
                pendingCountry = null;
                if (countryDialog.open) countryDialog.close();
                if (status) status.textContent = countryDialog.dataset.unavailable;
                return;
            }
            pendingCountry = { code: detected, lat, lng };
            countryDialog.querySelector('[data-map-country-message]').textContent =
                countryDialog.dataset.message.replace(':country', deliveryCountries[detected].name);
            countryDialog.querySelector('[data-map-country-apply]').disabled = false;
            if (!countryDialog.open) countryDialog.showModal();
            if (status) status.textContent = currentPin ? locationPicker.dataset.successText : '';
            return;
        }

        selectedOnMap = true;
        if (marketMap) {
            form.elements.latitude.value = lat;
            form.elements.longitude.value = lng;
        }
        if (cityInput && (!cityInput.value || cityInput.value === lastMapCity)) {
            cityInput.value = marketMap ? '' : nearestCity(Number(lat), Number(lng));
            lastMapCity = cityInput.value;
            cityInput.dispatchEvent(new Event('change', { bubbles: true }));
        }
        if (addressInput && (!addressInput.value.trim() || addressInput.value === lastMapAddress)) {
            addressInput.value = `${locationPicker.dataset.addressPrefix}: ${mapUrl}`;
            lastMapAddress = addressInput.value;
            addressInput.dispatchEvent(new Event('input', { bubbles: true }));
        } else if (marketMap && currentPin && addressInput?.value.includes(currentPin.url)) {
            addressInput.value = addressInput.value.replace(currentPin.url, mapUrl);
            addressInput.dispatchEvent(new Event('input', { bubbles: true }));
        }
        setMode('map');
        if (mapLink) {
            mapLink.href = mapUrl;
            mapLink.hidden = false;
        }
        if (status) status.textContent = locationPicker.dataset.successText;
        if (map) {
            if (!marker) {
                const markerIcon = mapLibrary.divIcon({
                    className: 'checkout-map-marker',
                    html: '<span aria-hidden="true"></span>',
                    iconSize: [36, 44],
                    iconAnchor: [18, 42],
                });
                marker = mapLibrary.marker([lat, lng], { draggable: true, icon: markerIcon }).addTo(map);
                marker.on('dragend', () => {
                    const point = marker.getLatLng();
                    saveMapLocation(point.lat, point.lng);
                });
            } else {
                marker.setLatLng([lat, lng]);
            }
            if (zoom || (!marketMap && map.getZoom() < 14)) map.setView([lat, lng], marketMap ? 13 : 16);
        }
        clearTimeout(reverseLookupTimer);
        reverseLookupController?.abort();
        currentPin = { lat, lng, url: mapUrl };
        if (lookupButton) lookupButton.hidden = false;
        if (marketMap) lookupLocality(currentPin);
    };
    // A pin, GPS grant or restored address is never permission to send exact coordinates to a geocoder.
    lookupButton?.addEventListener('click', () => {
        if (!manualMode && currentPin && window.confirm(lookupButton.dataset.privacy)) {
            lookupAddress(currentPin.lat, currentPin.lng, currentPin.url);
        }
    });

    let tilesFailed = false;
    function showStreetTiles(detailed) {
        if (!map || manualMode) return;
        removeStreetTiles();
        localPlaces?.remove();
        streetTiles = mapLibrary.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19, maxNativeZoom: detailed ? 19 : 11,
            crossOrigin: 'anonymous', referrerPolicy: 'origin', updateWhenIdle: true, keepBuffer: 1,
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap</a> contributors',
        });
        streetTiles.once('tileerror', () => {
            tilesFailed = true;
            removeStreetTiles();
            if (status && !marketMap) status.textContent = mapPanel.dataset.tilesFailure;
        });
        if (streetsButton) streetsButton.hidden = detailed;
        if (privateButton) privateButton.hidden = !detailed;
        streetTiles.addTo(map);
    }

    const initializeMap = async () => {
        if (!mapCanvas) return;
        if (mapLoading) mapLoading.hidden = false;
        try {
            const [{ default: L }] = await Promise.all([
                import('leaflet'),
                import('leaflet/dist/leaflet.css'),
            ]);
            mapLibrary = L;
            map = L.map(mapCanvas, {
                center: marketMap?.center || [24.2, 54.5],
                zoom: marketMap?.zoom || 7,
                minZoom: 6,
                maxBounds: marketMap ? L.latLngBounds(marketMap.bounds).extend(
                    Object.values(deliveryCountries).flatMap((country) => country.bounds)
                ).pad(0.3) : [[21.5, 50.5], [27.5, 57.5]],
            });
            if (marketMap) {
                map.attributionControl.addAttribution('<a href="/checkout-address-data/index.html">Address data</a>: &copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap contributors</a>, geoBoundaries, Wilayat, GeoNames');
            }
            // The first view is local: the country, city dots and their labels came from this page.
            localPlaces = L.layerGroup().addTo(map);
            for (const coordinates of Object.values(boundaries)) {
                L.geoJSON({ type: 'MultiPolygon', coordinates }, {
                    interactive: false, color: '#9a835b', weight: 1, fillColor: '#f2e6cc', fillOpacity: .8,
                }).addTo(localPlaces);
            }
            for (const place of places) {
                const text = document.createElement('span');
                text.textContent = place.value;
                L.circleMarker([place.latitude, place.longitude], { radius: 4, color: '#795b24', weight: 1, fillOpacity: .9 })
                    .bindTooltip(text, { direction: 'top', permanent: false }).addTo(localPlaces);
            }
            streetsButton?.addEventListener('click', () => {
                if (!manualMode && window.confirm(streetsButton.dataset.privacy)) showStreetTiles(true);
            });
            privateButton?.addEventListener('click', () => {
                if (marketMap) showStreetTiles(false);
                else removeStreetTiles();
                if (status) status.textContent = '';
            });
            map.on('click', ({ latlng }) => saveMapLocation(latlng.lat, latlng.lng, !marketMap));

            if (marketMap && !manualMode) showStreetTiles(false);
            const previousLocation = addressInput?.value.match(/[?&]q=(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)/);
            if (marketMap && form.elements.latitude.value && form.elements.longitude.value) {
                saveMapLocation(form.elements.latitude.value, form.elements.longitude.value, true, true);
            } else if (!marketMap && previousLocation) saveMapLocation(previousLocation[1], previousLocation[2], true);
        } catch {
            setMode('manual');
        } finally {
            if (mapLoading) mapLoading.hidden = true;
        }
    };

    currentLocationButton?.addEventListener('click', () => {
        if (marketMap && marketSaving) return;
        if (!navigator.geolocation) {
            if (status) status.textContent = locationPicker.dataset.errorText;
            return;
        }

        currentLocationButton.disabled = true;
        locationPicker.setAttribute('aria-busy', 'true');
        if (status) status.textContent = locationPicker.dataset.locatingText;

        const previousPin = currentPin;
        const attempt = locationAttempt;
        navigator.geolocation.getCurrentPosition(({ coords }) => {
            if (!marketMap || (!manualMode && attempt === locationAttempt && currentPin === previousPin && !pendingCountry)) {
                saveMapLocation(coords.latitude, coords.longitude, true);
            }
            finishLocationRequest();
        }, () => {
            if (status && (!marketMap || (!manualMode && attempt === locationAttempt && currentPin === previousPin && !pendingCountry))) {
                status.textContent = locationPicker.dataset.errorText;
            }
            finishLocationRequest();
        }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 });
    });

    manualModeButton?.addEventListener('click', () => setMode('manual'));
    mapModeButton?.addEventListener('click', () => setMode('map'));
    form?.addEventListener('submit', (event) => {
        if (!manualMode && (!selectedOnMap || localityController)) {
            event.preventDefault();
            event.stopImmediatePropagation();
            if (status) status.textContent = localityController ? locationPicker.dataset.localityLoading : locationPicker.dataset.selectText;
            locationPicker.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
    }, { capture: true });

    setMode(manualMode ? 'manual' : 'map');
    initializeMap();
}
