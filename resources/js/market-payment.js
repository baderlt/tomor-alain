import './storefront-activity';

// Private same-origin simulator. Never contacts a payment provider or reads customer/payment credentials.
for(const group of document.querySelectorAll('[data-payment-actions]')){
    const forms=[...group.querySelectorAll('form')];
    const buttons=forms.map(f=>f.querySelector('button[type=submit]'));
    const status=group.querySelector('[data-payment-action-status]');
    let submitting=false;
    for(const form of forms) form.addEventListener('submit',event=>{
        if(submitting){event.preventDefault();return;}
        submitting=true;buttons.forEach(b=>b.disabled=true);group.setAttribute('aria-busy','true');
        if(status)status.textContent=group.dataset.busyText;
    });
    window.addEventListener('pageshow',event=>{if(event.persisted){submitting=false;buttons.forEach(b=>b.disabled=false);group.removeAttribute('aria-busy');if(status)status.textContent='';}});
}
