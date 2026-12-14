import Alpine from '@alpinejs/csp';
import intersect from '@alpinejs/intersect';
import dialog from './shared/dialog';
import publicShare from './components/public-share';
import fileShare from './components/file-share';

const root = document.querySelector('[data-share-kind]');
if (root) {
    const { shareKind, metaUrl, manifestUrl, blobBase, ...labels } = root.dataset;
    const viewer = shareKind === 'gallery' ? publicShare : fileShare;

    Alpine.plugin(intersect);
    Alpine.plugin(dialog);
    Alpine.data('shareViewer', () => viewer({ metaUrl, manifestUrl, blobBase }, labels));
    Alpine.start();
}
