<script>
import api from '../lib/api';

// Configuracion del mapa y carga de Mapbox, una sola vez para toda la app.
let configPromise = null;
let libPromise = null;

function loadConfig() {
    configPromise ??= api.get('/api/admin/map-config')
        .then((r) => (r.data.mapbox_token ? { token: r.data.mapbox_token, style: r.data.mapbox_style || null } : null))
        .catch(() => null);
    return configPromise;
}

// mapbox-gl pesa bastante: se descarga solo cuando alguien abre un mapa.
function loadMapbox() {
    libPromise ??= Promise.all([import('mapbox-gl'), import('mapbox-gl/dist/mapbox-gl.css')])
        .then(([m]) => m.default ?? m)
        .catch((e) => { libPromise = null; throw e; });
    return libPromise;
}
</script>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

// Mapa de topes con Mapbox. Sin TELPO_MAPBOX_TOKEN, o si Mapbox no carga, muestra un plano simple.
// Los topes elegidos (selected) son los unicos que se dibujan; si no hay ninguno elegido se dibujan todos.
const props = defineProps({
    points: { type: Array, default: () => [] }, // { id, name, latitude, longitude, active }
    highlight: { type: String, default: '' },
    selected: { type: Array, default: () => [] }, // ids elegidos
});
const emit = defineEmits(['select']);

const SOURCE = 'bumps';
const LAYER = 'bumps-circles';
const SATELLITE = 'mapbox://styles/mapbox/satellite-streets-v12';

const el = ref(null);
const mode = ref('loading'); // loading | map | plain
const failed = ref('');
const satellite = ref(false);
let mapboxgl = null;
let map = null;
let popup = null;
let streets = 'mapbox://styles/mapbox/streets-v12';
let alive = true;
let fitted = false;

const shown = computed(() => {
    const valid = props.points.filter((p) => Number.isFinite(p.latitude) && Number.isFinite(p.longitude));
    if (!props.selected.length) return valid;
    const set = new Set(props.selected);
    return valid.filter((p) => set.has(p.id));
});

function geojson() {
    return {
        type: 'FeatureCollection',
        features: shown.value.map((p) => ({
            type: 'Feature',
            geometry: { type: 'Point', coordinates: [p.longitude, p.latitude] },
            properties: { id: String(p.id), name: p.name ?? '', active: p.active ? 1 : 0, hi: p.id === props.highlight ? 1 : 0 },
        })),
    };
}

// Las capas se vuelven a crear cada vez que cambia el estilo (calles <-> satelite).
function addLayers() {
    if (!map) return;
    if (!map.getSource(SOURCE)) map.addSource(SOURCE, { type: 'geojson', data: geojson() });
    if (!map.getLayer(LAYER)) {
        map.addLayer({
            id: LAYER,
            type: 'circle',
            source: SOURCE,
            paint: {
                'circle-radius': ['case', ['==', ['get', 'hi'], 1], 10, 7],
                'circle-color': ['case', ['==', ['get', 'active'], 1], '#1f9d4c', '#8a8f98'],
                'circle-stroke-width': ['case', ['==', ['get', 'hi'], 1], 3, 2],
                'circle-stroke-color': ['case', ['==', ['get', 'hi'], 1], '#1d4ed8', '#ffffff'],
            },
        });
    }
}

function fit() {
    if (!map || !mapboxgl) return;
    const pts = shown.value;
    if (!pts.length) return;
    if (pts.length === 1) {
        map.easeTo({ center: [pts[0].longitude, pts[0].latitude], zoom: 16.5 });
        return;
    }
    const bounds = new mapboxgl.LngLatBounds();
    pts.forEach((p) => bounds.extend([p.longitude, p.latitude]));
    map.fitBounds(bounds, { padding: 48, maxZoom: 17, duration: 400 });
}

function refresh() {
    map?.getSource(SOURCE)?.setData(geojson());
}

function showPopup(feature, lngLat) {
    const p = props.points.find((x) => String(x.id) === feature.properties.id);
    // El contenido se arma con nodos de texto: el nombre de un tope nunca se interpreta como HTML.
    const box = document.createElement('div');
    const name = document.createElement('strong');
    name.textContent = feature.properties.name;
    const coords = document.createElement('div');
    coords.textContent = `${lngLat.lat.toFixed(6)}, ${lngLat.lng.toFixed(6)}`;
    const link = document.createElement('a');
    link.href = `https://www.google.com/maps?q=${lngLat.lat},${lngLat.lng}`;
    link.target = '_blank';
    link.rel = 'noopener noreferrer';
    link.textContent = 'Abrir en Google Maps';
    link.style.display = 'block';
    box.append(name, coords, link);
    popup?.remove();
    popup = new mapboxgl.Popup({ offset: 12, maxWidth: '260px' }).setLngLat(lngLat).setDOMContent(box).addTo(map);
    if (p) emit('select', p);
}

function toggleBase() {
    satellite.value = !satellite.value;
    map?.setStyle(satellite.value ? SATELLITE : streets);
}

function giveUp(message) {
    failed.value = message;
    mode.value = 'plain';
    popup?.remove();
    map?.remove();
    map = null;
}

onMounted(async () => {
    const cfg = await loadConfig();
    if (!alive) return;
    if (!cfg) { mode.value = 'plain'; return; }
    try {
        mapboxgl = await loadMapbox();
        if (!alive) return;
        mapboxgl.accessToken = cfg.token;
        if (cfg.style) streets = cfg.style;
        mode.value = 'map';
        await nextTick();
        map = new mapboxgl.Map({ container: el.value, style: streets, center: [-99.1, 19.8], zoom: 10, attributionControl: true });
        map.addControl(new mapboxgl.NavigationControl({ showCompass: false }), 'top-right');
        map.addControl(new mapboxgl.FullscreenControl(), 'top-right');
        map.on('style.load', () => {
            addLayers();
            if (!fitted) { fitted = true; fit(); }
        });
        map.on('click', LAYER, (e) => {
            const f = e.features?.[0];
            if (f) showPopup(f, e.lngLat);
        });
        map.on('mouseenter', LAYER, () => { map.getCanvas().style.cursor = 'pointer'; });
        map.on('mouseleave', LAYER, () => { map.getCanvas().style.cursor = ''; });
        map.on('error', (e) => {
            const status = e?.error?.status;
            if (status === 401 || status === 403) giveUp('Mapbox rechazó el token (revisa TELPO_MAPBOX_TOKEN y su restricción por URL). Se muestra el plano simple.');
        });
    } catch {
        giveUp('No se pudo cargar Mapbox (revisa la conexión y el token). Se muestra el plano simple.');
    }
});

onBeforeUnmount(() => {
    alive = false;
    popup?.remove();
    map?.remove();
    map = null;
});

// Al cambiar lo que se muestra, se actualizan los puntos; si cambia la seleccion, tambien se reencuadra.
watch(shown, () => { refresh(); fit(); });
watch(() => props.highlight, refresh);

// --- Plano simple (sin mapa de fondo) ---
const W = 640;
const H = 260;
const PAD = 24;
const hover = ref(null);

const projected = computed(() => {
    const pts = shown.value;
    if (!pts.length) return [];
    const lats = pts.map((p) => p.latitude);
    const lngs = pts.map((p) => p.longitude);
    const minLat = Math.min(...lats), maxLat = Math.max(...lats);
    const minLng = Math.min(...lngs), maxLng = Math.max(...lngs);
    // Corrige que un grado de longitud mide menos que uno de latitud.
    const k = Math.cos((((minLat + maxLat) / 2) * Math.PI) / 180);
    const spanX = Math.max((maxLng - minLng) * k, 1e-5);
    const spanY = Math.max(maxLat - minLat, 1e-5);
    const scale = Math.min((W - PAD * 2) / spanX, (H - PAD * 2) / spanY);
    const offX = (W - spanX * scale) / 2;
    const offY = (H - spanY * scale) / 2;
    return pts.map((p) => ({
        ...p,
        x: offX + (p.longitude - minLng) * k * scale,
        y: H - (offY + (p.latitude - minLat) * scale),
    }));
});
</script>

<template>
    <div class="bump-map">
        <div v-if="mode === 'loading'" class="skeleton" style="height:260px"></div>

        <div v-show="mode === 'map'" class="map-wrap">
            <div ref="el" class="mapbox" role="application" :aria-label="`Mapa con ${shown.length} topes`"></div>
            <button type="button" class="btn sm map-style" @click="toggleBase">{{ satellite ? 'Calles' : 'Satélite' }}</button>
        </div>

        <template v-if="mode === 'plain'">
            <p v-if="failed" class="alert error" role="alert" style="margin:0 0 8px">{{ failed }}</p>
            <svg :viewBox="`0 0 ${W} ${H}`" class="chart" role="img" :aria-label="`Plano con ${shown.length} topes`" @mouseleave="hover = null">
                <rect x="0.5" y="0.5" :width="W - 1" :height="H - 1" rx="8" class="axis" fill="none" />
                <g v-for="p in projected" :key="p.id">
                    <circle :cx="p.x" :cy="p.y" :r="p.id === highlight ? 8 : 5" :fill="p.active ? 'var(--s1)' : 'var(--text-3)'"
                        :stroke="p.id === highlight ? 'var(--s4)' : 'none'" stroke-width="2" class="bar"
                        @mouseenter="hover = p" @click="emit('select', p)" />
                </g>
                <text v-if="!projected.length" :x="W / 2" :y="H / 2" text-anchor="middle">Aún no hay topes para mostrar</text>
            </svg>
            <p class="faint" style="margin:6px 0 0">
                {{ hover ? `${hover.name} · ${hover.latitude.toFixed(6)}, ${hover.longitude.toFixed(6)}` : 'Plano simple. Para ver el mapa real agrega TELPO_MAPBOX_TOKEN al .env. El norte queda arriba.' }}
            </p>
        </template>
    </div>
</template>

<style scoped>
.map-wrap { position: relative; }
.mapbox { width: 100%; height: 340px; border-radius: 8px; overflow: hidden; }
.map-style { position: absolute; top: 10px; left: 10px; z-index: 1; }
</style>
