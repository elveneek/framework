(() => {
    const fieldName = /^data\[([^\]]+)\]\[([^\]]+)\]\[([^\]]+)\]$/;

    function collect(form) {
        const data = Object.create(null);
        for (const [name, value] of new FormData(form)) {
            const parts = fieldName.exec(name);
            if (!parts || typeof value !== 'string') continue;
            const [, table, key, field] = parts;
            data[table] ??= Object.create(null);
            data[table][key] ??= Object.create(null);
            // A checked checkbox follows its hidden "0" input.
            data[table][key][field] = value;
        }
        return data;
    }

    function bindIds(form, ids) {
        for (const input of Array.from(form.elements)) {
            const watch = fieldName.exec(input.dataset?.showIf ?? '');
            if (watch && Object.hasOwn(ids, watch[2])) {
                input.dataset.showIf = 'data[' + watch[1] + '][' + ids[watch[2]] + '][' + watch[3] + ']';
            }
            const parts = fieldName.exec(input.name);
            if (!parts) continue;
            const [, table, key, field] = parts;
            if (Object.hasOwn(ids, key)) {
                input.name = 'data[' + table + '][' + ids[key] + '][' + field + ']';
            }
            if (!field.endsWith('_id')) continue;
            for (const item of input.options || [input]) {
                if (Object.hasOwn(ids, item.value)) item.value = String(ids[item.value]);
            }
        }

        const {table, key} = form.dataset;
        if (Object.hasOwn(ids, key)) {
            form.dataset.key = String(ids[key]);
            history.replaceState(null, '', '/admin/' + table + '/edit/' + ids[key] + location.search + location.hash);
        }
    }

    function showErrors(form, errors) {
        const messages = [];
        for (const [table, records] of Object.entries(errors)) {
            if (table === '_form') {
                messages.push(records);
                continue;
            }
            for (const [key, fields] of Object.entries(records)) {
                for (const [field, message] of Object.entries(fields)) {
                    messages.push(message);
                    const name = 'data[' + table + '][' + key + '][' + field + ']';
                    const input = Array.from(form.elements).find(el =>
                        el.name === name && el.type !== 'hidden' && !el.matches(':disabled'));
                    if (!input) continue;
                    input.classList.add('is-invalid');
                    const hint = document.createElement('span');
                    hint.className = 'invalid-feedback d-block';
                    hint.dataset.saveError = '';
                    hint.textContent = message;
                    input.after(hint);
                }
            }
        }
        form.querySelector('.is-invalid')?.focus();
        return messages[0] || 'Не удалось сохранить данные.';
    }

    for (const form of document.querySelectorAll('form[data-admin-save]')) {
        const status = form.querySelector('.buttons_footer output');
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (form.hasAttribute('aria-busy')) return;
            const blocked = globalThis.Uploads?.blocked(form);
            if (blocked) {
                status.textContent = blocked;
                return;
            }
            const buttons = form.querySelectorAll('button[type="submit"]:enabled');
            form.setAttribute('aria-busy', 'true');
            buttons.forEach(button => button.disabled = true);
            form.querySelectorAll('[data-save-error]').forEach(el => el.remove());
            form.querySelectorAll('.is-invalid').forEach(el => el.classList.remove('is-invalid'));
            status.textContent = 'Сохранение…';
            try {
                const response = await fetch(form.action, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({data: collect(form)}),
                });
                const result = await response.json();
                if (!response.ok || !result.success) {
                    status.textContent = showErrors(form, result.errors || {});
                    return;
                }
                bindIds(form, result.ids);
                status.textContent = 'Сохранено';
                form.dispatchEvent(new CustomEvent('admin:saved', {detail: result}));
            } catch {
                status.textContent = 'Сохранение не подтверждено. Проверьте соединение.';
            } finally {
                buttons.forEach(button => button.disabled = false);
                form.removeAttribute('aria-busy');
            }
        });
    }
})();
