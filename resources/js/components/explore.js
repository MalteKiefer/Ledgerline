import { canSearchPlace, searchPlaces } from '../shared/place-search';
import { addStreetMap } from '../shared/offline-map';
// Explore map module (ZK). Tracks, photo↔track couplings and the coupling
// tolerances live in the sealed `explore` module store (window.LLModuleStore.
// explore); the server only ever sees ciphertext. Gallery photos are read from
// the already-decrypted gallery index (window.LLGalleryStore.data.photos) —
// their sealed EXIF lat/lng place a pin, and photos without GPS are placed by
// matching their capture time against an imported track (matchPhotoToTracks +
// interpolatePosition). Street tiles load directly from OpenStreetMap.
//
// Everything heavy is lazy: Leaflet (loadLeaflet()), uPlot (loadUplot()) and the
// KMZ unzip (fflate, dynamic import) are only pulled when the view needs them,
// so none of them touch the startup bundle.

import { bootStore, bootGalleryStore } from '../shared/zk-module';
import { parseTrack, parseTrackBinary, smoothedAscentDescent } from '../shared/track-parse';
import { matchPhotoToTracks, interpolatePosition } from '../shared/photo-track-match';
import { loadLeaflet } from '../shared/lazy-loaders';
import { loadUplot } from '../shared/uplot-loader';
import { fetchDecryptWorker, thumbLane } from '../shared/blob-io';
import { padBlob } from '../shared/padme';
import { buildPlannedTrack, hasElevation, downsampleProfile } from '../shared/explore-detail';
import { haversineM } from '../shared/track-parse';
import { classifySearch } from '../shared/geo-search';
import { escapeHtml, saveBlobAs, formatDate } from '../shared/dom';
import {
    distanceUnit, distanceValue, distanceLabel, elevationUnit, elevationValue, elevationLabel, convertDistance,
} from '../shared/prefs';
import { buildGpx, gpxFilename } from '../shared/track-export';
import { estimateCalories } from '../shared/explore-calories';
import { routeGroup } from '../shared/track-similarity';

const MEDIA_PIN_CELL = 44;
const MAX_VISIBLE_PHOTO_PINS = 500;

function mapAnimation() {
    return !globalThis.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
}

// Distinct, deterministic polyline colours cycled per track (iOS-ish accents).
const TRACK_COLORS = ['#7066f5', '#3b9fd6', '#59ad6b', '#e2915a', '#d9a441', '#3fae9f', '#9e70fa', '#ef4444'];

export default (config = {}, labels = {}) => ({
    state: 'boot', // boot | locked | ready | error
    view: 'media', // media | tracks | detail
    error: '',
    busy: false,
    importing: false,

    // Client-side search over the decrypted data (never leaves the browser).
    trackQuery: '',
    mediaQuery: '',

    // Local map search over coordinates, full location links and track names.
    searchQuery: '',
    _placeRequest: null,
    searchResults: [], // local matches [{display,lat,lng}]
    searchMsg: '',
    _searchMarker: null, // Leaflet marker for the last search hit

    // Inline rename editor: the track id being renamed, plus the working name.
    renamingId: null,
    renameValue: '',

    // Tour-planning (hand-drawn route) mode.
    planning: false,
    planPoints: [],       // ordered [lat, lng] waypoints the user clicked (kept raw)
    _planLayer: null,     // Leaflet polyline of the growing route
    _planMarkers: [],     // small vertex markers
    _planClick: null,     // bound map click handler (removed on exit)
    // Store-bound collections (aliased to the sealed store's own objects so
    // mutations persist through touch()). `_mut` is bumped on every save so
    // store-derived getters recompute (the store data is NOT an Alpine proxy).
    tracks: [],
    couplings: {},
    settings: { couplingTimeToleranceS: 3600, couplingDistanceToleranceM: 100 },
    _mut: 0,

    photos: [],          // gallery photos (best-effort; [] when gallery empty/locked)
    thumbs: {},          // photoId -> decrypted object URL (for media pins/popups)
    _thumbPending: {},
    healthProfile: null, // { heightCm, sex, ... } from the sealed health store (best-effort)
    latestWeightKg: null, // most recent weight entry (kg), for the calorie estimate

    selectedTrackId: null,
    settingsOpen: false,
    assignFor: null,     // mediaId currently choosing a manual track (modal open), or null
    assignQuery: '',     // autocomplete search in the assign modal
    assignSource: 'all', // assign-modal source filter: all | imported | planned | recorded
    photoPickerFor: null, // trackId whose "add photos" picker is open, or null
    photoPickerQuery: '', // search inside the photo picker

    // Persisted map camera ([lat, lng] + zoom) so it survives the media↔tracks
    // view toggle. The Leaflet map itself is never torn down on toggle.
    _cam: { center: null, zoom: null },
    _map: null,
    _mapReady: false,
    _markers: [],        // Leaflet media-pin marker layers
    _trackLayers: [],    // Leaflet polyline layers currently on the map
    heatOn: false,       // tracks view: aggregate route-frequency heatmap of ALL tours
    _hoverMarker: null,  // elevation-profile hover position marker (circleMarker)
    _photoMarkers: {},   // id → { marker, photo } thumbnail markers on the detail map
    focusedPhotoId: null, // id of the coupled photo currently pinned on the route
    _L: null,            // resolved Leaflet module (sync access for draw helpers)
    _chart: null,        // uPlot elevation instance
    _chartAbort: null,

    async init() {
        await this._boot();
        this.$watch(() => this.$store.vault.unlocked, async (on) => {
            if (on && this.state !== 'ready') await this._boot();
            if (! on) this._onLock();
        });
        // Re-render map contents when the view flips or the data mutates.
        this.$watch(() => this.view, () => {
            if (this.view !== 'tracks' && this.planning) this._exitPlan();
            this._renderView();
            if (this.view === 'detail') { this.$nextTick(() => { this.fitToData(); this.renderElevation(); }); }
        });
        this.$watch(() => this._mut, () => this._renderView());
        this.$watch(() => this.selectedTrackId, () => { this.focusedPhotoId = null; this._renderView(); this.$nextTick(() => this.renderElevation()); });
    },

    async _boot() {
        this.state = 'boot';
        try {
            if (! await bootStore(this.$store, 'explore')) { this.state = 'locked'; return; }
        } catch (e) { this.state = 'error'; return; }

        const data = window.LLModuleStore.explore.data;
        this.tracks = data.tracks;
        this.couplings = data.couplings;
        this.settings = data.settings;
        this._healAscent();

        // Gallery photos are best-effort — Explore still works with none.
        try {
            if (await bootGalleryStore(this.$store)) {
                this.photos = (window.LLGalleryStore.data.photos || []).filter((p) => ! p.trashed);
            }
        } catch (e) { this.photos = []; }

        // Health profile is best-effort too — drives the optional calorie estimate,
        // only when height + sex + latest weight are all on file. Read-only.
        try {
            if (await bootStore(this.$store, 'health')) {
                const h = window.LLModuleStore.health.data || {};
                this.healthProfile = h.healthProfile || null;
                // Weight is a health MEASUREMENT (metric 'weight'), not a profile
                // field — take the most recent one. Coerce v (it may be stored as a
                // string) so a valid weight is never dropped.
                const weights = (h.healthEntries || [])
                    .filter((e) => e.metric === 'weight' && Number.isFinite(Number(e.v)))
                    .sort((a, b) => new Date(b.ts) - new Date(a.ts));
                this.latestWeightKg = weights.length ? Number(weights[0].v) : null;
            }
        } catch (e) { this.healthProfile = null; this.latestWeightKg = null; }

        this.state = 'ready';
        this.$nextTick(() => this._initMap());
    },

    _onLock() {
        this.state = 'locked';
        this.searchQuery = '';
        this.resetSearch();
        this._searchMarker = null;
        this.tracks = [];
        this.couplings = {};
        this.photos = [];
        this.trackQuery = '';
        this.mediaQuery = '';
        this.renamingId = null;
        this.focusedPhotoId = null;
        this._photoMarkers = {};
        this._exitPlan();
        this._revokeThumbs();
        this._destroyChart();
        this._destroyMap();
        window.LLModuleStore.explore.reset();
    },

    // Persist the sealed store (debounced) after a mutation.
    _save() { this._mut++; window.LLModuleStore.explore.touch(); },

    // Re-derive ascent/descent for existing tracks with the GPS-noise smoothing
    // (older tracks were stored with raw per-point deltas that inflated total
    // climb ~5-10x — wrong on the display AND in the calorie estimate). One
    // debounced save if anything changed; leaves duration/distance untouched.
    _healAscent() {
        let dirty = false;
        for (const t of (this.tracks || [])) {
            const pts = t.points || [];
            if (! t.stats || pts.length < 2) continue;
            const { ascentM, descentM } = smoothedAscentDescent(pts);
            const round2 = (n) => Math.round(n * 100) / 100;
            if (Math.abs(round2(ascentM) - (Number(t.stats.ascentM) || 0)) > 1) {
                t.stats.ascentM = round2(ascentM);
                t.stats.descentM = round2(descentM);
                dirty = true;
            }
        }
        if (dirty) this._save();
    },

    /* ---------------------------------------------------------------- Map */

    tileError: false,

    async _initMap() {
        const el = this.$refs.map;
        if (! el || this._map) return;
        let L;
        try { L = await loadLeaflet(); } catch (e) { this.error = labels.loadFailed || 'map load failed'; return; }
        this._L = L; // cache so sync draw helpers can reach the module
        if (! el.isConnected) return;
        try {
            this._map = L.map(el).setView(this._cam.center || [20, 0], this._cam.zoom ?? 2);
            // Keep the camera across the view toggle.
            this._map.on('moveend', () => {
                if (! this._map) return;
                const c = this._map.getCenter();
                this._cam = { center: [c.lat, c.lng], zoom: this._map.getZoom() };
                if (this.view === 'media' && this._mapReady) {
                    this._clearMarkers();
                    this._drawMediaPins();
                } else if (this.view === 'detail' && this._mapReady) {
                    this._clearMarkers();
                    this._drawDetailPhotos();
                }
            });
            this._mapReady = true;
            this._renderView();
            this.fitToData();
            addStreetMap(L, this._map, () => { this.tileError = true; });
            setTimeout(() => { if (this._map) this._map.invalidateSize(); }, 120);
        } catch (e) {
            this.error = labels.mapUnavailable || 'map unavailable';
        }
    },

    _destroyMap() {
        this.tileError = false;
        this._clearTrackLayers();
        this._clearMarkers();
        this._hideHover();
        this._hoverMarker = null;
        if (this._map) { try { this._map.remove(); } catch (e) { /* ignore */ } this._map = null; }
        this._mapReady = false;
    },

    _clearMarkers() {
        for (const m of this._markers) { try { m.remove(); } catch (e) { /* ignore */ } }
        this._markers = [];
        this._photoMarkers = {}; // the marker layers themselves were in _markers (removed above)
        // NB: focusedPhotoId is NOT reset here — it must survive incidental re-renders
        // (a data save bumps _mut → _renderView) so the highlight persists; it is reset
        // only on track switch / lock.
    },

    _clearTrackLayers() {
        for (const layer of this._trackLayers) { try { layer.remove(); } catch (e) { /* ignore */ } }
        this._trackLayers = [];
    },

    // Draw whatever the active view needs onto the map.
    _renderView() {
        void this._mut;
        if (! this._map || ! this._mapReady) return;
        this._clearTrackLayers();
        this._clearMarkers();
        // While planning a route only the plan polyline is shown — never redraw
        // the existing tracks over it (the plan layer is managed by _drawPlan).
        if (this.planning) return;
        if (this.view === 'tracks' || this.view === 'detail') this._drawTracks();
        else this._drawMediaPins();
        // In the tour detail, place the coupled photos directly on the route (not
        // only on click) — clicking one just highlights it.
        if (this.view === 'detail') this._drawDetailPhotos();
    },

    // Toggle the aggregate route-frequency heatmap over all tours (tracks view only).
    toggleHeat() {
        this.heatOn = ! this.heatOn;
        if (this.heatOn) { this.selectedTrackId = null; this._renderView(); this._fitAllTracks(); }
        else this._renderView();
    },
    _fitAllTracks() {
        const L = this._L;
        if (! L || ! this._map) return;
        const pts = [];
        for (const t of (this.tracks || [])) for (const p of (t.points || [])) pts.push([p.lat, p.lng]);
        if (pts.length) { try { this._map.fitBounds(L.latLngBounds(pts), { padding: [48, 48], maxZoom: 15, animate: mapAnimation() }); } catch (e) { /* ignore */ } }
    },

    _drawTracks() {
        const L = this._L;
        if (! L) return;
        // Heatmap: draw EVERY track as a low-opacity warm polyline. SVG alpha blends on
        // overlap, so frequently-walked segments render darker (a route-frequency heatmap).
        // No per-track colour / click / arrows — it's an aggregate view.
        if (this.heatOn && this.view === 'tracks') {
            for (const track of this.tracks) {
                const latlngs = (track.points || []).map((p) => [p.lat, p.lng]);
                if (latlngs.length < 2) continue;
                try {
                    const line = L.polyline(latlngs, { color: '#ef4444', weight: 5, opacity: 0.13, lineJoin: 'round', lineCap: 'round', interactive: false }).addTo(this._map);
                    this._trackLayers.push(line);
                } catch (e) { /* ignore */ }
            }
            return;
        }
        // In the detail view only the selected track is drawn.
        const detail = this.view === 'detail';
        this.tracks.forEach((track, i) => {
            if (detail && track.id !== this.selectedTrackId) return;
            const latlngs = (track.points || []).map((p) => [p.lat, p.lng]);
            if (latlngs.length < 2) return;
            const color = TRACK_COLORS[i % TRACK_COLORS.length];
            const selected = this.selectedTrackId === track.id;
            try {
                const line = L.polyline(latlngs, {
                    color,
                    weight: selected ? 5 : 3,
                    opacity: selected || ! this.selectedTrackId ? 0.9 : 0.4,
                    lineJoin: 'round',
                    lineCap: 'round',
                }).addTo(this._map);
                line.on('click', () => { this.selectedTrackId = track.id; });
                this._trackLayers.push(line);
                // Direction-of-travel arrows along the selected track, at regular
                // spacing (points in track order → the tour was walked start→end).
                if (selected) this._directionArrows(track, color);
            } catch (e) { /* ignore a track that fails to add */ }
        });
    },

    // Compass bearing (deg, 0 = north, clockwise) from a → b.
    _bearing(lat1, lng1, lat2, lng2) {
        const toRad = (d) => (d * Math.PI) / 180;
        const φ1 = toRad(lat1), φ2 = toRad(lat2), Δλ = toRad(lng2 - lng1);
        const y = Math.sin(Δλ) * Math.cos(φ2);
        const x = Math.cos(φ1) * Math.sin(φ2) - Math.sin(φ1) * Math.cos(φ2) * Math.cos(Δλ);
        return ((Math.atan2(y, x) * 180) / Math.PI + 360) % 360;
    },

    // Place small triangular arrows along a track pointing in the travel direction,
    // spaced ~evenly by distance (4..40 arrows depending on length). Non-interactive;
    // stored in _trackLayers so they clear with the polyline.
    _directionArrows(track, color) {
        const L = this._L;
        const pts = (track.points || []).filter((p) => Number.isFinite(p.lat) && Number.isFinite(p.lng));
        if (! L || pts.length < 2) return;
        const cum = [0];
        let total = 0;
        for (let i = 1; i < pts.length; i++) { total += haversineM(pts[i - 1].lat, pts[i - 1].lng, pts[i].lat, pts[i].lng); cum.push(total); }
        if (total < 80) return;
        const count = Math.min(40, Math.max(4, Math.round(total / 400)));
        const step = total / (count + 1);
        let seg = 1;
        for (let k = 1; k <= count; k++) {
            const target = step * k;
            while (seg < pts.length && cum[seg] < target) seg++;
            if (seg >= pts.length) break;
            const a = pts[seg - 1], b = pts[seg];
            const span = cum[seg] - cum[seg - 1];
            const t = span > 0 ? (target - cum[seg - 1]) / span : 0;
            const lat = a.lat + (b.lat - a.lat) * t;
            const lng = a.lng + (b.lng - a.lng) * t;
            const deg = this._bearing(a.lat, a.lng, b.lat, b.lng);
            try {
                const icon = L.divIcon({
                    className: 'explore-arrow',
                    html: `<div style="transform:rotate(${deg}deg);color:${color};font-size:13px;line-height:0;text-shadow:0 0 2px rgba(255,255,255,.9),0 0 2px rgba(255,255,255,.9);">▲</div>`,
                    iconSize: [14, 14],
                    iconAnchor: [7, 7],
                });
                const m = L.marker([lat, lng], { icon, interactive: false, keyboard: false }).addTo(this._map);
                this._trackLayers.push(m);
            } catch (e) { /* ignore */ }
        }
    },

    // Thumbnail divIcon for a coupled photo; larger + accent-ringed when focused.
    _photoIcon(focused) {
        const L = this._L;
        const size = focused ? 46 : 30;
        const radius = focused ? 12 : 9;
        const border = focused ? '3px solid #7066f5' : '2px solid #fff';
        const shadow = focused ? '0 2px 10px rgba(0,0,0,.5)' : '0 1px 4px rgba(0,0,0,.4)';
        return L.divIcon({
            className: 'explore-pin',
            html: `<span style="display:block;width:${size}px;height:${size}px;border-radius:${radius}px;border:${border};box-shadow:${shadow};background:#7066f5 center/cover no-repeat;"></span>`,
            iconSize: [size, size],
            iconAnchor: [size / 2, size / 2],
        });
    },

    _applyThumb(marker, photo) {
        this._thumbFor(photo, () => Boolean(marker.getElement())).then((url) => {
            if (! url) return;
            const span = marker.getElement()?.querySelector('span');
            if (span) span.style.backgroundImage = `url("${url}")`;
        });
    },

    _visiblePoint(lat, lng, bounds = this._map.getBounds().pad(0.1), center = this._map.getCenter().lng) {
        // Leaflet may show a copy of the world across the antimeridian.
        const position = [lat, lng + 360 * Math.round((center - lng) / 360)];
        return bounds.contains(position) ? position : null;
    },

    _drawDetailPhotos() {
        const L = this._L;
        if (!L || this.view !== 'detail') return;
        this._photoMarkers = {};
        const bounds = this._map.getBounds().pad(0.1);
        const center = this._map.getCenter().lng;
        for (const photo of this.coupledPhotos) {
            const point = this._photoPosition(photo);
            if (!point) continue;
            const focused = this.focusedPhotoId === photo.id;
            const pos = this._visiblePoint(...point, bounds, center);
            if (!pos || (!focused && this._markers.length >= MAX_VISIBLE_PHOTO_PINS)) continue;
            try {
                const marker = L.marker(pos, { icon: this._photoIcon(focused), zIndexOffset: focused ? 1000 : 500 }).addTo(this._map);
                marker.on('click', () => this.focusPhoto(photo));
                this._photoMarkers[photo.id] = { marker, photo };
                this._markers.push(marker);
                this._applyThumb(marker, photo);
            } catch { /* Skip positions rejected by Leaflet. */ }
        }
    },

    _drawMediaPins() {
        const L = this._L, map = this._map;
        if (!L || !map) return;
        const bounds = map.getBounds().pad(0.1);
        const center = map.getCenter().lng;
        const cells = new Map();
        for (const photo of this.placedMedia) {
            const pos = this._visiblePoint(photo._lat, photo._lng, bounds, center);
            if (!pos) continue;
            const point = map.latLngToContainerPoint(pos);
            const key = `${Math.floor(point.x / MEDIA_PIN_CELL)},${Math.floor(point.y / MEDIA_PIN_CELL)}`;
            const cell = cells.get(key);
            if (cell) {
                cell.count++;
                cell.bounds.extend(pos);
            } else if (cells.size < MAX_VISIBLE_PHOTO_PINS) {
                cells.set(key, { count: 1, photo, pos, bounds: L.latLngBounds([pos]) });
            }
        }
        for (const { count, photo, pos, bounds: cellBounds } of cells.values()) {
            const clustered = count > 1;
            const icon = clustered ? L.divIcon({
                className: 'explore-pin',
                html: `<span class="flex h-9 w-9 items-center justify-center rounded-full border-2 border-white bg-accent text-xs font-semibold text-white shadow">${count}</span>`,
                iconSize: [36, 36],
                iconAnchor: [18, 18],
            }) : this._photoIcon(false);
            const marker = L.marker(pos, { icon, title: clustered ? (labels.mediaGroup || ':n photos').replace(':n', count) : photo.name || '' }).addTo(map);
            this._markers.push(marker);
            if (clustered) marker.on('click', () => map.fitBounds(cellBounds, { maxZoom: 18, animate: mapAnimation() }));
            else this._applyThumb(marker, photo);
        }
    },

    // Recenter/zoom to fit everything currently placed.
    fitToData() {
        const L = this._L;
        if (! this._map || ! this._mapReady || ! L) return;
        const pts = [];
        if (this.view === 'detail') {
            const t = this.selectedTrack;
            if (t) for (const p of (t.points || [])) pts.push([p.lat, p.lng]);
        } else if (this.view === 'tracks') {
            for (const t of this.tracks) for (const p of (t.points || [])) pts.push([p.lat, p.lng]);
        } else {
            for (const m of this.placedMedia) pts.push([m._lat, m._lng]);
        }
        if (pts.length === 0) return;
        try { this._map.fitBounds(L.latLngBounds(pts), { padding: [48, 48], maxZoom: 15, animate: mapAnimation() }); } catch (e) { /* ignore */ }
    },

    /* ------------------------------------------------------------- Map search */

    resetSearch() {
        this._placeRequest?.abort();
        this._placeRequest = null;
        this.searchResults = [];
        this.searchMsg = '';
    },

    get canSearchPlace() { return canSearchPlace(this.searchQuery); },

    async searchPlace() {
        if (this.state !== 'ready' || this._placeRequest || !this.canSearchPlace) return;
        this.resetSearch();
        const controller = new AbortController();
        this._placeRequest = controller;
        const timer = setTimeout(() => controller.abort(), 10000);
        try {
            const results = await searchPlaces(this.searchQuery, controller.signal);
            if (this._placeRequest !== controller || this.state !== 'ready') return;
            this.searchResults = results;
            if (!this.searchResults.length) this.searchMsg = labels.searchNotFound || 'Nothing found.';
        } catch {
            if (this._placeRequest === controller) this.searchMsg = labels.searchFailed || 'Place search failed.';
        } finally {
            clearTimeout(timer);
            if (this._placeRequest === controller) this._placeRequest = null;
        }
    },

    // Enter always searches locally, even with street tiles enabled.
    async runSearch() {
        this.resetSearch();
        const action = classifySearch(this.searchQuery);
        if (! action) return;

        if (action.kind === 'coords') { this._goToPlace(action.lat, action.lng); return; }

        if (action.q) {
            const query = action.q.toLowerCase();
            for (const track of this.tracks) {
                if (!track.name?.toLowerCase().includes(query)) continue;
                const point = track.points?.[0];
                if (point) this.searchResults.push({ display: track.name, lat: point.lat, lng: point.lng });
            }
        }
        if (!this.searchResults.length) this.searchMsg = labels.searchNotFound || 'Nothing found.';
    },

    pickSearchResult(r) {
        this.searchResults = [];
        this._goToPlace(r.lat, r.lng, r.display);
    },

    // Fly to a coordinate and drop a temporary search marker + popup.
    _goToPlace(lat, lng, label) {
        const L = this._L;
        if (! this._map || ! this._mapReady || ! L) return;
        if (this._searchMarker) { try { this._searchMarker.remove(); } catch (e) { /* ignore */ } this._searchMarker = null; }
        const coordText = `${(+lat).toFixed(6)}, ${(+lng).toFixed(6)}`;
        const title = label || coordText;
        try {
            this._searchMarker = L.marker([lat, lng]).addTo(this._map)
                .bindPopup(`<strong>${escapeHtml(title)}</strong><br><span style="color:#6b7280">${escapeHtml(coordText)}</span>`)
                .openPopup();
            this._map.flyTo([lat, lng], Math.max(this._map.getZoom() || 0, 14), { animate: mapAnimation(), duration: 0.6 });
        } catch (e) { /* ignore */ }
        this.searchMsg = (labels.searchResult || 'Found: :place').replace(':place', title);
    },

    /* -------------------------------------------------------- Media placement */

    // Photos with a resolved map position: EXIF GPS first, else the coupling's
    // interpolated lat/lng. Returns copies carrying _lat/_lng/_source.
    get placedMedia() {
        void this._mut;
        const out = [];
        for (const p of this.photos) {
            const lat = p.lat != null ? parseFloat(p.lat) : null;
            const lng = p.lng != null ? parseFloat(p.lng) : null;
            if (lat != null && lng != null && Number.isFinite(lat) && Number.isFinite(lng)) {
                out.push({ ...p, _lat: lat, _lng: lng, _source: 'exif' });
                continue;
            }
            const c = this.couplings[p.id];
            if (c && c.lat != null && c.lng != null) {
                const cl = parseFloat(c.lat), cg = parseFloat(c.lng);
                if (Number.isFinite(cl) && Number.isFinite(cg)) out.push({ ...p, _lat: cl, _lng: cg, _source: c.source || 'interpolated' });
            }
        }
        return out;
    },
    placedCount() { return this.placedMedia.length; },

    // Placed media filtered by the client-side filename search (case-insensitive).
    get filteredMedia() {
        void this._mut;
        const q = this.mediaQuery.trim().toLowerCase();
        const all = this.placedMedia;
        if (! q) return all;
        return all.filter((m) => String(m.name || m.id || '').toLowerCase().includes(q));
    },

    // Tracks filtered by the client-side name search (case-insensitive substring).
    get filteredTracks() {
        void this._mut;
        const q = this.trackQuery.trim().toLowerCase();
        if (! q) return this.tracks;
        return this.tracks.filter((t) => String(t.name || '').toLowerCase().includes(q));
    },

    /* --------------------------------------------------------------- Import */

    // File input change handler: read + parse each file, push the track, seal
    // the raw bytes (best-effort), then re-match photos.
    async onImport(event) {
        const files = [...(event.target.files || [])];
        event.target.value = ''; // allow re-picking the same file
        if (! files.length) return;
        this.importing = true;
        this.error = '';
        try {
            for (const file of files) {
                try { await this._importOne(file); }
                catch (e) { this.error = (labels.importFailed || 'Import failed') + ': ' + ((e && e.message) || e); }
            }
            await this.matchPhotos();
        } finally {
            this.importing = false;
        }
    },

    async _importOne(file) {
        const name = file.name || 'track';
        const ext = (name.split('.').pop() || '').toLowerCase();
        const tracks = this.tracks;
        const active = () => this.state === 'ready' && this.tracks === tracks;
        const bytes = await file.arrayBuffer();
        const digest = Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256', bytes)),
            n => n.toString(16).padStart(2, '0')).join('');
        if (!active()) return;
        let entry = tracks.find(t => t.sourceDigest === digest);
        if (!entry) {
            let track;
            if (ext === 'fit') track = parseTrackBinary(bytes, name);
            else if (ext === 'kmz') {
                const kml = await this._extractKmlFromKmz(new Uint8Array(bytes));
                track = parseTrack(kml, name.replace(/\.kmz$/i, '.kml'));
            } else track = parseTrack(new TextDecoder().decode(bytes), name);
            entry = { id: window.LLModuleStore.explore.newId(), ...track, importedAt: new Date().toISOString(),
                sourceDigest: digest, rawBlobId: null, rawBlobKey: null };
        }
        if (!active()) return;
        if (!entry.rawBlobId) {
            try {
                const sealed = await this._sealRaw(bytes, name);
                if (!active()) return;
                entry.rawBlobId = sealed.id;
                entry.rawBlobKey = sealed.key;
            } catch { /* The track list indicates when to retry the same file. */ }
        }
        if (!active()) return;
        if (!tracks.some(t => t.id === entry.id)) tracks.push(entry);
        this._save();
        this.selectedTrackId = entry.id;
        this.view = 'tracks';
    },

    // Unzip a KMZ (a zip) with fflate and return the inner KML text. Picks the
    // first *.kml entry (KMZ convention is a single doc.kml at the root).
    async _extractKmlFromKmz(bytes) {
        const { unzipSync, strFromU8 } = await import('fflate');
        const files = unzipSync(bytes);
        const kmlName = Object.keys(files).find((n) => /\.kml$/i.test(n));
        if (! kmlName) throw new Error(labels.kmzNoKml || 'No KML in KMZ');
        return strFromU8(files[kmlName]);
    },

    // Encrypt the raw track bytes with a fresh per-blob key (Padmé-padded) and
    // upload; returns { id, key }. The plaintext never leaves the browser
    // un-sealed — the id + key live sealed inside the manifest for later export.
    async _sealRaw(raw, name) {
        const bytes = raw instanceof ArrayBuffer ? new Uint8Array(raw)
            : (raw instanceof Uint8Array ? raw : new TextEncoder().encode(String(raw)));
        const enc = window.Vault.encryptContent(bytes, { name, mime: 'application/octet-stream' });
        const cipher = new File([await padBlob(enc.blob)], 'blob.enc', { type: 'application/octet-stream' });
        const data = new FormData();
        data.append('_token', config.token);
        data.append('file', cipher, cipher.name);
        const res = await fetch(config.uploadUrl, { method: 'POST', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, body: data });
        if (! res.ok) throw new Error('upload failed');
        const d = await res.json();
        return { id: d.id, key: enc.encFileKey };
    },

    /* ------------------------------------------------------- Photo coupling */

    // Match every gallery photo against the imported tracks using the current
    // tolerances, writing results into data.couplings. A photo already given a
    // manual coupling is left untouched.
    async matchPhotos(silent = false) {
        if (! this.tracks.length || ! this.photos.length) return;
        if (! silent) this.busy = true;
        // Observe manual couplings pinned on ANOTHER device before we auto-(re)match:
        // matchPhotos deletes/rewrites non-manual couplings, and the module-store merge
        // is delete-wins — so without a refresh a stale auto-coupling here would 409-drop
        // a concurrent manual pin. refresh() merges the server state in place (couplings
        // object identity preserved), so line "source === 'manual'" then skips it. (#30)
        try { await window.LLModuleStore.explore.refresh(); } catch (e) { /* offline — keep local */ }
        try {
            const matchTracks = this.tracks.map((t) => ({ id: t.id, points: t.points || [] }));
            const opts = { timeToleranceS: this.settings.couplingTimeToleranceS, distanceToleranceM: this.settings.couplingDistanceToleranceM };
            let n = 0;
            for (const p of this.photos) {
                if (this.couplings[p.id] && this.couplings[p.id].source === 'manual') continue;
                const photoLat = p.lat != null ? parseFloat(p.lat) : null;
                const photoLng = p.lng != null ? parseFloat(p.lng) : null;
                const photoTime = p.taken_at ? Date.parse(p.taken_at) : (p.created ? Date.parse(p.created) : null);
                const m = matchPhotoToTracks(
                    { photoLat, photoLng, photoTime: Number.isFinite(photoTime) ? photoTime : null },
                    matchTracks, opts,
                );
                if (m.source === 'none') { delete this.couplings[p.id]; continue; }
                this.couplings[p.id] = { trackId: m.trackId, source: m.source, lat: m.lat ?? null, lng: m.lng ?? null };
                n++;
            }
            if (n > 0) this._save();
            if (! silent) window.llToast?.((labels.matched || ':n matched').replace(':n', n));
        } finally {
            if (! silent) this.busy = false;
        }
    },

    // Open the assign-to-tour modal for a photo (search + filter over tracks).
    openAssign(mediaId) {
        this.assignFor = mediaId;
        this.assignQuery = '';
        this.assignSource = 'all';
    },
    closeAssign() { this.assignFor = null; },

    // Tracks offered in the assign modal: name autocomplete + source filter.
    get assignCandidates() {
        void this._mut;
        const q = (this.assignQuery || '').trim().toLowerCase();
        const src = this.assignSource || 'all';
        return this.tracks.filter((t) => {
            if (src !== 'all') {
                const kind = t.sourceFormat === 'planned' || t.sourceFormat === 'recorded' ? t.sourceFormat : 'imported';
                if (kind !== src) return false;
            }
            return ! q || (t.name || '').toLowerCase().includes(q);
        });
    },

    // Manually pin a photo to a specific track (interpolated position by time),
    // marking the coupling as 'manual' so a re-match won't overwrite it.
    assignToTrack(mediaId, trackId) {
        const p = this.photos.find((x) => x.id === mediaId);
        const track = this.tracks.find((t) => t.id === trackId);
        if (! p || ! track) return;
        const photoTime = p.taken_at ? Date.parse(p.taken_at) : (p.created ? Date.parse(p.created) : null);
        const matchTracks = [{ id: track.id, points: track.points || [] }];
        const m = matchPhotoToTracks(
            { photoLat: null, photoLng: null, photoTime: Number.isFinite(photoTime) ? photoTime : null },
            matchTracks,
            { timeToleranceS: Number.MAX_SAFE_INTEGER / 2000, distanceToleranceM: 0 },
        );
        const lat = p.lat != null ? parseFloat(p.lat) : (m.lat ?? null);
        const lng = p.lng != null ? parseFloat(p.lng) : (m.lng ?? null);
        this.couplings[mediaId] = { trackId, source: 'manual', lat, lng };
        this.assignFor = null;
        this._save();
    },

    clearCoupling(mediaId) {
        delete this.couplings[mediaId];
        this._save();
    },

    // Track-detail "add photos" picker: choose from ALL gallery photos (including
    // ones with no GPS, which never appear in the map media list) and toggle their
    // coupling to this track. This is the entry point for manually attaching
    // photos to a tour — the map list only shows already-placed media.
    openPhotoPicker(trackId) {
        this.photoPickerFor = trackId || this.selectedTrackId;
        this.photoPickerQuery = '';
    },
    closePhotoPicker() { this.photoPickerFor = null; },
    get pickerPhotos() {
        void this._mut;
        const q = this.photoPickerQuery.trim().toLowerCase();
        let list = this.photos;
        if (q) list = list.filter((p) => String(p.name || p.id || '').toLowerCase().includes(q));
        // Show the newest first (by capture time, else upload time).
        const ts = (p) => {
            const v = p.taken_at ? Date.parse(p.taken_at) : (p.created ? Date.parse(p.created) : NaN);
            return Number.isFinite(v) ? v : 0;
        };
        return list.slice().sort((a, b) => ts(b) - ts(a));
    },
    // Whether a photo is already coupled to the picker's track.
    pickerCoupled(mediaId) {
        const c = this.couplings[mediaId];
        return !! (c && c.trackId === this.photoPickerFor);
    },
    // Toggle a photo's coupling to the picker's track (add / remove).
    togglePickerPhoto(mediaId) {
        if (! this.photoPickerFor) return;
        const trackId = this.photoPickerFor;
        if (this.pickerCoupled(mediaId)) this.clearCoupling(mediaId);
        else this.assignToTrack(mediaId, trackId);
        // assignToTrack clears assignFor (the other modal); the picker stays open.
    },

    couplingLabel(mediaId) {
        const c = this.couplings[mediaId];
        const src = c ? c.source : 'none';
        return {
            exif: labels.sourceExif, interpolated: labels.sourceInterpolated,
            manual: labels.sourceManual, none: labels.sourceNone,
        }[src] || labels.sourceNone || 'Unplaced';
    },

    /* -------------------------------------------------------- Settings */

    saveSettings() {
        this.settings.couplingTimeToleranceS = Math.max(0, parseInt(this.settings.couplingTimeToleranceS, 10) || 0);
        this.settings.couplingDistanceToleranceM = Math.max(0, parseInt(this.settings.couplingDistanceToleranceM, 10) || 0);
        this._save();
        this.settingsOpen = false;
        this.matchPhotos();
    },

    /* -------------------------------------------------------- Track actions */

    selectTrack(id) { this.selectedTrackId = this.selectedTrackId === id ? null : id; },

    get selectedTrack() { void this._mut; return this.tracks.find((t) => t.id === this.selectedTrackId) || null; },

    // Open the full-detail panel for a track (dedicated view + fitted map).
    openDetail(id) {
        this.selectedTrackId = id;
        this.renamingId = null;
        this.view = 'detail';
        // Auto-match photos to this (and every) track on open so a photo taken on
        // the tour shows up without the user hunting for a match button. Silent +
        // idempotent (skips manual couplings, only saves when something changed).
        this.matchPhotos(true);
    },

    // Return to the tracks list from the detail view.
    backToList() {
        this.view = 'tracks';
        this.renamingId = null;
    },

    async deleteTrack(track) {
        if (! await this.$store.confirm.ask(labels.deleteTrackConfirm || 'Delete this track?')) return;
        // Drop couplings that pointed at this track.
        for (const [mid, c] of Object.entries(this.couplings)) if (c.trackId === track.id) delete this.couplings[mid];
        // Best-effort cleanup of the sealed raw-track blob (orphan sweep is the
        // backstop; a failed delete just leaves an orphan the sweep collects).
        if (track.rawBlobId) {
            try {
                await fetch(`${config.deleteUrl || '/explore/blob'}/${encodeURIComponent(track.rawBlobId)}`, {
                    method: 'DELETE',
                    headers: { 'X-CSRF-TOKEN': config.token, 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
                });
            } catch (e) { /* orphan sweep handles it */ }
        }
        // Resolve the index by id AFTER the awaits (confirm + blob delete). A concurrent
        // 409 rebase may have reordered this.tracks in the meantime, so an index computed
        // earlier could splice out the WRONG track.
        const idx = this.tracks.findIndex((t) => t.id === track.id);
        if (idx < 0) { this._save(); return; }
        this.tracks.splice(idx, 1);
        if (this.selectedTrackId === track.id) { this.selectedTrackId = null; if (this.view === 'detail') this.view = 'tracks'; }
        this._save();
    },

    /* --------------------------------------------------------- Rename / note */

    // Download a track (recorded, imported or planned) as a GPX file. Fully
    // client-side from the already-decrypted points — nothing leaves the ZK
    // boundary; the server never sees the track in the clear.
    downloadGpx(track) {
        if (! track || ! (track.points || []).length) return;
        const gpx = buildGpx(track);
        if (! gpx) return;
        saveBlobAs(new TextEncoder().encode(gpx), gpxFilename(track.name), 'application/gpx+xml');
    },

    startRename(track) {
        this.renamingId = track.id;
        this.renameValue = track.name || '';
        this.$nextTick(() => { try { this.$refs.renameInput?.focus(); this.$refs.renameInput?.select(); } catch (e) { /* ignore */ } });
    },
    cancelRename() { this.renamingId = null; this.renameValue = ''; },
    saveRename(track) {
        const name = String(this.renameValue || '').trim();
        if (name) { track.name = name; this._save(); }
        this.renamingId = null;
        this.renameValue = '';
    },

    // Free-text note on a track (debounced-persisted through the store touch()).
    saveNote(track, value) {
        const note = String(value ?? '').trim();
        if (note) track.note = note; else delete track.note;
        this._save();
    },

    /* --------------------------------------------------------- Tour planning */

    togglePlan() { this.planning ? this._exitPlan() : this._enterPlan(); },

    _enterPlan() {
        if (! this._map || ! this._mapReady || ! this._L) return;
        this.view = 'tracks';
        this.planning = true;
        this.selectedTrackId = null;
        this.planPoints = [];
        // Clear whatever route/pins were on the map so only the new plan shows.
        this._clearTrackLayers();
        this._clearMarkers();
        this._hideHover();
        this._planClick = (e) => this._addWaypoint(e.latlng.lat, e.latlng.lng);
        this._map.on('click', this._planClick);
    },

    _exitPlan() {
        this.planning = false;
        this.planPoints = [];
        if (this._map && this._planClick) { try { this._map.off('click', this._planClick); } catch (e) { /* ignore */ } }
        this._planClick = null;
        if (this._planLayer) { try { this._planLayer.remove(); } catch (e) { /* ignore */ } this._planLayer = null; }
        for (const m of this._planMarkers) { try { m.remove(); } catch (e) { /* ignore */ } }
        this._planMarkers = [];
        this._renderView(); // restore the normal track/pin layers
    },

    cancelPlan() { this._exitPlan(); },

    _addWaypoint(lat, lng) {
        this.planPoints.push([lat, lng]);
        // A new waypoint invalidates any previously snapped geometry + its rich
        // metadata until the re-route lands, so the preview/stats never show a
        // route for stale points.
        this._drawPlan();
    },

    undoWaypoint() {
        this.planPoints.pop();
        this._drawPlan();
    },

    _planLine() { return this.planPoints; },

    /* ------------------------------------------------- Live planning stats */

    get planDistanceM() {
        const line = this._planLine();
        if (! Array.isArray(line) || line.length < 2) return 0;
        let sum = 0;
        for (let i = 1; i < line.length; i++) {
            sum += haversineM(line[i - 1][0], line[i - 1][1], line[i][0], line[i][1]);
        }
        return sum;
    },

    _drawPlan() {
        const L = this._L;
        if (! this._map || ! L) return;
        if (this._planLayer) { try { this._planLayer.remove(); } catch (e) { /* ignore */ } this._planLayer = null; }
        for (const m of this._planMarkers) { try { m.remove(); } catch (e) { /* ignore */ } }
        this._planMarkers = [];
        const line = this._planLine();
        if (line.length >= 2) {
            try {
                this._planLayer = L.polyline(line, {
                    color: '#7066f5', weight: 4, opacity: 0.9,
                    dashArray: '6 6',
                }).addTo(this._map);
            } catch (e) { /* ignore */ }
        }
        // Vertex markers always mark the user's clicked waypoints.
        for (const [lat, lng] of this.planPoints) {
            try {
                this._planMarkers.push(L.circleMarker([lat, lng], { radius: 4, color: '#fff', weight: 2, fillColor: '#7066f5', fillOpacity: 1 }).addTo(this._map));
            } catch (e) { /* ignore */ }
        }
    },

    async savePlan() {
        if (this.planPoints.length < 2) return;
        const name = await this.$store.confirm.prompt('', { placeholder: labels.routeName || '', ok: labels.save || '' });
        if (name === null) return; // cancelled
        const track = buildPlannedTrack(
            this._planLine(),
            String(name || '').trim() || labels.plannedRoute || 'Route',
            window.LLModuleStore.explore.newId(),
            new Date().toISOString(),
        );
        if (! track) return;
        this.tracks.push(track);
        this._exitPlan();
        this._save();
        this.selectedTrackId = track.id;
    },

    trackColor(track) {
        const i = this.tracks.findIndex((t) => t.id === track.id);
        return TRACK_COLORS[(i < 0 ? 0 : i) % TRACK_COLORS.length];
    },

    /* --------------------------------------------------- Formatting helpers */

    // Distance/elevation honour the user's global unit preference (km/mi, m/ft);
    // the canonical value stays in metres — these convert for display only.
    fmtDistance(m) {
        if (! (m > 0)) return '0 ' + distanceUnit();
        return distanceLabel(m, m < 10000 ? 2 : 1);
    },
    fmtDuration(s) {
        s = Math.round(s || 0);
        const h = Math.floor(s / 3600), min = Math.floor((s % 3600) / 60);
        return h > 0 ? `${h}h ${min}m` : `${min}m`;
    },
    // Speed in the distance unit's system: km/h for metric, mph for miles.
    fmtSpeed(mps) {
        const perHourM = (mps || 0) * 3600;
        const d = convertDistance(perHourM, 1);
        return d.value + ' ' + d.unit + '/h';
    },
    fmtEle(m) { return m == null ? '—' : elevationLabel(m); },
    fmtDateTime(iso) { return iso ? (formatDate(iso, { dateStyle: 'medium', timeStyle: 'short' }) || '—') : '—'; },

    /* ------------------------------------------------------ Elevation chart */

    _destroyChart() {
        if (this._chartAbort) { this._chartAbort.abort(); this._chartAbort = null; }
        if (this._chart) { try { this._chart.destroy(); } catch (e) { /* ignore */ } this._chart = null; }
    },

    // True when the selected track has a usable elevation profile.
    get hasElevationProfile() {
        void this._mut;
        const t = this.selectedTrack;
        return !! t && hasElevation((t.stats && t.stats.elevationProfile) || []);
    },

    // The selected track's coupled photos, chronologically ordered (by capture
    // time, falling back to filename). Used by the detail-view thumbnail strip.
    get coupledPhotos() {
        void this._mut;
        const t = this.selectedTrack;
        if (! t) return [];
        const out = [];
        for (const p of this.photos) {
            const c = this.couplings[p.id];
            if (c && c.trackId === t.id) out.push(p);
        }
        const ts = (p) => {
            const v = p.taken_at ? Date.parse(p.taken_at) : (p.created ? Date.parse(p.created) : NaN);
            return Number.isFinite(v) ? v : Infinity;
        };
        out.sort((a, b) => (ts(a) - ts(b)) || String(a.name || '').localeCompare(String(b.name || '')));
        return out;
    },

    // Whether the health profile is complete enough to show a calorie estimate
    // (height + sex + a recorded weight, per the user's opt-in condition).
    get hasHealthForCalories() {
        void this._mut;
        const h = this.healthProfile;
        return !! (h && Number(h.heightCm) > 0 && h.sex && Number(this.latestWeightKg) > 0);
    },
    // Estimated kcal for a track, or null when health data is incomplete / no stats.
    caloriesFor(track) {
        if (! this.hasHealthForCalories || ! track || ! track.stats) return null;
        const s = track.stats;
        return estimateCalories({
            distanceM: s.distanceM,
            durationS: s.durationMovingS || s.durationTotalS || 0,
            ascentM: s.ascentM,
            weightKg: this.latestWeightKg,
            sex: this.healthProfile.sex,
        });
    },

    // Comparison across every track that covers the SAME route as the selected
    // one (a loop/out-and-back repeated) — for spotting improvement in pace or
    // effort. Returns rows sorted by date (newest first), each with duration,
    // average speed and calories, plus which row is the fastest.
    get routeComparison() {
        void this._mut;
        const t = this.selectedTrack;
        if (! t) return [];
        const group = routeGroup(t, this.tracks);
        if (group.length < 2) return []; // nothing to compare against
        const rows = group.map((tr) => {
            const s = tr.stats || {};
            const durS = s.durationMovingS || s.durationTotalS || 0;
            const speedMps = s.avgSpeedMps || (durS > 0 ? (s.distanceM || 0) / durS : 0);
            return {
                id: tr.id,
                name: tr.name,
                when: tr.startedAt || tr.importedAt || null,
                durationS: durS,
                speedMps,
                calories: this.caloriesFor(tr),
                isCurrent: tr.id === t.id,
            };
        });
        // Fastest = highest average speed among timed tracks.
        let bestId = null, bestSpeed = -1;
        for (const r of rows) if (r.speedMps > bestSpeed) { bestSpeed = r.speedMps; bestId = r.id; }
        for (const r of rows) r.isFastest = r.id === bestId && r.speedMps > 0;
        rows.sort((a, b) => new Date(b.when || 0) - new Date(a.when || 0));
        return rows;
    },

    // Render an elevation-over-distance profile for the selected track; hovering
    // the chart moves a circle marker to the matching point on the map. The
    // x-axis is distance in km, the y-axis elevation in m; the profile is
    // downsampled for a clean line, and the sample→track-point index map keeps
    // the hover marker accurate. Planned/GPS-only tracks (no elevation) skip the
    // chart — the blade shows a "no elevation" state instead.
    async renderElevation() {
        this._destroyChart();
        const track = this.selectedTrack;
        const el = this.$refs.elevation;
        if (! el || ! track) return;
        el.innerHTML = ''; // drop any orphaned uPlot DOM from a superseded render
        const profile = (track.stats && track.stats.elevationProfile) || [];
        if (! hasElevation(profile)) return;

        const { xs, ys, idx } = downsampleProfile(profile, 400);
        if (xs.length < 2) return;

        // Concurrency guard: openDetail flips both `view` and `selectedTrackId`,
        // firing two watchers → two async renders racing into the same container.
        // A monotonic token lets only the latest win (both awaited loadUplot()).
        const token = (this._elToken = (this._elToken || 0) + 1);
        const UPlot = await loadUplot();
        if (token !== this._elToken || ! el.isConnected) return;
        this._destroyChart();
        el.innerHTML = '';
        const isDark = document.documentElement.classList.contains('dark');
        const grid = isDark ? 'rgba(255,255,255,0.08)' : 'rgba(0,0,0,0.06)';
        const axis = isDark ? 'rgba(255,255,255,0.35)' : 'rgba(0,0,0,0.35)';
        const du = distanceUnit();
        const eu = elevationUnit();
        // xs come in km, ys in metres; convert both to the user's units for display.
        const xu = xs.map((v) => distanceValue(v * 1000, 2));
        const yu = ys.map((v) => (v == null ? null : elevationValue(v, 1)));

        const opts = {
            width: el.clientWidth || 600,
            height: 220,
            cursor: { drag: { x: false, y: false }, points: { size: 7 } },
            scales: { x: { time: false }, y: {} },
            axes: [
                {
                    stroke: axis, grid: { stroke: grid, width: 1 }, ticks: { stroke: grid, width: 1 },
                    values: (_u, vals) => vals.map((v) => v.toFixed(1) + ' ' + du),
                },
                {
                    stroke: axis, grid: { stroke: grid, width: 1 }, ticks: { stroke: grid, width: 1 }, size: 52,
                    values: (_u, vals) => vals.map((v) => Math.round(v) + ' ' + eu),
                },
            ],
            series: [
                { label: du },
                { label: labels.elevation || 'Elevation', stroke: '#7066f5', fill: 'rgba(112,102,245,0.15)', width: 2, spanGaps: true, value: (_u, v) => (v == null ? '—' : Math.round(v) + ' ' + eu) },
            ],
            hooks: {
                setCursor: [(u) => {
                    const ci = u.cursor.idx;
                    if (ci == null) { this._hideHover(); return; }
                    const pointIdx = idx[ci];
                    const pt = track.points && track.points[pointIdx];
                    if (pt) this._showHover(pt.lat, pt.lng);
                }],
            },
        };
        this._chart = new UPlot(opts, [xu, yu], el);

        this._chartAbort = new AbortController();
        el.addEventListener('mouseleave', () => this._hideHover(), { signal: this._chartAbort.signal });
    },

    _showHover(lat, lng) {
        const L = this._L;
        if (! this._map || ! this._mapReady || ! L) return;
        if (! this._hoverMarker) {
            this._hoverMarker = L.circleMarker([lat, lng], {
                radius: 6, color: '#fff', weight: 2, fillColor: '#7066f5', fillOpacity: 1,
            });
        } else {
            this._hoverMarker.setLatLng([lat, lng]);
        }
        this._hoverMarker.addTo(this._map);
    },
    _hideHover() { if (this._hoverMarker) { try { this._hoverMarker.remove(); } catch (e) { /* ignore */ } } },

    // Position of a coupled photo ON the route. Prefer the coupling's stored lat/lng
    // (computed at assign time — real GPS, or time-interpolated), then the photo's
    // own hot-record GPS, then a live interpolation of the track by capture time.
    _photoPosition(photo) {
        if (! photo) return null;
        const num = (v) => { const n = parseFloat(v); return Number.isFinite(n) ? n : null; };
        const c = this.couplings[photo.id];
        let lat = c ? num(c.lat) : null;
        let lng = c ? num(c.lng) : null;
        if (lat === null || lng === null) { lat = num(photo.lat); lng = num(photo.lng); }
        if ((lat === null || lng === null) && this.selectedTrack) {
            const when = photo.taken_at ? Date.parse(photo.taken_at) : (photo.created ? Date.parse(photo.created) : NaN);
            const pos = Number.isFinite(when) ? interpolatePosition(this.selectedTrack.points || [], when) : null;
            if (pos) { lat = pos.lat; lng = pos.lng; }
        }
        return (lat !== null && lng !== null) ? [lat, lng] : null;
    },

    // Photos are already drawn on the route; clicking one (on the map or in the list)
    // just HIGHLIGHTS it — enlarge + accent-ring the focused marker, reset the rest —
    // and flies the map to it.
    focusPhoto(photo) {
        const L = this._L;
        if (! this._map || ! this._mapReady || ! L) return;
        const pos = this._photoPosition(photo);
        if (! pos) { window.llToast?.(labels.photoNoPosition || 'This photo has no position on the route.'); return; }
        this.focusedPhotoId = photo.id;
        // Restyle the drawn markers (setIcon rebuilds the element → re-apply the thumb).
        for (const [id, entry] of Object.entries(this._photoMarkers || {})) {
            const isF = id === photo.id;
            try { entry.marker.setIcon(this._photoIcon(isF)); entry.marker.setZIndexOffset(isF ? 1000 : 500); } catch (e) { /* ignore */ }
            this._applyThumb(entry.marker, entry.photo);
        }
        // If it wasn't drawn (e.g. list-only edge case), add a focused marker now.
        if (! this._photoMarkers?.[photo.id]) {
            try {
                const marker = L.marker(pos, { icon: this._photoIcon(true), zIndexOffset: 1000 }).addTo(this._map);
                marker.on('click', () => this.focusPhoto(photo));
                (this._photoMarkers ||= {})[photo.id] = { marker, photo };
                this._markers.push(marker);
                this._applyThumb(marker, photo);
            } catch (e) { /* ignore */ }
        }
        this._map.flyTo(pos, Math.max(this._map.getZoom() || 0, 15), { animate: mapAnimation(), duration: 0.6 });
    },

    /* --------------------------------------------------------- Thumbnails */

    async _thumbFor(p, visible) {
        if (! p.thumbRef) return '';
        if (this.thumbs[p.id]) return this.thumbs[p.id];
        if (this._thumbPending[p.id]) return this._thumbPending[p.id];
        const pending = this._thumbPending;
        const job = thumbLane(async () => {
            if (this.state !== 'ready' || this._thumbPending !== pending || visible?.() === false) return '';
            // Photo thumbnails are GALLERY blobs (thumbRef), not explore raw files —
            // fetch from the gallery raw base, not /explore/raw.
            const bytes = await fetchDecryptWorker(config.galleryRawBase, p.thumbRef, p.thumbKey);
            if (this.state !== 'ready' || this._thumbPending !== pending || visible?.() === false) return '';
            const url = URL.createObjectURL(new Blob([bytes], { type: 'image/jpeg' }));
            this.thumbs[p.id] = url;
            return url;
        }).catch(() => '').finally(() => { delete pending[p.id]; });
        pending[p.id] = job;
        return job;
    },
    _revokeThumbs() {
        for (const k in this.thumbs) URL.revokeObjectURL(this.thumbs[k]);
        this.thumbs = {};
        this._thumbPending = {};
    },
});
