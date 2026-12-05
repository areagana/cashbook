(() => {
    const form = document.getElementById('kh-batch-sale');
    if (!form) return;
    // The named action field shadows HTMLFormElement.action.
    const saveUrl = new URL(form.getAttribute('action'), window.location.href);
    const rows = document.getElementById('kh-sale-lines');
    const search = document.getElementById('kh-sale-search');
    const results = document.getElementById('kh-sale-results');
    const feedback = document.getElementById('kh-sale-feedback');
    const submit = form.querySelector('[type="submit"]');
    const type = form.elements.namedItem('transaction_type');
    const typeButtons = [...document.querySelectorAll('[data-kh-sale-type]')];
    const customer = form.elements.namedItem('customer_id');
    const paymode = form.elements.namedItem('paymode_id');
    const items = JSON.parse(document.getElementById('kh-sale-items').textContent);
    let sending = false;
    let unresolved = false;
    let lastSubmission = null;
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
        for (const row of rows.rows) total += Number(row.dataset.cents || 0);
        document.getElementById('kh-sale-total').textContent = (total / 100).toLocaleString('en-UG', {minimumFractionDigits:2});
        typeButtons.forEach(button => { button.disabled = sending || unresolved; });
        submit.disabled = !type.value || sending || !rows.rows.length || [...rows.rows].some(row => !Number(row.dataset.cents));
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
        const quantity = numberField(prefix + '[quantity]',0.01,99999999.99,0.01,1,'Quantity for ' + item.name);
        quantity.classList.add('kh-line-quantity');
        row.insertCell().append(quantity);
        const fixed = Number(item.sale_price) > 0;
        const rate = numberField(prefix + '[rate]', 0.01, 99999999.99, 0.01, fixed ? Number(item.sale_price).toFixed(2) : '', 'Unit rate for ' + item.name);
        rate.readOnly = fixed;
        row.insertCell().append(rate);
        const total = row.insertCell();
        const amount = document.createElement('output');
        total.append(amount);
        function updateLine() {
            const quantityHundredths = Math.round(Number(quantity.value) * 100);
            const price = Math.round(Number(rate.value) * 100);
            const product = quantityHundredths * price;
            const cents = Math.floor((product + 50) / 100);
            const valid = quantity.checkValidity() && rate.checkValidity()
                && quantityHundredths > 0 && price > 0 && Number.isSafeInteger(product) && cents > 0 && cents <= 9999999999;
            amount.textContent = valid ? (cents / 100).toLocaleString('en-UG', {minimumFractionDigits: 2, maximumFractionDigits: 2}) : '—';
            row.dataset.cents = valid ? String(cents) : '';
            updateTotal();
        }
        quantity.addEventListener('input', updateLine);
        rate.addEventListener('input', updateLine);
        const remove = document.createElement('button');
        Object.assign(remove,{type:'button',textContent:'Remove',className:'btn btn-sm btn-outline-danger'});
        remove.addEventListener('click',() => { row.remove(); updateTotal(); });
        row.insertCell().append(remove);
        updateLine();
        search.value = '';
        results.replaceChildren();
        quantity.focus();
    }

    const exactIdentifier = (item, term) => item.identifiers.some(code => code.toLowerCase() === term);

    search.addEventListener('keydown', event => {
        if (event.key !== 'Enter') return;
        event.preventDefault();
        const term = search.value.trim().toLowerCase();
        if (!term) return;
        const matches = items.filter(item => exactIdentifier(item, term));
        if (matches.length === 1) addItem(matches[0]);
        else if (matches.length > 1) feedback.textContent = 'More than one item has that code. Select the correct item below.';
    });
    search.addEventListener('input',() => {
        const term = search.value.trim().toLowerCase();
        results.replaceChildren();
        if (!term) return;
        const matches = items.filter(item => item.name.toLowerCase().includes(term)
            || item.identifiers.some(code => code.toLowerCase().includes(term)))
            .sort((a, b) => Number(exactIdentifier(b, term)) - Number(exactIdentifier(a, term))).slice(0,15);
        if (!matches.length) { results.textContent = 'No items match.'; return; }
        matches.forEach(item => {
            const option = document.createElement('button');
            Object.assign(option,{type:'button',className:'list-group-item list-group-item-action',
                textContent:item.name + (item.identifiers.length ? ' · ' + item.identifiers.join(' / ') : '') + (item.units ? ' · ' + item.units : '') + (Number(item.sale_price) > 0 ? ' · UGX ' + Number(item.sale_price).toFixed(2) : '')});
            option.addEventListener('click',() => addItem(item));
            results.append(option);
        });
    });
    typeButtons.forEach(button => {
        button.addEventListener('click', () => {
            if (sending || unresolved) return;
            const selected = button.dataset.khSaleType;
            type.value = type.value === selected ? '' : selected;
            form.hidden = !type.value;
            typeButtons.forEach(option => {
                const active = option.dataset.khSaleType === type.value;
                option.setAttribute('aria-expanded', String(active));
                option.classList.toggle('btn-primary', active);
                option.classList.toggle('btn-outline-primary', !active);
            });
            updateMode();
            updateTotal();
        });
    });
    form.addEventListener('submit',async event => {
        event.preventDefault();
        if (form.hidden || sending || submit.disabled) return;
        const payload = new FormData(form);
        const fingerprint = JSON.stringify([...payload]);
        if (unresolved && lastSubmission !== fingerprint) {
            feedback.textContent = 'Restore the original sale details before retrying, or check Recent multi-item sales in another tab.';
            return;
        }
        lastSubmission = fingerprint;
        sending = true;
        feedback.textContent = '';
        updateTotal();
        try {
            const response = await fetch(saveUrl,{method:'POST',body:payload,headers:{Accept:'application/json'}});
            let result;
            try {
                result = await response.json();
            } catch (_) {
                throw new Error(response.redirected ? 'The save endpoint redirected. Check whether your session expired.'
                    : 'The save endpoint returned HTTP ' + response.status + ' without a sale result.');
            }
            if (result.success) { window.location.assign(form.dataset.returnUrl); return; }
            if (typeof result.message !== 'string') throw new Error('The save result was incomplete.');
            unresolved = result.uncertain === true;
            feedback.textContent = result.message;
        } catch (error) {
            unresolved = true;
            feedback.textContent = (error.message || 'The save response was interrupted.') +
                ' Check Recent multi-item sales before retrying this sale.';
        } finally {
            sending = false;
            submit.textContent = unresolved ? 'Retry same sale' : 'Save sale';
            updateTotal();
        }
    });
    updateMode();
})();
