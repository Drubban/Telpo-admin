<script>
import api from '../lib/api';

// Configuracion del mapa y carga de Mapbox, una sola vez (mismo endpoint que el mapa de topes).
let configPromise = null;
let libPromise = null;

function loadConfig() {
    configPromise ??= api.get('/api/admin/map-config')
        .then((r) => (r.data.mapbox_token ? { token: r.data.mapbox_token, style: r.data.mapbox_style || null } : null))
        .catch(() => null);
    return configPromise;
}
function loadMapbox() {
    libPromise ??= Promise.all([import('mapbox-gl'), import('mapbox-gl/dist/mapbox-gl.css')])
        .then(([m]) => m.default ?? m)
        .catch((e) => { libPromise = null; throw e; });
    return libPromise;
}
</script>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

// Mapa de un recorrido grabado: la traza, los topes que ya existen y los candidatos con su sentido.
// Sin token de Mapbox (o si no carga) se dibuja un plano simple con el norte arriba.
const props = defineProps({
    trace: { type: Array, default: () => [] }, // [lat, lng, km/h, t_ms]
    clusters: { type: Array, default: () => [] }, // { lat, lng, bearing, passes, accepted }
    existing: { type: Array, default: () => [] }, // { latitude, longitude, name }
    selected: { type: Number, default: -1 },
    fitKey: { type: String, default: '' },
});
const emit = defineEmits(['select']);

const el = ref(null);
const mode = ref('loading'); // loading | map | plain
const failed = ref('');
let map = null;
let mapboxgl = null;
let alive = true;
let ready = false;
let fittedFor = null;

const line = () => ({
    type: 'Feature',
    geometry: { type: 'LineString', coordinates: props.trace.map((p) => [p[1], p[0]]) },
    properties: {},
});
const clusterFc = () => ({
    type: 'FeatureCollection',
    features: props.clusters.map((c, i) => ({
        type: 'Feature',
        geometry: { type: 'Point', coordinates: [c.lng, c.lat] },
        properties: { idx: i, bearing: c.bearing ?? 0, hasBearing: c.bearing === null ? 0 : 1, passes: c.passes, accepted: c.accepted ? 1 : 0, sel: i === props.selected ? 1 : 0 },
    })),
});
const existingFc = () => ({
    type: 'FeatureCollection',
    features: props.existing.map((b) => ({
        type: 'Feature',
        geometry: { type: 'Point', coordinates: [b.longitude, b.latitude] },
        properties: { name: b.name ?? '' },
    })),
});

function addLayers() {
    for (const id of ['trace', 'existing', 'clusters']) {
        if (map.getLayer(`${id}-layer`)) map.removeLayer(`${id}-layer`);
        if (map.getSource(id)) map.removeSource(id);
    }
    if (map.getLayer('clusters-arrow')) map.removeLayer('clusters-arrow');
    map.addSource('trace', { type: 'geojson', data: line() });
    map.addSource('existing', { type: 'geojson', data: existingFc() });
    map.addSource('clusters', { type: 'geojson', data: clusterFc() });
    map.addLayer({ id: 'trace-layer', type: 'line', source: 'trace', layout: { 'line-cap': 'round', 'line-join': 'round' }, paint: { 'line-color': '#3b82f6', 'line-width': 4, 'line-opacity': 0.75 } });
    map.addLayer({ id: 'existing-layer', type: 'circle', source: 'existing', paint: { 'circle-radius': 5, 'circle-color': '#94a3b8', 'circle-stroke-color': '#ffffff', 'circle-stroke-width': 1.5 } });
    map.addLayer({
        id: 'clusters-layer', type: 'circle', source: 'clusters',
        paint: {
            'circle-radius': ['case', ['==', ['get', 'sel'], 1], 13, 10],
            'circle-color': ['case', ['==', ['get', 'accepted'], 1], '#22c55e', ['>=', ['get', 'passes'], 2], '#ef4444', '#f97316'],
            'circle-stroke-color': ['case', ['==', ['get', 'sel'], 1], '#111827', '#ffffff'],
            'circle-stroke-width': ['case', ['==', ['get', 'sel'], 1], 3, 2],
        },
    });
    // Flecha con el sentido en que se pasó el tope (rumbo 0 = norte, la flecha apunta a donde iba el vehiculo).
    map.addLayer({
        id: 'clusters-arrow', type: 'symbol', source: 'clusters', filter: ['==', ['get', 'hasBearing'], 1],
        layout: { 'text-field': '▲', 'text-size': 12, 'text-rotate': ['get', 'bearing'], 'text-rotation-alignment': 'map', 'text-allow-overlap': true, 'text-ignore-placement': true },
        paint: { 'text-color': '#ffffff' },
    });
    ready = true;
}

function refresh() {
    if (!ready || !map) return;
    map.getSource('trace')?.setData(line());
    map.getSource('existing')?.setData(existingFc());
    map.getSource('clusters')?.setData(clusterFc());
}

function fit() {
    if (!map || !mapboxgl || !props.trace.length || fittedFor === props.fitKey) return;
    fittedFor = props.fitKey;
    const bounds = new mapboxgl.LngLatBounds();
    for (const p of props.trace) bounds.extend([p[1], p[0]]);
    map.fitBounds(bounds, { padding: 40, maxZoom: 17, duration: 0 });
}

function giveUp(message) {
    failed.value = message;
    mode.value = 'plain';
    ready = false;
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
        mode.value = 'map';
        await nextTick();
        map = new mapboxgl.Map({
            container: el.value, style: cfg.style || 'mapbox://styles/mapbox/streets-v12',
            center: [-99.1, 19.8], zoom: 10, attributionControl: true,
        });
        map.addControl(new mapboxgl.NavigationControl({ showCompass: false }), 'top-right');
        map.addControl(new mapboxgl.FullscreenControl(), 'top-right');
        map.on('style.load', () => { addLayers(); fit(); });
        map.on('click', 'clusters-layer', (e) => {
            const f = e.features?.[0];
            if (f) emit('select', Number(f.properties.idx));
        });
        map.on('mouseenter', 'clusters-layer', () => { map.getCanvas().style.cursor = 'pointer'; });
        map.on('mouseleave', 'clusters-layer', () => { map.getCanvas().style.cursor = ''; });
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
    map?.remove();
    map = null;
});

watch(() => [props.trace, props.clusters, props.existing, props.selected], () => { refresh(); }, { deep: false });
watch(() => props.fitKey, () => { fit(); });
watch(() => props.trace.length, () => { fit(); });

// --- Plano simple ---
const W = 640;
const H = 300;
const PAD = 24;
const plain = computed(() => {
    const pts = [...props.trace.map((p) => ({ lat: p[0], lng: p[1] })), ...props.clusters.map((c) => ({ lat: c.lat, lng: c.lng }))];
    if (!pts.length) return null;
    const lats = pts.map((p) => p.lat);
    const lngs = pts.map((p) => p.lng);
    const minLat = Math.min(...lats), maxLat = Math.max(...lats);
    const minLng = Math.min(...lngs), maxLng = Math.max(...lngs);
    const k = Math.cos((((minLat + maxLat) / 2) * Math.PI) / 180);
    const spanX = Math.max((maxLng - minLng) * k, 1e-5);
    const spanY = Math.max(maxLat - minLat, 1e-5);
    const scale = Math.min((W - PAD * 2) / spanX, (H - PAD * 2) / spanY);
    const offX = (W - spanX * scale) / 2;
    const offY = (H - spanY * scale) / 2;
    const px = (lng) => offX + (lng - minLng) * k * scale;
    const py = (lat) => H - (offY + (lat - minLat) * scale);
    return {
        path: props.trace.map((p, i) => `${i ? 'L' : 'M'}${px(p[1]).toFixed(1)},${py(p[0]).toFixed(1)}`).join(' '),
        clusters: props.clusters.map((c, i) => ({ i, x: px(c.lng), y: py(c.lat), c })),
    };
});
</script>

<template>
    <div class="route-map">
        <div v-if="mode === 'loading'" class="skeleton" style="height:300px"></div>

        <div v-show="mode === 'map'">
            <div ref="el" class="mapbox" role="application" aria-label="Mapa del recorrido grabado"></div>
        </div>

        <template v-if="mode === 'plain'">
            <p v-if="failed" class="alert error" role="alert" style="margin:0 0 8px">{{ failed }}</p>
            <svg :viewBox="`0 0 ${W} ${H}`" class="chart" role="img" aria-label="Plano del recorrido grabado">
                <rect x="0.5" y="0.5" :width="W - 1" :height="H - 1" rx="8" class="axis" fill="none" />
                <path v-if="plain" :d="plain.path" fill="none" stroke="#3b82f6" stroke-width="3" stroke-linejoin="round" opacity="0.75" />
                <g v-if="plain">
                    <circle v-for="p in plain.clusters" :key="p.i" :cx="p.x" :cy="p.y" :r="p.i === selected ? 11 : 8"
                        :fill="p.c.accepted ? '#22c55e' : p.c.passes >= 2 ? '#ef4444' : '#f97316'"
                        :stroke="p.i === selected ? '#111827' : '#ffffff'" stroke-width="2" class="bar" @click="emit('select', p.i)" />
                </g>
                <text v-if="!plain" :x="W / 2" :y="H / 2" text-anchor="middle">Aún no hay puntos para mostrar</text>
            </svg>
            <p class="faint" style="margin:6px 0 0">Plano simple (norte arriba). Para ver el mapa real agrega TELPO_MAPBOX_TOKEN al .env.</p>
        </template>
    </div>
</template>

<style scoped>
.mapbox { width: 100%; height: 420px; border-radius: 8px; overflow: hidden; }
</style>
