import './bootstrap';

const adminLocale = document.documentElement.lang === 'ar' ? 'ar' : 'en';
const adminTranslations = {
    en: {
        primaryImage: ' Primary image',
        remove: 'Remove',
        maxImageSize: 'the maximum size is 50 MB.',
        processingImages: 'Optimizing images…',
        imagesReady: 'Images are optimized and ready.',
        waitForImages: 'Wait until image optimization is complete.',
        invalidImageType: 'invalid image type.',
        saving: 'Saving...',
        choose: 'Choose',
        variantGroupRequired: 'Add at least one option group and one value first.',
        replaceVariants: 'Replace the current variants with the generated combinations?',
        removeOptionGroup: 'Remove this option group?',
        removeVariant: 'Remove this variant?',
    },
    ar: {
        primaryImage: ' الصورة الرئيسية',
        remove: 'حذف',
        maxImageSize: 'حجم الصورة يجب ألا يتجاوز 50 MB.',
        processingImages: 'جاري تحسين الصور…',
        imagesReady: 'تم تحسين الصور وهي جاهزة.',
        waitForImages: 'انتظر حتى ينتهي تحسين الصور.',
        invalidImageType: 'نوع الصورة غير صالح.',
        saving: 'جاري الحفظ...',
        choose: 'اختر',
        variantGroupRequired: 'أضف أولاً مجموعة خيارات واحدة وقيمة واحدة على الأقل.',
        replaceVariants: 'هل تريد استبدال المتغيرات الحالية بالتركيبات التي سيتم توليدها؟',
        removeOptionGroup: 'هل تريد حذف مجموعة الخيار هذه؟',
        removeVariant: 'هل تريد حذف هذا المتغير؟',
    },
};
const adminText = (key) => adminTranslations[adminLocale]?.[key] || adminTranslations.en[key] || key;

document.querySelectorAll('input[type="file"][accept*="image"], input[type="file"][accept*=".ico"]').forEach((input) => {
    const preview = document.createElement('div');
    preview.className = `upload-preview${input.multiple ? ' multiple' : ''}`;
    input.insertAdjacentElement('afterend', preview);
    const canChoosePrimary = input.matches('[data-product-images-input]');
    const status = document.createElement('small');
    status.className = 'upload-processing-status';
    status.setAttribute('role', 'status');
    preview.insertAdjacentElement('afterend', status);

    const preprocess = async (file) => {
        if (!file.type.match(/^image\/(jpeg|png|webp)$/) || typeof createImageBitmap !== 'function' || !window.DataTransfer) return file;
        const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
        const scale = Math.min(1, 2200 / Math.max(bitmap.width, bitmap.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(bitmap.width * scale));
        canvas.height = Math.max(1, Math.round(bitmap.height * scale));
        canvas.getContext('2d', { alpha: true }).drawImage(bitmap, 0, 0, canvas.width, canvas.height);
        bitmap.close();
        let blob;
        for (const quality of [.84, .78, .72, .66]) {
            blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/webp', quality));
            if (blob && blob.size <= 2 * 1024 * 1024) break;
        }
        if (!blob) return file;
        return new File([blob], file.name.replace(/\.[^.]+$/, '') + '.webp', { type: 'image/webp', lastModified: file.lastModified });
    };

    const renderPreview = () => {
        preview.replaceChildren();
        [...input.files].forEach((file, index) => {
            const item = document.createElement('div');
            item.className = 'upload-preview-item';
            const image = document.createElement('img');
            image.alt = file.name;
            image.src = URL.createObjectURL(file);
            image.addEventListener('load', () => URL.revokeObjectURL(image.src), { once: true });
            const meta = document.createElement('span');
            meta.textContent = `${file.name} (${Math.round(file.size / 1024)} KB)`;
            if (canChoosePrimary) {
                const primaryLabel = document.createElement('label');
                primaryLabel.className = 'upload-primary-choice';
                const primary = document.createElement('input');
                primary.type = 'radio';
                primary.name = 'primary_image_choice';
                primary.value = `new:${index}`;
                primary.checked = !document.querySelector('input[name="primary_image_choice"]:checked') && index === 0;
                primaryLabel.append(primary, document.createTextNode(adminText('primaryImage')));
                item.append(primaryLabel);
            }
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.textContent = adminText('remove');
            remove.addEventListener('click', () => {
                if (input.multiple && window.DataTransfer) {
                    const transfer = new DataTransfer();
                    [...input.files].forEach((candidate, candidateIndex) => {
                        if (candidateIndex !== index) transfer.items.add(candidate);
                    });
                    input.files = transfer.files;
                } else {
                    input.value = '';
                }
                renderPreview();
            });
            item.append(image, meta, remove);
            preview.append(item);
        });
    };

    input.addEventListener('change', async () => {
        const selected = [...input.files];
        const oversized = selected.find((file) => file.size > 50 * 1024 * 1024);
        const invalid = [...input.files].find((file) => ! file.type.startsWith('image/') && file.type !== 'image/x-icon');
        if (oversized || invalid) {
            window.alert(oversized ? `${oversized.name}: ${adminText('maxImageSize')}` : `${invalid.name}: ${adminText('invalidImageType')}`);
            input.value = '';
            status.textContent = '';
            renderPreview();
            return;
        }
        if (selected.some((file) => file.type.match(/^image\/(jpeg|png|webp)$/)) && typeof createImageBitmap === 'function' && window.DataTransfer) {
            status.textContent = adminText('processingImages');
            input.disabled = true;
            const form = input.form;
            if (form) form.dataset.imageProcessing = String(Number(form.dataset.imageProcessing || 0) + 1);
            try {
                const processed = await Promise.all(selected.map(preprocess));
                const transfer = new DataTransfer();
                processed.forEach((file) => transfer.items.add(file));
                input.files = transfer.files;
                status.textContent = adminText('imagesReady');
            } catch (error) {
                console.warn('Client image preprocessing unavailable; original files retained.', error);
                status.textContent = '';
            } finally {
                input.disabled = false;
                if (form) form.dataset.imageProcessing = String(Math.max(0, Number(form.dataset.imageProcessing || 1) - 1));
            }
        }
        renderPreview();
    });
});

const adminSidebar = document.querySelector('[data-admin-sidebar]');
const adminSidebarBackdrop = document.querySelector('[data-admin-sidebar-backdrop]');
const adminToggle = document.querySelector('[data-admin-toggle]');
const adminClose = document.querySelector('[data-admin-close]');
const isMobileAdmin = () => window.matchMedia('(max-width: 800px)').matches;
const setAdminSidebar = (open) => {
    adminSidebar?.classList.toggle('open', open);
    adminSidebarBackdrop?.classList.toggle('open', open);
    document.body.classList.toggle('admin-menu-open', open);
    adminToggle?.setAttribute('aria-expanded', open ? 'true' : 'false');
    adminSidebarBackdrop?.setAttribute('aria-hidden', open ? 'false' : 'true');
};

adminToggle?.addEventListener('click', () => setAdminSidebar(!adminSidebar?.classList.contains('open')));
adminClose?.addEventListener('click', () => setAdminSidebar(false));
adminSidebarBackdrop?.addEventListener('click', () => setAdminSidebar(false));
document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && adminSidebar?.classList.contains('open')) {
        setAdminSidebar(false);
    }
});
adminSidebar?.querySelectorAll('a').forEach((link) => {
    link.addEventListener('click', () => {
        if (isMobileAdmin()) setAdminSidebar(false);
    });
});
window.addEventListener('resize', () => {
    if (!isMobileAdmin()) setAdminSidebar(false);
});

const settingsNavigation = document.querySelector('[data-settings-nav]');
if (settingsNavigation) {
    const track = settingsNavigation.querySelector('.settings-section-nav-track');
    const links = [...settingsNavigation.querySelectorAll('[data-settings-nav-link]')];
    const sections = [...document.querySelectorAll('[data-settings-section]')];
    const prefersReducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    let activeId = '';

    const centerSettingsTab = (link) => {
        if (!track || !link) return;
        const trackRect = track.getBoundingClientRect();
        const linkRect = link.getBoundingClientRect();
        const horizontalOffset = (linkRect.left + linkRect.width / 2) - (trackRect.left + trackRect.width / 2);
        if (Math.abs(horizontalOffset) > 4) {
            track.scrollBy({ left: horizontalOffset, behavior: prefersReducedMotion ? 'auto' : 'smooth' });
        }
    };

    const activateSettingsSection = (sectionId) => {
        if (!sectionId || sectionId === activeId) return;
        activeId = sectionId;
        links.forEach((link) => {
            const active = link.hash === `#${sectionId}`;
            link.classList.toggle('is-active', active);
            if (active) {
                link.setAttribute('aria-current', 'location');
                centerSettingsTab(link);
            } else {
                link.removeAttribute('aria-current');
            }
        });
    };

    links.forEach((link) => link.addEventListener('click', (event) => {
        const sectionId = link.hash.slice(1);
        const target = document.getElementById(sectionId);
        if (!target) return;

        event.preventDefault();
        target.scrollIntoView({ behavior: prefersReducedMotion ? 'auto' : 'smooth', block: 'start' });
        if (window.location.hash !== link.hash) {
            window.history.pushState(null, '', link.hash);
        }
        activateSettingsSection(sectionId);
    }));

    const observer = new IntersectionObserver((entries) => {
        const visible = entries
            .filter((entry) => entry.isIntersecting)
            .sort((a, b) => b.intersectionRatio - a.intersectionRatio)[0];
        if (visible) activateSettingsSection(visible.target.id);
    }, { rootMargin: '-24% 0px -62% 0px', threshold: [0, .1, .25, .5] });

    sections.forEach((section) => observer.observe(section));
    activateSettingsSection(window.location.hash.slice(1) || sections[0]?.id);
}

document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement)) return;
    if (form.dataset.submitting === '1') {
        event.preventDefault();
        return;
    }
    if (Number(form.dataset.imageProcessing || 0) > 0) {
        event.preventDefault();
        window.alert(adminText('waitForImages'));
        return;
    }

    const confirmation = form.dataset.confirm;
    if (confirmation && !window.confirm(confirmation)) {
        event.preventDefault();
        return;
    }

    const submitter = event.submitter;
    form.dataset.submitting = '1';
    form.setAttribute('aria-busy', 'true');
    if (submitter instanceof HTMLButtonElement) {
        const originalNodes = [...submitter.childNodes].map((node) => node.cloneNode(true));
        const originalWidth = submitter.style.width;
        const width = submitter.getBoundingClientRect().width;
        const spinner = document.createElement('span');
        const label = document.createElement('span');
        spinner.className = 'admin-submit-spinner';
        spinner.setAttribute('aria-hidden', 'true');
        label.textContent = adminText('saving');
        submitter.style.width = width > 0 ? `${width}px` : originalWidth;
        submitter.replaceChildren(spinner, label);
        submitter.disabled = true;
        submitter.classList.add('loading');
        submitter.setAttribute('aria-busy', 'true');
        form.restoreAdminSubmit = () => {
            submitter.replaceChildren(...originalNodes);
            submitter.style.width = originalWidth;
            submitter.disabled = false;
            submitter.classList.remove('loading');
            submitter.removeAttribute('aria-busy');
        };
    }
});

window.addEventListener('pageshow', () => {
    document.querySelectorAll('form[data-submitting="1"]').forEach((form) => {
        form.restoreAdminSubmit?.();
        delete form.restoreAdminSubmit;
        delete form.dataset.submitting;
        form.removeAttribute('aria-busy');
    });
});

const toggle = document.querySelector('[data-variant-toggle]');
const variantSection = document.querySelector('[data-variant-section]');
const syncCountryPriceFields = (panel) => {
    const clear = Boolean(panel.querySelector('[data-clear-price]')?.checked);
    const hiddenVariant = Boolean(panel.closest('[data-variant-section]') && !toggle?.checked);
    panel.querySelectorAll('[data-country-amount]').forEach((input) => {
        input.disabled = hiddenVariant || clear;
    });
};
document.addEventListener('change', (event) => {
    if (event.target.matches('[data-clear-price]')) {
        syncCountryPriceFields(event.target.closest('[data-country-price]'));
    }
});
const syncVariantVisibility = () => {
    const visible = Boolean(toggle?.checked);
    variantSection?.classList.toggle('visible', visible);
    variantSection?.querySelectorAll('input, select, textarea, button').forEach((control) => {
        control.disabled = !visible || control.hasAttribute('data-preserve-variants');
    });
    document.querySelectorAll('[data-country-price]').forEach(syncCountryPriceFields);
};
toggle?.addEventListener('change', syncVariantVisibility);
syncVariantVisibility();

// Submit a separate sparse request so a pricing-only save cannot overwrite stock or media.
const priceOnlyButton = document.querySelector('[data-price-only-url]');
if (priceOnlyButton) {
    const actions = priceOnlyButton.closest('[data-price-only-actions]');
    const form = priceOnlyButton.form;
    const status = actions.querySelector('[data-price-only-message]');
    actions.hidden = false;
    priceOnlyButton.addEventListener('click', async () => {
        if (priceOnlyButton.disabled) return;
        const body = new FormData();
        body.set('_token', form.elements.namedItem('_token').value);
        body.set('_method', 'PATCH');
        body.set('country_price_form', '1');
        const submitted = [];
        for (const panel of form.querySelectorAll('[data-country-price]')) {
            const variant = panel.closest('[data-variant-index]');
            const id = variant?.querySelector('[data-variant-id]');
            if (variant && (!id?.value || id.disabled)) continue;
            const clear = panel.querySelector('[data-clear-price]');
            const amounts = [...panel.querySelectorAll('[data-country-amount]')];
            const regular = amounts.find((f) => f.dataset.countryAmount === 'price');
            const changed = amounts.filter((f) => f.value !== f.dataset.savedPrice);
            if (!clear.checked && !changed.length) continue;
            if (clear.checked) {
                body.set(clear.name, '1');
                submitted.push({panel, clear, amounts, cleared: true, sent: new Map(amounts.map((f) => [f, f.value]))});
            } else {
                if (regular.value === '' && regular.dataset.savedPrice !== '') {
                    status.textContent = priceOnlyButton.dataset.removeHint;
                    const details = panel.closest('details');
                    if (details) details.open = true;
                    clear.focus();
                    return;
                }
                const sent = new Map();
                for (const field of changed) {
                    if (!field.reportValidity()) return;
                    body.set(field.name, field.value);
                    sent.set(field, field.value);
                }
                submitted.push({panel, clear, amounts, cleared: false, sent});
            }
            if (id) body.set(id.name, id.value);
        }
        if (!submitted.length) {
            status.textContent = priceOnlyButton.dataset.unchanged;
            return;
        }
        body.set('country_price_form_complete', '1');
        status.textContent = '';
        priceOnlyButton.disabled = true;
        actions.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(priceOnlyButton.dataset.priceOnlyUrl, {
                method: 'POST', credentials: 'same-origin', redirect: 'error',
                headers: {Accept: 'application/json'}, body,
            });
            if (response.ok && (response.status === 204 || response.headers.get('content-type')?.includes('application/json'))) {
                for (const item of submitted) {
                    if (item.cleared) {
                        const stillClearing = item.clear.checked;
                        for (const field of item.amounts) {
                            field.dataset.savedPrice = '';
                            if (stillClearing && field.value === item.sent.get(field)) field.value = '';
                        }
                        item.clear.checked = false;
                        syncCountryPriceFields(item.panel);
                    } else {
                        for (const [field, value] of item.sent) field.dataset.savedPrice = value;
                    }
                }
                status.textContent = priceOnlyButton.dataset.saved;
            } else if (response.status === 422) {
                const {errors = {}} = await response.json();
                status.textContent = Object.values(errors).flat().join(' ') || priceOnlyButton.dataset.failed;
            } else {
                status.textContent = priceOnlyButton.dataset.failed;
            }
        } catch {
            status.textContent = priceOnlyButton.dataset.failed;
        } finally {
            priceOnlyButton.disabled = false;
            actions.removeAttribute('aria-busy');
        }
    });
}
const variants = document.querySelector('[data-variants]');
const variantGroups = document.querySelector('[data-variant-groups]');
const nextIndex = (elements, attribute) => Math.max(-1, ...[...elements].map((element) => Number(element.dataset[attribute]) || 0)) + 1;

const technicalKey = (value, fallback) => {
    const key = String(value || '')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, 50);
    return key || fallback;
};

const uniqueKey = (base, used) => {
    let candidate = base;
    let suffix = 2;
    while (used.has(candidate)) {
        candidate = `${base.slice(0, 46)}-${suffix}`;
        suffix += 1;
    }
    used.add(candidate);
    return candidate;
};

const getVariantGroups = () => {
    const usedGroupKeys = new Set();

    return [...document.querySelectorAll('.variant-group-row')].map((group, groupIndex) => {
        const names = {
            ar: group.querySelector('[data-group-field="name_ar"]')?.value.trim() || '',
            en: group.querySelector('[data-group-field="name_en"]')?.value.trim() || '',
        };
        const keyInput = group.querySelector('[data-group-field="key"]');
        const key = uniqueKey(
            technicalKey(names.en || names.ar || keyInput?.value, `option-${groupIndex + 1}`),
            usedGroupKeys,
        );
        if (keyInput) keyInput.value = key;

        const usedValueKeys = new Set();
        const values = [...group.querySelectorAll('.group-value-row')].map((value, valueIndex) => {
            const labels = {
                ar: value.querySelector('[data-value-field="label_ar"]')?.value.trim() || '',
                en: value.querySelector('[data-value-field="label_en"]')?.value.trim() || '',
            };
            const keyInput = value.querySelector('[data-value-field="key"]');
            const valueKey = uniqueKey(
                technicalKey(labels.en || labels.ar || keyInput?.value, `value-${valueIndex + 1}`),
                usedValueKeys,
            );
            if (keyInput) keyInput.value = valueKey;

            return { key: valueKey, labels };
        }).filter((value) => value.labels.en || value.labels.ar);

        return { key, names, values };
    }).filter((group) => group.names.en || group.names.ar);
};

const syncVariantOptionFields = () => {
    const groups = getVariantGroups();
    document.querySelectorAll('.variant-row').forEach((row) => {
        const container = row.querySelector('[data-variant-option-fields]');
        if (!container) return;
        const selected = Object.fromEntries([...container.querySelectorAll('select[data-group-key]')].map((select) => [select.dataset.groupKey, select.value]));
        const variantIndex = row.dataset.variantIndex;
        container.replaceChildren();
        groups.forEach((group) => {
            const label = document.createElement('label');
            label.textContent = group.names[adminLocale] || group.names.en || group.names.ar || group.key;
            const select = document.createElement('select');
            select.name = `variants[${variantIndex}][option_values][${group.key}]`;
            select.dataset.groupKey = group.key;
            select.required = true;
            select.append(new Option(adminText('choose'), ''));
            group.values.forEach((value) => select.append(new Option(value.labels[adminLocale] || value.labels.en || value.labels.ar || value.key, value.key)));
            select.value = selected[group.key] || '';
            label.append(select);
            container.append(label);
        });
    });
};

const addGroupValue = (group) => {
    const template = document.querySelector('#group-value-template');
    const container = group.querySelector('[data-group-values]');
    if (!template || !container) return;
    const groupIndex = group.dataset.groupIndex;
    const valueIndex = nextIndex(container.querySelectorAll('.group-value-row'), 'valueIndex');
    const fragment = template.content.cloneNode(true);
    const row = fragment.querySelector('.group-value-row');
    row.dataset.valueIndex = valueIndex;
    row.querySelectorAll('[data-value-field]').forEach((input) => {
        input.name = `variant_groups[${groupIndex}][values][${valueIndex}][${input.dataset.valueField}]`;
    });
    container.append(fragment);
};

document.querySelector('[data-add-variant-group]')?.addEventListener('click', () => {
    const template = document.querySelector('#variant-group-template');
    if (!template || !variantGroups) return;
    const groupIndex = nextIndex(variantGroups.querySelectorAll('.variant-group-row'), 'groupIndex');
    const fragment = template.content.cloneNode(true);
    const group = fragment.querySelector('.variant-group-row');
    group.dataset.groupIndex = groupIndex;
    group.querySelectorAll('[data-group-field]').forEach((input) => {
        input.name = `variant_groups[${groupIndex}][${input.dataset.groupField}]`;
    });
    variantGroups.append(fragment);
    addGroupValue(variantGroups.lastElementChild);
});

const addVariant = () => {
    const template = document.querySelector('#variant-template');
    if (!template || !variants) return null;
    const index = nextIndex(variants.querySelectorAll('.variant-row'), 'variantIndex');
    const fragment = template.content.cloneNode(true);
    const row = fragment.querySelector('.variant-row');
    row.dataset.variantIndex = index;
    fragment.querySelectorAll('[data-name]').forEach((input) => {
        input.name = `variants[${index}][${input.dataset.name}]`;
        input.removeAttribute('data-name');
    });
    row.querySelectorAll('[data-variant-price-name]').forEach((input) => {
        input.name = `variants[${index}]${input.dataset.variantPriceName}`;
        input.removeAttribute('data-variant-price-name');
    });
    variants.appendChild(fragment);
    syncVariantOptionFields();
    return variants.lastElementChild;
};

document.querySelector('[data-add-variant]')?.addEventListener('click', addVariant);

const combinations = (groups) => groups.reduce(
    (result, group) => result.flatMap((combination) => group.values.map((value) => [...combination, { group, value }])),
    [[]],
);

document.querySelector('[data-generate-variants]')?.addEventListener('click', () => {
    const groups = getVariantGroups();
    if (!groups.length || groups.some((group) => !group.values.length)) {
        window.alert(adminText('variantGroupRequired'));
        return;
    }
    if (variants.children.length && !window.confirm(adminText('replaceVariants'))) return;
    variants.replaceChildren();
    combinations(groups).forEach((combination) => {
        const row = addVariant();
        if (!row) return;
        combination.forEach(({ group, value }) => {
            const select = row.querySelector(`select[data-group-key="${CSS.escape(group.key)}"]`);
            if (select) select.value = value.key;
        });
        const labels = (locale) => combination.map(({ value }) => value.labels[locale] || value.labels.en || value.labels.ar || value.key).join(' - ');
        row.querySelector('[data-variant-field="name_ar"]').value = labels('ar');
        row.querySelector('[data-variant-field="name_en"]').value = labels('en');
        const price = row.querySelector('[data-variant-field="price"]');
        const productPrice = document.querySelector('input[name="price"]')?.value;
        if (price && !price.value && productPrice) price.value = productPrice;
    });
});

document.addEventListener('click', (event) => {
    const addValue = event.target.closest('[data-add-group-value]');
    if (addValue) addGroupValue(addValue.closest('.variant-group-row'));
    const removeValue = event.target.closest('[data-remove-group-value]');
    if (removeValue) {
        removeValue.closest('.group-value-row')?.remove();
        syncVariantOptionFields();
    }
    const removeGroup = event.target.closest('[data-remove-variant-group]');
    if (removeGroup && window.confirm(adminText('removeOptionGroup'))) {
        removeGroup.closest('.variant-group-row')?.remove();
        syncVariantOptionFields();
    }
    const removeVariant = event.target.closest('[data-remove-variant]');
    if (removeVariant && window.confirm(adminText('removeVariant'))) removeVariant.closest('.variant-row')?.remove();
});

variantGroups?.addEventListener('input', syncVariantOptionFields);
document.querySelectorAll('.admin-form').forEach((form) => form.addEventListener('submit', getVariantGroups));
