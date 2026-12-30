(() => {
    const panel = document.getElementById('tab-shipment');
    if (!panel || panel.dataset.ready) return;
    panel.dataset.ready = '1';
    const result = panel.querySelector('#ocn-cdek-result');
    const order = panel.querySelector('[name="order_id"]');
    order.addEventListener('input', () => result.replaceChildren());
    panel.addEventListener('click', async event => {
        const button = event.target.closest('button[data-action]');
        if (!button || order.readOnly || !order.value || !order.reportValidity()) return;
        const body = new FormData(document.getElementById('ocn-cdek-actions'));
        body.set('action', button.dataset.action);
        order.readOnly = true;
        button.disabled = true;
        result.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(panel.dataset.url, {method: 'POST', body, redirect: 'error'});
            if (!response.ok) throw new Error();
            if ((response.headers.get('content-type') || '').startsWith('application/pdf')) {
                const link = document.createElement('a');
                link.href = URL.createObjectURL(await response.blob());
                link.download = 'cdek-' + order.value + '.pdf';
                link.click();
                setTimeout(() => URL.revokeObjectURL(link.href), 60000);
            } else {
                result.innerHTML = await response.text();
            }
        } catch {
            result.textContent = panel.dataset.error;
        } finally {
            button.disabled = false;
            order.readOnly = false;
            result.removeAttribute('aria-busy');
        }
    });
})();
