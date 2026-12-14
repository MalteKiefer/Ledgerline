import { renderGallery } from './gallery-render';

self.onmessage = async ({ data }) => {
    try {
        const result = await renderGallery(data);
        self.postMessage(result, data.bitmap ? [result.thumb.buffer, result.medium.buffer] : []);
    } catch { self.postMessage(null); }
};
