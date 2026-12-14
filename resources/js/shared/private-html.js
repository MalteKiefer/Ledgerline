// Parse in a template's inert document. Even relative URLs must never reach
// the application server while a decrypted message or note is being previewed.
const RASTER = /^data:image\/(?:png|jpeg|gif|webp|avif);base64,[a-z0-9+/]+=*$/i;

export function localImage(src) {
    return typeof src === 'string' && RASTER.test(src);
}

export function privateHtml(purifier, html) {
    if (!purifier.isSupported) return '';
    const template = document.createElement('template');
    template.innerHTML = html;
    const root = template.content.ownerDocument.createElement('div');
    root.append(template.content);
    purifier.sanitize(root, {
        IN_PLACE: true,
        ALLOWED_TAGS: ['div', 'p', 'span', 'strong', 'b', 'em', 'i', 'u', 'del', 's', 'sub', 'sup',
            'br', 'hr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'pre', 'code', 'blockquote', 'img',
            'ul', 'ol', 'li', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'a'],
        ALLOWED_ATTR: ['class', 'title', 'alt', 'src', 'colspan', 'rowspan', 'start', 'href'],
        ALLOW_DATA_ATTR: false,
        ALLOW_ARIA_ATTR: false,
    });
    // Only the syntax highlighter needs classes in an in-app preview.
    for (const node of root.querySelectorAll('[class]')) {
        for (const token of [...node.classList]) {
            if (!/^(?:hljs(?:-[a-z0-9_-]+)?|language-[a-z0-9_-]+)$/i.test(token)) node.classList.remove(token);
        }
    }
    for (const node of root.querySelectorAll('[src]')) {
        if (node.localName !== 'img' || !localImage(node.getAttribute('src'))) node.removeAttribute('src');
    }
    for (const node of root.querySelectorAll('[href]')) {
        if (node.localName !== 'a' || !/^https?:\/\//i.test(node.getAttribute('href'))) {
            node.removeAttribute('href');
        } else {
            node.target = '_blank';
            node.rel = 'noopener noreferrer';
        }
    }
    return root.innerHTML;
}

export function mailFrame(cleanHtml) {
    const policy = "default-src 'none'; script-src 'none'; style-src 'sha256-HemnUMUlYqgtUco0OIAMDN7r1eEiKGyXnFExMZvMo4k='; img-src data:; base-uri 'none'; form-action 'none'";
    return `<!doctype html><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="${policy}"><style>body{margin:0;font:14px/1.5 sans-serif;overflow-wrap:anywhere}img,table{max-width:100%}td,th{padding:2px 6px}</style><body>${cleanHtml}</body>`;
}
