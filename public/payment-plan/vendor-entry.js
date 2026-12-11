(() => {
    const form = document.getElementById('form-payment');
    const select = form?.querySelector('select[name="vendor_toko"]');
    const template = document.getElementById('payment-vendor-entry');
    if (!select || !template) return;

    const nativeEntry = template.content.cloneNode(true);
    const vendor = nativeEntry.querySelector('input');
    const label = select.previousElementSibling;
    if (label?.tagName === 'LABEL') label.htmlFor = vendor.id;

    select.removeAttribute('name');
    select.removeAttribute('required');
    select.setAttribute('data-vendor-entry', '');
    select.before(nativeEntry);

    vendor.addEventListener('input', () => {
        for (const name of ['ref_bill_number', 'ref_po_number']) {
            const reference = form.elements.namedItem(name);
            if (reference) reference.value = '';
        }
    });

    vendor.addEventListener('change', () => {
        if (!window.jQuery?.fn?.select2) return;

        // Reuse the existing Bill/PO selection behavior for the native field.
        window.jQuery(select).trigger({
            type: 'select2:select',
            params: { data: { id: vendor.value.trim() } },
        });
    });
})();
