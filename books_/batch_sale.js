(() => {
    const dialog = document.getElementById('kh-sale-dialog');
    if (!dialog) return;
    const form = document.getElementById('kh-batch-sale');
    const rows = document.getElementById('kh-sale-lines');
    const search = document.getElementById('kh-sale-search');
    const results = document.getElementById('kh-sale-results');
    const feedback = document.getElementById('kh-sale-feedback');
    const submit = form.querySelector('[type="submit"]');
    const close = document.getElementById('kh-sale-cancel');
    const type = form.elements.namedItem('transaction_type');
    const customer = form.elements.namedItem('customer_id');
    const paymode = form.elements.namedItem('paymode_id');
    const items = JSON.parse(document.getElementById('kh-sale-items').textContent);
    const canSetPrice = form.dataset.canSetPrice === '1';
    let sending = false;
    let unresolved = false;
    let lineIndex = 0;

    function updateMode() {
        const credit = type.value === 'credit_sale';
        customer.required = credit;
        paymode.required = !credit;
        paymode.disabled = credit;
        document.getElementById('kh-sale-paymode_id').hidden = credit;
    }

    function updateTotal() {
        let total = 0;
        for (const row of rows.rows) total += Math.round((Number(row.querySelector('.kh-line-amount').value) || 0) * 100);
        document.getElementById('kh-sale-total').textContent = (total / 100).toLocaleString('en-UG', {minimumFractionDigits:2});
        submit.disabled = sending || !rows.rows.length;
    }

    function numberField(name, minimum, maximum, step, value, label) {
        const field = document.createElement('input');
        Object.assign(field, {type:'number', name, min:minimum, max:maximum, step, value, required:true, className:'form-control form-control-sm'});
        field.setAttribute('aria-label', label);
        return field;
    }

    function addItem(item) {
        const existing = [...rows.rows].find(row => row.dataset.item === String(item.id));
        if (existing) {
            existing.querySelector('.kh-line-quantity').focus();
            return;
        }
        if (rows.rows.length >= 50) {
            feedback.textContent = 'Save this sale before adding more than 50 items.';
            return;
        }
        const row = rows.insertRow();
        row.dataset.item = item.id;
        const prefix = 'lines[' + lineIndex++ + ']';
        const itemCell = row.insertCell();
        itemCell.textContent = item.name + (item.units ? ' · ' + item.units : '');
        const itemId = document.createElement('input');
        Object.assign(itemId, {type:'hidden', name:prefix + '[item]', value:item.id});
        itemCell.append(itemId);
        const quantity = numberField(prefix + '[quantity]',1,2147483647,1,1,'Quantity for ' + item.name);
        quantity.classList.add('kh-line-quantity');
        row.insertCell().append(quantity);
        const rate = row.insertCell();
        const total = row.insertCell();
        const fixed = Number(item.sale_price) > 0;
        const amount = numberField(prefix + '[amount]',0.01,99999999.99,0.01,'','Amount for ' + item.name);
        amount.classList.add('kh-line-amount');
        amount.readOnly = fixed;
        total.append(amount);
        if (!fixed && canSetPrice) {
            const label = document.createElement('label');
            label.className = 'small d-block mb-0';
            const checkbox = document.createElement('input');
            Object.assign(checkbox,{type:'checkbox',name:prefix + '[fix_price]',value:'1'});
            label.append(checkbox, ' Keep as fixed unit price');
            total.append(label);
        }
        function updateLine() {
            const count = Number(quantity.value);
            if (fixed) amount.value = count > 0 ? (Math.round(Number(item.sale_price) * 100) * count / 100).toFixed(2) : '';
            const unitRate = fixed ? Number(item.sale_price) : Number(amount.value) / count;
            rate.textContent = Number.isFinite(unitRate) && unitRate > 0 ? unitRate.toFixed(2) : '—';
            updateTotal();
        }
        quantity.addEventListener('input',updateLine);
        amount.addEventListener('input',updateLine);
        const remove = document.createElement('button');
        Object.assign(remove,{type:'button',textContent:'Remove',className:'btn btn-sm btn-outline-danger'});
        remove.addEventListener('click',() => { row.remove(); updateTotal(); });
        row.insertCell().append(remove);
        updateLine();
        search.value = '';
        results.replaceChildren();
        quantity.focus();
    }

    search.addEventListener('input',() => {
        const term = search.value.trim().toLowerCase();
        results.replaceChildren();
        if (!term) return;
        const matches = items.filter(item => item.name.toLowerCase().includes(term)).slice(0,15);
        if (!matches.length) { results.textContent = 'No items match.'; return; }
        matches.forEach(item => {
            const option = document.createElement('button');
            Object.assign(option,{type:'button',className:'list-group-item list-group-item-action',
                textContent:item.name + (item.units ? ' · ' + item.units : '') + (Number(item.sale_price) > 0 ? ' · UGX ' + Number(item.sale_price).toFixed(2) : '')});
            option.addEventListener('click',() => addItem(item));
            results.append(option);
        });
    });
    document.getElementById('kh-sale-open').addEventListener('click',() => { dialog.showModal(); search.focus(); });
    close.addEventListener('click',() => dialog.close());
    dialog.addEventListener('cancel', event => { if (sending) event.preventDefault(); });
    type.addEventListener('change',updateMode);
    form.addEventListener('submit',async event => {
        event.preventDefault();
        if (sending || !rows.rows.length) return;
        const payload = new FormData(form);
        sending = true;
        close.disabled = true;
        feedback.textContent = '';
        updateTotal();
        try {
            const response = await fetch(form.action,{method:'POST',body:payload,headers:{Accept:'application/json'}});
            const result = await response.json();
            if (result.success) { window.location.reload(); return; }
            if (!result.message || response.status >= 500) throw new Error();
            unresolved = false;
            feedback.textContent = result.message;
        } catch (_) {
            unresolved = true;
            feedback.textContent = 'Save could not be confirmed. Retry the same sale without changing its details, or check Recent multi-item sales after reloading.';
        } finally {
            sending = false;
            close.disabled = false;
            submit.textContent = unresolved ? 'Retry same sale' : 'Save sale';
            updateTotal();
        }
    });
    updateMode();
})();
