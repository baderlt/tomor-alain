// A private, same-origin schematic: never send coordinates to a map-tile or geocoding service.
const root = document.querySelector('[data-delivery-root]');
if (root) mountDelivery(root);

function mountDelivery(root) {
    const $ = (s) => root.querySelector(s);
    const selector = $('[data-delivery-country-form]');
    const form = $('[data-delivery-review-form]');
    if (!selector || !form) return;
    const market = root.dataset.current;
    const catalog = JSON.parse(root.dataset.marketMeta || '{}');
    const config = catalog[market] || {};
    const mapCatalog=JSON.parse(root.dataset.mapMeta||'{}'), cityNames=JSON.parse(root.dataset.placeNames||'{}'), countryNames=JSON.parse(root.dataset.countryNames||'{}');
    const messages = $('[data-delivery-messages]').dataset;
    const f = (n) => form.elements.namedItem(n);
    const c = (n) => selector.elements.namedItem(n);
    const consent = c('confirm_change');
    const switchBox = $('[data-switch-box]');
    const countryStatus = $('[data-country-status]');
    const countryCancel = $('[data-switch-cancel]');
    const suggestions = $('[data-country-suggestion]');
    const note = $('[data-delivery-form-note]');
    let prefixEdited = false;
    const typed = () => ['city','area','address','postal_code','latitude','longitude'].some(k => f(k).value.trim() !== '');
    const savedLocation = typed() || root.dataset.priorCity === '1';
    const needsConsent = () => c('country').value !== market && (typed() || savedLocation);
    function countryState() {
        switchBox.hidden = !needsConsent();
        countryCancel.hidden = !needsConsent();
        consent.required = needsConsent();
        if (!needsConsent()) consent.checked = false;
    }
    function selectCountry(value) {
        c('country').value = value;
        consent.checked = false;
        countryStatus.textContent = '';
        countryState();
    }
    c('country').addEventListener('change', () => selectCountry(c('country').value));
    countryCancel.addEventListener('click', () => { selectCountry(market); c('country').focus(); });
    selector.addEventListener('submit', event => {
        const target = c('country').value;
        if (needsConsent() && !consent.checked) {
            event.preventDefault(); countryStatus.textContent = messages.confirm;
            consent.focus(); return;
        }
        for (const k of ['contact_country','phone','city','area','address','postal_code']) c(k).value = f(k).value;
        if (!f('phone').value.trim() && !prefixEdited && f('contact_country').value === market) c('contact_country').value = target;
    });
    f('contact_country').addEventListener('change', () => {
        prefixEdited = true;
        suggestions.hidden = !(f('contact_country').value in catalog) || f('contact_country').value === market;
    });
    $('[data-accept-suggestion]').addEventListener('click', () => {
        selectCountry(f('contact_country').value); suggestions.hidden = true;
        if (needsConsent()) consent.focus(); else selector.querySelector('[type=submit]').focus();
    });
    $('[data-dismiss-suggestion]').addEventListener('click', () => { suggestions.hidden = true; f('phone').focus(); });
    form.addEventListener('submit', e => {
        if (c('country').value !== market) {
            e.preventDefault(); countryStatus.textContent = messages.switchFirst; c('country').focus();
        }
    });
    function dirty() {
        if (root.dataset.ready === '1') {
            root.dataset.ready = '0';
            for (const s of ['[data-reviewed]','[data-delivery-test-order]','[data-external-map]','[data-stage-order-panel]']) { const el = $(s); if (el) el.hidden = true; }
            note.textContent = messages.changed;
        }
        countryState();
    }
    form.addEventListener('input', dirty); form.addEventListener('change', dirty);
    const stageForms = [...root.querySelectorAll('[data-staged-order]')];
    if(stageForms.length){
        const buttons=stageForms.map(f=>f.querySelector('button[type=submit]'));
        // Progressive enhancement only; server binds the reviewed facts, revision, and idempotency key.
        let pending=false;
        const reviewedFields=[...form.elements].filter(node=>node.name && !node.disabled && node.type!=='hidden');
        const differsFromReview=()=>reviewedFields.some(node=>{
            if(node.type==='checkbox')return node.checked!==node.defaultChecked;
            if(node.tagName==='SELECT')return node.value!==([...node.options].find(opt=>opt.defaultSelected)||node.options[0])?.value;
            return node.value!==node.defaultValue;
        });
        for(const stageForm of stageForms) stageForm.addEventListener('submit',event=>{
            if(pending){event.preventDefault();return;}
            if(root.dataset.ready!=='1' || c('country').value!==market || differsFromReview()){
                event.preventDefault();dirty();note.textContent=messages.changed;note.tabIndex=-1;note.focus();return;
            }
            pending=true;buttons.forEach(b=>b.disabled=true);stageForm.setAttribute('aria-busy','true');stageForm.querySelector('[data-stage-submit-status]').textContent=stageForm.dataset.busyText;
        });
        window.addEventListener('pageshow',event=>{if(event.persisted){pending=false;buttons.forEach(b=>b.disabled=false);stageForms.forEach(f=>{f.removeAttribute('aria-busy');f.querySelector('[data-stage-submit-status]').textContent='';});}});
    }
    countryState();
    const opt = $('[data-pin-options]');
    const status = $('[data-map-status]');
    const warning = $('[data-point-warning]');
    const canvas = $('[data-delivery-map]');
    const openMap = $('[data-delivery-map-open]');
    const gps = $('[data-delivery-gps]');
    const clear = $('[data-clear-pin]');
    const normalize = (value) => value.trim().replace(/[٠-٩]/g, d => String(d.charCodeAt(0)-1632)).replace(/[۰-۹]/g, d => String(d.charCodeAt(0)-1776)).replace(/[٫,]/g,'.');
    const xy = () => {
        const pair = ['latitude','longitude'].map(k => normalize(f(k).value));
        if (pair.some(v => !/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)$/.test(v))) return null;
        const [y,x] = pair.map(Number); return Math.abs(y)<=90 && Math.abs(x)<=180 ? [y,x] : null;
    };
    const isInside = (point,b) => b && point[0]>=b[0][0] && point[0]<=b[1][0] && point[1]>=b[0][1] && point[1]<=b[1][1];
    let gpsRequest=0, map, marker, L, mapPromise, street, attribution;
    const streetButton = $('[data-street-map]'), privateButton = $('[data-private-map]');
    function disableStreets() {
        if (street) { street.off('tileerror'); street.remove(); street=null; }
        if (attribution) { attribution.remove(); attribution=null; }
        streetButton.hidden=false; privateButton.hidden=true;
    }
    function showStreets() {
        if (!map || street) return;
        // Only an explicit opt-in here may load remote images. No geocoder, coordinates or address query.
        attribution=L.control.attribution({prefix:false}).addTo(map);
        attribution.addAttribution('&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer nofollow">OpenStreetMap</a> contributors');
        street=L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {maxZoom:19, referrerPolicy:'origin', updateWhenIdle:true, keepBuffer:1});
        street.once('tileerror',()=>{disableStreets();status.textContent=messages.tilesFail;});
        streetButton.hidden=true;privateButton.hidden=false;status.textContent=messages.tilesOn;street.addTo(map);
        if (xy()) map.setView(xy(),Math.max(16,map.getZoom()));
    }
    streetButton.addEventListener('click',showStreets);
    privateButton.addEventListener('click',()=>{disableStreets();status.textContent='';});
    function pointState() {
        const point = xy();
        clear.hidden = !f('latitude').value && !f('longitude').value;
        // A bounding box is not a border: overlap with a neighbour is explicitly treated as uncertain.
        const near=$('[data-near-point]');
        // Orientation only, never infer an address, change the selected country, or set shipping.
        const places=point ? Object.entries(mapCatalog).flatMap(([code,c])=>Object.entries(c.places||{}).map(([name,[y,x]])=>{
            const rad=Math.PI/180,dy=(y-point[0])*rad,dx=(x-point[1])*rad;
            const a=Math.sin(dy/2)**2+Math.cos(point[0]*rad)*Math.cos(y*rad)*Math.sin(dx/2)**2;
            return {code,name,km:12742*Math.asin(Math.sqrt(Math.min(1,a)))};
        })).sort((a,b)=>a.km-b.km) : [];
        const closest=places[0], relevant=closest && closest.km<=12;
        const border=places.some(p=>p.code!==market && p.km<=15);
        if(near) near.textContent=relevant ? messages.near.replace(':city',cityNames[closest.name]||closest.name).replace(':country',countryNames[closest.code]||closest.code) : '';
        warning.hidden = !point || (isInside(point,config.bounds) && relevant && closest.code===market && !border);
        if (!point && marker) { marker.remove(); marker=null; }
        if (point && map) drawPin(point);
    }
    function writePoint(point, feedback) {
        f('latitude').value = point ? point[0].toFixed(6) : '';
        f('longitude').value = point ? point[1].toFixed(6) : '';
        f('location_confirmed').checked = false; pointState(); dirty(); status.textContent = feedback || '';
    }
    function drawPin(point) {
        if (marker) { marker.setLatLng(point); return; }
        const icon=L.divIcon({className:'delivery-marker',html:'<i aria-hidden="true"></i>',iconSize:[24,24],iconAnchor:[12,12]});
        marker=L.marker(point,{icon,draggable:true,title:opt.querySelector('summary').textContent}).addTo(map);
        marker.on('dragend',()=>{ ++gpsRequest;const {lat,lng}=marker.getLatLng();writePoint([lat,lng],messages.pinDone); });
    }
    async function loadMap() {
        if (map) { map.invalidateSize(); return; }
        if (mapPromise) return mapPromise;
        mapPromise=(async()=>{
            const [module] = await Promise.all([import('leaflet'),import('leaflet/dist/leaflet.css')]); L=module.default||module;
            canvas.hidden=false;
            map=L.map(canvas,{scrollWheelZoom:false,attributionControl:false,minZoom:2,maxZoom:19,worldCopyJump:false});
            map.setView(config.center||[24,53], config.zoom||6);
            if (config.bounds) {
                // Bounds simply frame the selected country; this is not a political border or coverage polygon.
                map.fitBounds(config.bounds, {padding:[12,12]});
            }
            for (const [city,pt] of Object.entries(config.places||{})) {
                if (!Array.isArray(pt)||pt.length!==2) continue;
                const name=document.createElement('span');name.textContent=cityNames[city]||city;
                L.circleMarker(pt,{radius:3,color:'#71582f',fillOpacity:1,weight:1}).addTo(map)
                    .bindTooltip(name,{permanent:false,opacity:1,direction:'top'});
                const cityLabel=document.createElement('span');cityLabel.className='delivery-city-label';cityLabel.textContent=cityNames[city]||city;
                L.marker(pt,{icon:L.divIcon({className:'delivery-city-label-wrap',html:cityLabel,iconAnchor:[-6,9]}),interactive:false,keyboard:false}).addTo(map);
            }
            map.on('click',e=>{ ++gpsRequest;writePoint([e.latlng.lat,e.latlng.lng],messages.pinDone); });
            openMap.hidden=true; $('[data-map-instructions]').hidden=false; $('[data-street-tools]').hidden=false;
            pointState();
            if (xy() && !map.getBounds().contains(xy())) map.panTo(xy());
        })().catch(()=>{ status.textContent=messages.mapFailed; if(map)map.remove();map=null;canvas.hidden=true;mapPromise=null; });
        return mapPromise;
    }
    // Do not load Leaflet, select a pin, or request device location on page load.
    $('[data-map-tools]').hidden=false;
    openMap.addEventListener('click',loadMap);
    opt.addEventListener('toggle',()=>{ if(opt.open && map)requestAnimationFrame(()=>map.invalidateSize()); });
    gps.addEventListener('click',()=>{
        if (!navigator.geolocation) { status.textContent=messages.gpsFail; return; }
        const id=++gpsRequest;disableStreets();status.textContent=messages.gpsWait;
        navigator.geolocation.getCurrentPosition(({coords})=>{
            if(id!==gpsRequest)return;
            if(!Number.isFinite(coords.latitude)||!Number.isFinite(coords.longitude)) { status.textContent=messages.gpsFail;return; }
            const point=[coords.latitude,coords.longitude];
            writePoint(point,messages.gpsPrecision);
            if(map){ disableStreets(); map.panTo(point); }
        },()=>{if(id===gpsRequest)status.textContent=messages.gpsFail;},{enableHighAccuracy:false,timeout:8000,maximumAge:0});
    });
    clear.addEventListener('click',()=>{ ++gpsRequest;writePoint(null,'');});
    for(const k of ['latitude','longitude']) f(k).addEventListener('input',()=>{++gpsRequest;f('location_confirmed').checked=false;pointState();});
    pointState();
}
