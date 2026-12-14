// Download a local draft with the exact archived PDF. No SMTP relay or URL parameters.
export function invoiceDraft(to, subject, body, pdf) {
    if (! /^[A-Za-z0-9.!#$%&'*+/=?^_`{|}~-]+@[A-Za-z0-9.-]+$/.test(to) || to.length > 254) throw new Error('Invalid recipient');
    const encode = (text) => btoa(String.fromCharCode(...new TextEncoder().encode(text)));
    const title = (subject.replace(/[\r\n]/g, ' ').match(/.{1,10}/gu) || [])
        .map((s) => '=?UTF-8?B?' + encode(s) + '?=').join('\r\n ');
    const boundary = 'invoice-' + crypto.randomUUID();
    const parts = [
        'X-Unsent: 1', 'To: ' + to, 'Subject: ' + title, 'MIME-Version: 1.0',
        'Content-Type: multipart/mixed; boundary="' + boundary + '"', '',
        '--' + boundary, 'Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: base64', '',
    ];
    const append = (bytes) => {
        for (let i = 0; i < bytes.length; i += 57) parts.push(btoa(String.fromCharCode(...bytes.subarray(i, i + 57))));
    };
    append(new TextEncoder().encode(body));
    parts.push('--' + boundary, 'Content-Type: application/pdf', 'Content-Disposition: attachment; filename="invoice.pdf"', 'Content-Transfer-Encoding: base64', '');
    append(pdf);
    parts.push('--' + boundary + '--', '');
    return new Blob([parts.join('\r\n')], { type: 'message/rfc822' });
}
