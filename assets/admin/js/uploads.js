(() => {
    // The transport can also be used from an editor without a form or a DOM element.
    function send(kind, file, {folder = '', signal, onProgress} = {}) {
        return new Promise((resolve, reject) => {
            const xhr = new XMLHttpRequest();
            const abort = () => xhr.abort();
            signal?.throwIfAborted();
            xhr.open('POST', '/admin/upload/' + kind);
            xhr.setRequestHeader('X-Elveneek-Upload', '1');
            xhr.responseType = 'json';
            xhr.timeout = 180000;
            xhr.upload.onprogress = event => {
                if (event.lengthComputable) onProgress?.(Math.round(event.loaded * 100 / event.total));
            };
            xhr.onerror = () => reject(new Error('Ошибка сети. Проверьте соединение и повторите загрузку.'));
            xhr.ontimeout = () => reject(new Error('Сервер не ответил вовремя. Повторите загрузку.'));
            xhr.onabort = () => reject(new DOMException('Загрузка отменена.', 'AbortError'));
            xhr.onloadend = () => signal?.removeEventListener('abort', abort);
            xhr.onload = () => {
                const {path, error} = xhr.response || {};
                if (xhr.status === 200 && typeof path === 'string' && path.startsWith('/storage/')) {
                    resolve(path);
                } else {
                    reject(new Error(error || (xhr.status === 413 ? 'Файл превышает лимит сервера.'
                        : 'Сервер не подтвердил загрузку. Проверьте размер файла и соединение.')));
                }
            };
            const body = new FormData();
            body.append('file', file, file.name || 'blob.png');
            body.append('folder', folder);
            signal?.addEventListener('abort', abort, {once: true});
            xhr.send(body);
        });
    }

    const jobs = new WeakMap();
    const queue = [];
    let running = 0;

    function reset(control) {
        jobs.get(control)?.controller.abort();
        jobs.delete(control);
        delete control.querySelector('[data-path]').dataset.uploadState;
        control.querySelector('[data-upload-progress]').hidden = true;
        control.querySelector('[role=alert]').hidden = true;
    }

    function fail(control, message, retry) {
        control.querySelector('[data-path]').dataset.uploadState = 'failed';
        control.querySelector('[data-upload-progress]').hidden = true;
        const alert = control.querySelector('[role=alert]');
        alert.querySelector('span').textContent = message;
        alert.querySelector('[data-retry]').hidden = !retry;
        alert.hidden = false;
    }

    function pump() {
        while (running < 3 && queue.length) {
            const job = queue.shift();
            if (job.controller.signal.aborted || !job.control.isConnected) continue;
            running++;
            run(job).finally(() => {
                running--;
                pump();
            });
        }
    }

    async function run({control, controller, file}) {
        const {signal} = controller;
        const input = control.querySelector('[data-path]');
        const progress = control.querySelector('[data-upload-progress]');
        function update(percent) {
            if (signal.aborted) return;
            progress.querySelector('small').textContent = file.name + ' · ' +
                (percent === 100 ? 'Проверка…' : 'Загрузка ' + percent + '%');
            progress.querySelector('.progress-bar').style.width = percent + '%';
        }
        update(0);
        try {
            const path = await send(control.dataset.upload, file, {
                folder: control.dataset.folder, signal, onProgress: update,
            });
            if (signal.aborted || !control.isConnected) return;
            reset(control);
            input.value = path;
            for (const type of ['input', 'change']) input.dispatchEvent(new Event(type, {bubbles: true}));
        } catch (error) {
            if (!signal.aborted) fail(control, error.message, true);
        }
    }

    function into(control, file) {
        const input = control.querySelector('[data-path]');
        if (input.matches(':disabled') || input.form?.hasAttribute('aria-busy')) return;
        reset(control);
        const job = {control, file, controller: new AbortController()};
        jobs.set(control, job);
        input.dataset.uploadState = 'pending';
        const progress = control.querySelector('[data-upload-progress]');
        progress.hidden = false;
        progress.querySelector('small').textContent = file.name + ' · В очереди';
        progress.querySelector('.progress-bar').style.width = '0%';
        queue.push(job);
        pump();
    }

    globalThis.Uploads = {
        image: (file, options) => send('image', file, options),
        file: (file, options) => send('file', file, options),
        into, reset,
        blocked(root) {
            if (root.querySelector('[data-upload-state=pending]:enabled')) return 'Дождитесь окончания загрузки файлов.';
            if (root.querySelector('[data-upload-state=failed]:enabled')) return 'Повторите или отмените неудачную загрузку.';
            return '';
        },
    };

    // Delegate so cloned rows in new records work without reinitialisation.
    document.addEventListener('click', event => {
        const control = event.target.closest('[data-upload]');
        if (!control) return;
        if (event.target.closest('[data-browse]')) control.querySelector('[type=file]').click();
        if (event.target.closest('[data-dismiss-upload]')) reset(control);
        if (event.target.closest('[data-retry]') && jobs.has(control)) into(control, jobs.get(control).file);
    });

    document.addEventListener('input', event => {
        if (event.target.matches('[data-path][data-upload-state]')) reset(event.target.closest('[data-upload]'));
    });

    document.addEventListener('change', event => {
        const picker = event.target;
        if (!picker.matches('[data-upload] [type=file]') || !picker.files.length) return;
        into(picker.closest('[data-upload]'), picker.files[0]);
        picker.value = '';
    });

    document.addEventListener('paste', event => {
        const control = event.target.closest('[data-upload=image]');
        if (!control || !event.target.matches('[data-path]')) return;
        const file = Array.from(event.clipboardData?.files || []).find(item => item.type.startsWith('image/'));
        if (!file) return;
        event.preventDefault();
        into(control, new File([file], 'blob.' + (file.type === 'image/jpeg' ? 'jpg' : file.type.slice(6)), {type: file.type}));
    });

    let active;
    function highlight(target) {
        active?.classList.remove('upload-target');
        active = target;
        active?.classList.add('upload-target');
    }
    function clear() {
        document.body.classList.remove('upload-drag');
        highlight(null);
    }
    for (const type of ['dragenter', 'dragover']) {
        document.addEventListener(type, event => {
            if (!event.dataTransfer?.types.includes('Files')) return;
            event.preventDefault();
            document.body.classList.add('upload-drag');
            highlight(event.target.closest('[data-upload], [data-upload-batch]'));
        });
    }
    document.addEventListener('dragleave', event => { if (!event.relatedTarget) clear(); });
    document.addEventListener('dragend', clear);
    document.addEventListener('drop', event => {
        clear();
        const files = Array.from(event.dataTransfer?.files || []);
        if (!files.length) return;
        event.preventDefault();
        const control = event.target.closest('[data-upload]');
        const batch = event.target.closest('[data-upload-batch]');
        if (batch && (!control || files.length > 1)) {
            batch.dispatchEvent(new CustomEvent('upload:files', {detail: files}));
        } else if (control && files.length === 1) {
            into(control, files[0]);
        } else if (control) {
            reset(control);
            fail(control, 'Для этого поля выберите один файл.', false);
        }
    });
})();
