// The Tesseract worker fetches its own languages without Request options.
// Limit this worker to the same pinned models the build verified.
const request = self.fetch.bind(self);
self.fetch = async (input) => {
    const url = new URL(input, self.location.href);
    const code = Object.keys(self.ocrModels).find(lang => url.pathname === '/tesseract/lang/' + lang + '.traineddata');
    if (! code || url.origin !== self.location.origin || url.search) throw new Error('Unsupported OCR asset');
    const hash = self.ocrModels[code].match(/../g).map(pair => parseInt(pair, 16));
    return request(url, {
        integrity: 'sha256-' + btoa(String.fromCharCode(...hash)),
        mode: 'same-origin', credentials: 'omit', redirect: 'error',
    });
};
self.importScripts('/tesseract/worker.min.js');
