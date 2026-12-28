(() => {
    async function post(url, payload) {
        const response = await fetch(url, {
            method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify(payload),
        });
        const result = await response.json();
        if (!response.ok || !result.success) {
            const error = result.errors?._form || Object.values(result.errors || {}).flatMap(Object.values).flatMap(Object.values)[0];
            throw new Error(error || 'Не удалось сохранить изменения.');
        }
        return result;
    }

    for (const list of document.querySelectorAll('section[data-list]')) {
        const body = list.querySelector('tbody');
        const status = list.querySelector('output');
        const controls = list.querySelectorAll('button[data-mode]');
        const commit = list.querySelector('[data-commit]');
        const cancel = list.querySelector('[data-revert]');
        const embedded = list.closest('form');
        let original, inputs, initial, dragged;
        const rows = () => Array.from(body.querySelectorAll('tr[data-id]'));

        function values() {
            const result = new Map();
            for (const input of inputs.keys()) {
                if (input.matches(':disabled') || (input.type === 'checkbox' && !input.checked)) continue;
                result.set(input.name, input.value);
            }
            return result;
        }

        function mode(next) {
            if (next) list.dataset.mode = next;
            else delete list.dataset.mode;
            for (const button of controls) button.hidden = !!next;
            commit.hidden = cancel.hidden = !next;
            for (const handle of list.querySelectorAll('[data-handle]')) handle.hidden = next !== 'order';
            for (const row of rows()) row.draggable = next === 'order';
            for (const field of list.querySelectorAll('fieldset[data-editor]')) {
                field.hidden = field.disabled = next !== 'edit';
                field.previousElementSibling.hidden = !field.hidden;
            }
        }

        function swap(first, second) {
            if (!first || !second || first === second || list.dataset.mode !== 'order' || commit.disabled) return;
            const marker = document.createComment('');
            first.replaceWith(marker);
            second.replaceWith(first);
            marker.replaceWith(second);
            status.textContent = 'Порядок изменён. Сохраните изменения.';
        }

        for (const button of controls) {
            button.addEventListener('click', () => {
                original = rows();
                mode(button.dataset.mode);
                inputs = new Map();
                for (const input of list.querySelectorAll('[data-editor] [name]')) {
                    inputs.set(input, input.type === 'checkbox' ? input.checked : input.value);
                }
                initial = values();
                status.textContent = button.dataset.mode === 'order' ? 'Перетащите строку на другую, чтобы поменять их местами.' : '';
            });
        }
        cancel?.addEventListener('click', () => {
            for (const control of list.querySelectorAll('[data-upload]')) globalThis.Uploads?.reset(control);
            body.append(...original);
            for (const [input, value] of inputs) {
                if (input.type === 'checkbox') input.checked = value;
                else input.value = value;
            }
            mode(null);
            status.textContent = '';
        });

        body.addEventListener('dragstart', event => {
            if (list.dataset.mode !== 'order') return;
            dragged = event.target.closest('tr[data-id]');
            event.dataTransfer.setData('text/plain', dragged.dataset.id);
            event.dataTransfer.effectAllowed = 'move';
        });
        body.addEventListener('dragover', event => {
            if (!dragged) return;
            event.preventDefault();
            const target = event.target.closest('tr[data-id]');
            for (const row of rows()) row.classList.toggle('list-target', target === row && target !== dragged);
        });
        body.addEventListener('drop', event => {
            if (!dragged) return;
            event.preventDefault();
            swap(dragged, event.target.closest('tr[data-id]'));
            clearDrag();
        });
        function clearDrag() {
            dragged = null;
            for (const row of rows()) row.classList.remove('list-target');
        }
        body.addEventListener('dragend', clearDrag);

        body.addEventListener('click', async event => {
            const shift = event.target.closest('[data-shift]');
            if (shift) {
                const row = shift.closest('tr');
                swap(row, shift.dataset.shift === '1' ? row.nextElementSibling : row.previousElementSibling);
                shift.focus();
                return;
            }
            const remove = event.target.closest('[data-delete]');
            if (!remove || list.dataset.mode || !confirm('Удалить запись №' + remove.dataset.delete + '?')) return;
            remove.disabled = true;
            try {
                await post('/admin/delete', {table: list.dataset.list, id: remove.dataset.delete});
                if (!embedded) return location.reload();
                remove.closest('tr').remove();
                const total = list.nextElementSibling?.querySelector('[data-total]');
                if (total) total.textContent = Number(total.textContent) - 1;
                if (rows().length < 2) list.querySelector('button[data-mode=order]')?.remove();
            } catch (error) {
                alert(error.message);
                remove.disabled = false;
            }
        });

        commit?.addEventListener('click', async () => {
            const blocked = globalThis.Uploads?.blocked(list);
            if (blocked) {
                status.textContent = blocked;
                return;
            }
            commit.disabled = cancel.disabled = true;
            status.textContent = 'Сохранение…';
            try {
                if (list.dataset.mode === 'order') {
                    const order = JSON.parse(list.dataset.reorder);
                    order.before = original.map(row => row.dataset.id);
                    order.after = rows().map(row => row.dataset.id);
                    const {ranks} = await post('/admin/save', {order});
                    for (const row of rows()) {
                        row.dataset.rank = ranks[row.dataset.id];
                        const field = row.querySelector('[data-ordered]');
                        if (field) {
                            const input = field.querySelector('input');
                            if (input) input.value = row.dataset.rank;
                            else field.textContent = row.dataset.rank;
                        }
                    }
                    if (!embedded) return location.reload();
                } else {
                    const data = Object.create(null);
                    for (const [name, value] of values()) {
                        if (initial.get(name) === value) continue;
                        const parts = /^data\[([^\]]+)\]\[([^\]]+)\]\[([^\]]+)\]$/.exec(name);
                        if (!parts) continue;
                        const [, table, key, field] = parts;
                        data[table] ??= Object.create(null);
                        data[table][key] ??= Object.create(null);
                        data[table][key][field] = value;
                    }
                    if (!Object.keys(data).length) {
                        mode(null);
                        status.textContent = 'Нет изменений';
                        return;
                    }
                    await post('/admin/save', {data});
                    return location.reload();
                }
                mode(null);
                status.textContent = 'Порядок сохранён';
            } catch (error) {
                status.textContent = error.message;
            } finally {
                commit.disabled = cancel.disabled = false;
            }
        });
    }
})();
