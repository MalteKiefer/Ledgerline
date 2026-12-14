// Fixed square tiles. Build one offset per day when the data or width changes,
// then binary search those offsets on scroll. Keep full days for selection.
export function layoutDays(groups, width, columns, gap) {
    const stride = (width + gap) / columns;
    const days = [];
    let height = 0;
    for (const group of groups) {
        if (!group.photos.length) continue;
        const top = height;
        const tiles = top + (group.label ? 30 : 0);
        const end = tiles + Math.ceil(group.photos.length / columns) * stride - gap;
        days.push({ group, top, tiles, end });
        height = end + (group.label ? 24 : 0);
    }
    return { days, height, columns, stride };
}

export function visibleDays({ days, columns, stride }, start, end) {
    let lo = 0, hi = days.length;
    while (lo < hi) {
        const mid = (lo + hi) >>> 1;
        if (days[mid].end <= start) lo = mid + 1;
        else hi = mid;
    }
    const result = [];
    for (let i = lo; i < days.length && days[i].top < end; i++) {
        const { group, top, tiles } = days[i];
        const first = Math.max(0, Math.floor((start - tiles) / stride));
        const last = Math.max(0, Math.ceil((end - tiles) / stride));
        result.push({
            ...group, offset: first ? tiles + first * stride : top,
            header: !first && !!group.label,
            visible: group.photos.slice(first * columns, last * columns),
        });
    }
    return result;
}

export function photoWindow(flat = false) {
    let root, observer, frame, groups = [], layout, width, columns, gap, last;
    function update() {
        frame = null;
        const box = root.getBoundingClientRect();
        if (!box.width || !groups.length) {
            root.style.height = root.style.paddingTop = '0px';
            if (last) this.windowDays = [];
            last = layout = null;
            return;
        }
        const css = getComputedStyle(root);
        const count = css.gridTemplateColumns.split(' ').length;
        const spacing = parseFloat(css.columnGap);
        if (!layout || width !== box.width || columns !== count || gap !== spacing) {
            width = box.width;
            columns = count;
            gap = spacing;
            layout = layoutDays(groups, width, columns, gap);
            root.style.height = layout.height + 'px';
            last = null;
        }
        const margin = 2 * layout.stride;
        const next = visibleDays(layout, -box.top - margin, window.innerHeight - box.top + margin);
        if (last && last.length === next.length && next.every((g, i) =>
            g.offset === last[i].offset && g.visible.length === last[i].visible.length)) return;
        if (flat) root.style.paddingTop = (next[0]?.offset || 0) + 'px';
        last = next;
        this.windowDays = next;
    }
    let schedule;
    return {
        windowDays: [],
        init() {
            root = this.$el;
            schedule = () => { frame ??= requestAnimationFrame(() => update.call(this)); };
            observer = new ResizeObserver(schedule);
            observer.observe(root);
            observer.observe(document.body);
            window.addEventListener('resize', schedule);
            window.addEventListener('scroll', schedule, { passive: true });
        },
        syncGrid(source) {
            groups = source;
            layout = null;
            schedule();
        },
        destroy() {
            observer.disconnect();
            window.removeEventListener('resize', schedule);
            window.removeEventListener('scroll', schedule);
            cancelAnimationFrame(frame);
            last = layout = null;
            groups = [];
        },
    };
}
