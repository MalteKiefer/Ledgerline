// Scope keyboard navigation to the active dialog. Each nested dialog restores
// the previous one without handling Escape on every dialog in the window.
export default function dialog(Alpine) {
    let nextTitle = 0;
    Alpine.directive('dialog', (el, { expression }, { evaluateLater, effect, cleanup }) => {
        const visible = evaluateLater(expression);
        let previous = null;
        const restore = () => {
            if (previous?.isConnected && (el.contains(document.activeElement) || document.activeElement === document.body)) {
                previous.focus({ preventScroll: true });
            }
            previous = null;
        };
        effect(() => visible((open) => {
            if (!open) return restore();
            if (previous) return;
            previous = document.activeElement;
            Alpine.nextTick(() => requestAnimationFrame(() => {
                if (!previous || !el.getClientRects().length) return;
                if (!el.hasAttribute('aria-label') && !document.getElementById(el.getAttribute('aria-labelledby'))) {
                    const title = Array.from(el.querySelectorAll('h1,h2,h3,h4,h5,h6')).find(node => node.getClientRects().length);
                    if (title) {
                        title.id ||= 'll-dialog-title-' + ++nextTitle;
                        el.setAttribute('aria-labelledby', title.id);
                    }
                }
                if (!el.contains(document.activeElement)) (el.querySelector('[autofocus]') || el).focus({ preventScroll: true });
            }));
        }));

        const cycle = (event) => {
            if (event.key !== 'Tab' || event.defaultPrevented) return;
            const controls = Array.from(el.querySelectorAll('button, input, select, textarea, a[href], iframe, [tabindex], [contenteditable]'))
                .filter(node => node.tabIndex >= 0 && !node.matches(':disabled') && node.getClientRects().length && getComputedStyle(node).visibility !== 'hidden');
            const first = controls[0] || el;
            const last = controls.at(-1) || el;
            if (event.target === el || event.target === (event.shiftKey ? first : last)) {
                event.preventDefault();
                (event.shiftKey ? last : first).focus();
            }
        };
        el.addEventListener('keydown', cycle);
        cleanup(() => {
            el.removeEventListener('keydown', cycle);
            restore();
        });
    });
}
