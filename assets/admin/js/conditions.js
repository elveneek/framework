(() => {
    'use strict';

    function matches(inputs, expected) {
        // A checkbox usually has an extra hidden "0" input with the same name.
        const enabled = inputs.filter(input => !input.matches(':disabled'));
        const visible = enabled.filter(input => input.type !== 'hidden');
        const choices = visible.length ? visible : enabled;
        if (choices.length === 1 && choices[0].type === 'checkbox' && !choices[0].checked) {
            return expected === '0';
        }
        return choices.some(input => {
            if (['checkbox', 'radio'].includes(input.type) && !input.checked) return false;
            if (input.multiple && input.selectedOptions) {
                return Array.from(input.selectedOptions).some(option => option.value === expected);
            }
            return input.value === expected;
        });
    }

    function refresh(form) {
        const groups = form.querySelectorAll('fieldset[data-show-if]');
        if (!groups.length) return;
        const inputs = new Map();
        for (const input of form.elements) {
            if (!input.name) continue;
            if (!inputs.has(input.name)) inputs.set(input.name, []);
            inputs.get(input.name).push(input);
        }
        // Parents are updated before their children. A disabled fieldset keeps the values in
        // the DOM but excludes the entire branch from native submission and FormData.
        for (const group of groups) {
            const {showIf, expected, mode} = group.dataset;
            group.hidden = !matches(inputs.get(showIf) || [], expected);
            group.disabled = group.hidden && mode === 'omit';
        }
    }

    for (const form of document.forms) {
        refresh(form);
        for (const event of ['input', 'change', 'submit', 'admin:saved']) {
            form.addEventListener(event, () => refresh(form), true);
        }
        form.addEventListener('reset', () => queueMicrotask(() => refresh(form)));
        new MutationObserver(changes => {
            if (changes.some(change => Array.from(change.addedNodes).some(node => node.nodeType === 1))) {
                refresh(form);
            }
        }).observe(form, {childList: true, subtree: true});
    }
})();
