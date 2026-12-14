// Keep the credential in this page's closure, including on validation retries.
// Never give it to the router, form DOM, browser storage or a redirect target.
const form = document.querySelector('form[data-secret-link]');
if (form) {
    const params = new URLSearchParams(location.hash.slice(1));
    history.replaceState(null, '', location.pathname);
    const error = document.querySelector('[data-link-error]');
    const invalid = form.dataset.invalid;
    const token = params.get('token');
    const email = params.get('email');
    const button = form.querySelector('button[type="submit"]');
    const showError = message => {
        error.textContent = message;
        error.hidden = false;
    };

    async function send(url, data) {
        const response = await fetch(url, {
            method: 'POST', credentials: 'same-origin', mode: 'same-origin', redirect: 'error',
            cache: 'no-store', referrerPolicy: 'no-referrer',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': form.elements._token.value },
            body: JSON.stringify({ ...data, token }),
        });
        if (!response.ok && response.status !== 422) throw new Error('Request failed');
        return response.json();
    }

    async function verify() {
        if (!token) return showError(invalid);
        const data = await send(form.dataset.secretLink, { email });
        if (data.errors) return showError(invalid);
        if (form.elements.email) {
            if (!data.email) return showError(invalid);
            form.elements.email.value = data.email;
        } else {
            if (!data.subtitle) return showError(invalid);
            document.querySelector('[data-link-subtitle]').textContent = data.subtitle;
        }
        form.hidden = false;
        form.elements.password.focus();
    }

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (button.disabled || form.hidden) return;
        button.disabled = true;
        error.hidden = true;
        try {
            const result = await send(form.action, Object.fromEntries(new FormData(form)));
            if (!result.errors) {
                form.reset();
                location.replace(form.dataset.success);
                return;
            }
            showError(result.errors.password?.[0] ?? result.errors.email?.[0] ?? invalid);
        } catch {
            showError(form.dataset.failure);
        }
        form.elements.password.value = '';
        form.elements.password_confirmation.value = '';
        button.disabled = false;
        form.elements.password.focus();
    });
    verify().catch(() => showError(form.dataset.failure));
}
