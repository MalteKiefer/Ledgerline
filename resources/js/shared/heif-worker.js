import init from 'libheif-js/libheif-wasm/libheif-bundle.mjs';

// A disposable worker owns the WASM heap and the unencrypted image.
self.onmessage = async ({ data: file }) => {
    try {
        const heif = await init();
        const decoder = new heif.HeifDecoder();
        const images = decoder.decode(new Uint8Array(await file.arrayBuffer()));
        const image = images.find(item => item.is_primary()) || images[0];
        const width = image.get_width(), height = image.get_height();
        if (width <= 0 || height <= 0 || width * height > 64_000_000) throw new Error('Unsupported dimensions');
        const pixels = new ImageData(width, height);
        const result = await new Promise(resolve => image.display(pixels, resolve));
        if (!result) throw new Error('HEIF decode failed');
        const bitmap = await createImageBitmap(pixels);
        self.postMessage(bitmap, [bitmap]);
    } catch {
        self.postMessage(null);
    }
};
