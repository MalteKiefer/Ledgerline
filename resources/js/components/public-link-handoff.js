function request(url, method, body = {}) {
    return fetch(url, {
        method,
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content,
        },
        body: JSON.stringify(body),
    });
}

export default () => ({
    init() {
        const panel = this.$root;
        const status = panel.querySelector('[role=status]');
        panel.addEventListener('submit', async event => {
            const form = event.target;
            if (!form.matches('[data-action]')) return;
            event.preventDefault();
            const submit = form.querySelector('button[type=submit]');
            if (submit.disabled) return;
            const fields = Object.fromEntries([...form.querySelectorAll('[data-field]')]
                .map(input => [input.dataset.field, input.value]));
            status.textContent = '';
            submit.disabled = true;
            form.reset();

            try {
                const response = await request(form.dataset.action, form.dataset.method || 'POST', fields);
                if (!response.ok) throw new Error('Public link request failed');
                if (form.dataset.advance) {
                    for (;;) {
                        const next = await request(form.dataset.advance, 'POST');
                        if (!next.ok) throw new Error('Public link copy failed');
                        const state = await next.json();
                        if (state.state === 'completed') break;
                        if (state.state !== 'copying') throw new Error('Unexpected public link state');
                        status.textContent = panel.dataset.copying.replace(':count', state.remaining);
                    }
                }
                location.reload();
            } catch {
                status.textContent = panel.dataset.failed;
                submit.disabled = false;
            }
        });
    },
});
