<script>
import api from '../lib/api';

// Configuracion del mapa y carga de Mapbox, una sola vez (mismo endpoint que los otros mapas).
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
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { errorMessage } from '../lib/api';

// Ubicacion en vivo: mientras esta pagina esta abierta y hay unidades elegidas, pregunta cada 5 s.
// Al cerrarla (o pulsar Detener) deja de preguntar y las Telpo dejan de mandar su posicion.
const POLL_MS = 5000;
const MAX_UNITS = 25;
const COLORS = ['#2563eb', '#dc2626', '#16a34a', '#d97706', '#7c3aed', '#0891b2', '#db2777', '#4d7c0f'];

const devices = ref([]);
const search = ref('');
const chosen = ref([]); // ids (hash) de las unidades que se estan siguiendo
const rows = ref({}); // id -> ultima respuesta del servidor
const loading = ref(true);
const error = ref('');
const running = ref(false);
const lastPollAt = ref(null);
const mode = ref('loading'); // loading | map | plain
const failed = ref('');
const el = ref(null);

let map = null;
let mapboxgl = null;
let alive = true;
let timer = null;
let inFlight = false;
let fittedFor = '';
const markers = new Map(); // id -> mapboxgl.Marker

const colorOf = (id) => COLORS[Math.max(0, chosen.value.indexOf(id)) % COLORS.length];
const unitName = (d) => (d.unit_number ? `Unidad ${d.unit_number}` : (d.label || 'Sin número'));

const filtered = computed(() => {
    const q = search.value.trim().toLowerCase();
    if (!q) return devices.value;
    return devices.value.filter((d) => String(d.unit_number ?? '').toLowerCase().includes(q) || String(d.label ?? '').toLowerCase().includes(q));
});
const chosenDevices = computed(() => chosen.value.map((id) => devices.value.find((d) => d.id === id)).filter(Boolean));

function toggle(id) {
    const i = chosen.value.indexOf(id);
    if (i >= 0) { chosen.value.splice(i, 1); delete rows.value[id]; removeMarker(id); } else {
        if (chosen.value.length >= MAX_UNITS) { error.value = `Máximo ${MAX_UNITS} unidades a la vez.`; return; }
        chosen.value.push(id);
    }
    error.value = '';
    if (!chosen.value.length) stop(); else if (!running.value) start(); else poll();
}

function ageText(s) {
    if (s === null || s === undefined) return '—';
    if (s < 60) return `hace ${s} s`;
    if (s < 3600) return `hace ${Math.floor(s / 60)} min`;
    return `hace ${Math.floor(s / 3600)} h`;
}
const REASONS = {
    no_fix: 'La unidad no logra ubicarse (sin GPS ni red).',
    no_permission: 'La app no tiene permiso de ubicación.',
    location_off: 'La ubicación del equipo está apagada.',
};
function statusOf(id) {
    const r = rows.value[id];
    if (!r || !r.responded) return { kind: 'wait', text: running.value ? 'Esperando respuesta de la unidad (puede tardar hasta 2 min la primera vez)…' : '' };
    if (r.status !== 'ok' && r.latitude === null) return { kind: 'bad', text: REASONS[r.status] ?? 'Sin posición.' };
    if (r.status !== 'ok') return { kind: 'warn', text: `${REASONS[r.status] ?? 'Sin posición nueva.'} Se muestra la última.` };
    const provider = r.provider === 'gps' ? 'GPS' : (r.provider === 'net' ? 'Red (aprox.)' : 'Última conocida');
    const acc = r.accuracy_m !== null ? ` · ±${r.accuracy_m} m` : '';
    const speed = r.speed_kmh !== null ? ` · ${r.speed_kmh} km/h` : '';
    return { kind: r.provider === 'gps' ? 'ok' : 'warn', text: `${provider}${acc}${speed} · lectura ${ageText(r.fix_age_s)}` };
}

async function loadDevices() {
    try {
        const { data } = await api.get('/api/admin/control/devices');
        devices.value = data.data;
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
}

async function poll() {
    if (!chosen.value.length || inFlight || !alive) return;
    inFlight = true;
    try {
        const { data } = await api.post('/api/admin/live/poll', { device_ids: chosen.value });
        const next = {};
        for (const r of data.data) next[r.id] = r;
        rows.value = next;
        lastPollAt.value = new Date();
        error.value = '';
        drawMarkers();
        fitOnce();
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        inFlight = false;
    }
}

function start() {
    if (running.value) return;
    running.value = true;
    poll();
    timer = setInterval(poll, POLL_MS);
}

async function stop(notify = true) {
    if (timer) { clearInterval(timer); timer = null; }
    const was = running.value;
    running.value = false;
    if (was && notify) {
        // Cancela las ordenes de inmediato; si falla, caducan solas en unos minutos.
        try { await api.post('/api/admin/live/stop', { device_ids: chosen.value }); } catch { /* caducan solas */ }
    }
}

function stopAll() {
    stop();
    chosen.value = [];
    rows.value = {};
    for (const id of [...markers.keys()]) removeMarker(id);
}

// --- Mapa ---

function removeMarker(id) {
    markers.get(id)?.remove();
    markers.delete(id);
}

function markerElement(id, label) {
    const node = document.createElement('div');
    node.className = 'live-pin';
    node.style.setProperty('--pin', colorOf(id));
    node.innerHTML = '<span class="live-pin-dot"></span><span class="live-pin-label"></span>';
    node.querySelector('.live-pin-label').textContent = label;
    return node;
}

function drawMarkers() {
    if (!map || !mapboxgl) return;
    for (const id of chosen.value) {
        const r = rows.value[id];
        if (!r || r.latitude === null || r.longitude === null) { removeMarker(id); continue; }
        const lngLat = [r.longitude, r.latitude];
        let marker = markers.get(id);
        if (!marker) {
            marker = new mapboxgl.Marker({ element: markerElement(id, r.unit_number ? String(r.unit_number) : (r.label || '?')), anchor: 'bottom' })
                .setLngLat(lngLat).addTo(map);
            markers.set(id, marker);
        } else {
            marker.setLngLat(lngLat);
        }
        marker.getElement().classList.toggle('approx', r.provider !== 'gps');
    }
}

// Encuadra a todas las unidades la primera vez que hay posiciones (y cuando cambia la seleccion).
function fitOnce() {
    if (!map || !mapboxgl) return;
    const key = [...chosen.value].sort().join(',');
    if (fittedFor === key) return;
    const pts = chosen.value.map((id) => rows.value[id]).filter((r) => r && r.latitude !== null);
    if (!pts.length) return;
    fittedFor = key;
    const bounds = new mapboxgl.LngLatBounds();
    for (const r of pts) bounds.extend([r.longitude, r.latitude]);
    map.fitBounds(bounds, { padding: 70, maxZoom: 17, duration: 600 });
}

function focus(id) {
    const r = rows.value[id];
    if (!r || r.latitude === null || !map) return;
    map.flyTo({ center: [r.longitude, r.latitude], zoom: Math.max(map.getZoom(), 16), duration: 600 });
}

function giveUp(message) {
    failed.value = message;
    mode.value = 'plain';
    for (const id of [...markers.keys()]) removeMarker(id);
    map?.remove();
    map = null;
}

// Plano simple sin Mapbox: puntos sobre un cuadro que se ajusta a las unidades elegidas.
const plainPoints = computed(() => {
    const pts = chosen.value.map((id) => ({ id, r: rows.value[id] })).filter((p) => p.r && p.r.latitude !== null);
    if (!pts.length) return [];
    const lats = pts.map((p) => p.r.latitude), lngs = pts.map((p) => p.r.longitude);
    const minLat = Math.min(...lats), maxLat = Math.max(...lats), minLng = Math.min(...lngs), maxLng = Math.max(...lngs);
    const spanLat = Math.max(maxLat - minLat, 0.002), spanLng = Math.max(maxLng - minLng, 0.002);
    return pts.map((p) => ({
        id: p.id, name: p.r.unit_number ?? p.r.label ?? '?',
        x: 8 + ((p.r.longitude - minLng) / spanLng) * 84,
        y: 92 - ((p.r.latitude - minLat) / spanLat) * 84,
    }));
});

onMounted(async () => {
    loadDevices();
    const cfg = await loadConfig();
    if (!alive) return;
    if (!cfg) { mode.value = 'plain'; return; }
    try {
        mapboxgl = await loadMapbox();
        if (!alive) return;
        mapboxgl.accessToken = cfg.token;
        mode.value = 'map';
        await nextTick();
        map = new mapboxgl.Map({ container: el.value, style: cfg.style || 'mapbox://styles/mapbox/streets-v12', center: [-99.1, 19.8], zoom: 10 });
        map.addControl(new mapboxgl.NavigationControl({ showCompass: false }), 'top-right');
        map.addControl(new mapboxgl.FullscreenControl(), 'top-right');
        map.on('load', () => { drawMarkers(); fitOnce(); });
        map.on('error', (e) => {
            const status = e?.error?.status;
            if (status === 401 || status === 403) giveUp('Mapbox rechazó el token (revisa TELPO_MAPBOX_TOKEN y su restricción por URL). Se muestra el plano simple.');
        });
    } catch {
        giveUp('No se pudo cargar Mapbox (revisa la conexión y el token). Se muestra el plano simple.');
    }
});

// Si se cierra la pestaña o se cambia de pagina, se cancelan las ordenes (fetch keepalive); si no llega, caducan solas.
function onPageHide() {
    if (!running.value) return;
    try {
        const token = document.querySelector('meta[name="csrf-token"]')?.content;
        fetch('/api/admin/live/stop', {
            method: 'POST', keepalive: true, credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...(token ? { 'X-CSRF-TOKEN': token } : {}) },
            body: JSON.stringify({ device_ids: chosen.value }),
        });
    } catch { /* caducan solas */ }
}
window.addEventListener('pagehide', onPageHide);

onBeforeUnmount(() => {
    alive = false;
    window.removeEventListener('pagehide', onPageHide);
    stop();
    for (const id of [...markers.keys()]) removeMarker(id);
    map?.remove();
    map = null;
});

</script>

<template>
    <div class="page-head">
        <div>
            <h1>Ubicación en vivo</h1>
            <p class="sub">Elige una o varias unidades y mira dónde están. Se consulta cada 5 segundos solo mientras esta página está abierta con unidades elegidas; si la cierras o pulsas Detener, nadie consulta nada.</p>
        </div>
        <button v-if="running || chosen.length" type="button" class="btn" @click="stopAll">Detener</button>
    </div>

    <div v-if="error" class="alert error" role="alert">{{ error }}</div>
    <div v-if="failed" class="alert error" role="alert">{{ failed }}</div>

    <p v-if="loading" class="faint">Cargando…</p>
    <div v-else class="live-layout">
        <div class="card live-list">
            <div class="field"><label for="ls" class="sr-only">Buscar</label><input id="ls" type="search" v-model="search" placeholder="Buscar unidad" /></div>
            <p v-if="!filtered.length" class="empty">Sin unidades.</p>
            <label v-for="d in filtered" :key="d.id" class="live-item">
                <input type="checkbox" :checked="chosen.includes(d.id)" @change="toggle(d.id)" />
                <span class="live-swatch" :style="{ background: chosen.includes(d.id) ? colorOf(d.id) : 'transparent' }"></span>
                <span><strong>{{ unitName(d) }}</strong>
                    <span class="faint" style="display:block">{{ d.online ? 'En línea' : 'Sin señal reciente' }}</span></span>
            </label>
        </div>

        <div>
            <div class="card live-map-card">
                <div v-if="mode === 'map' || mode === 'loading'" ref="el" class="live-map"></div>
                <div v-else class="live-plain">
                    <p v-if="!plainPoints.length" class="faint" style="padding:16px">Elige una unidad para ver su punto.</p>
                    <span v-for="p in plainPoints" :key="p.id" class="live-plain-dot" :style="{ left: p.x + '%', top: p.y + '%', background: colorOf(p.id) }" :title="String(p.name)">{{ p.name }}</span>
                </div>
            </div>

            <p class="faint" style="margin:8px 0">
                <template v-if="running">Consultando cada 5 s · última respuesta del servidor {{ lastPollAt ? lastPollAt.toLocaleTimeString() : '—' }}</template>
                <template v-else>Sin consultas. Elige una unidad para empezar.</template>
            </p>

            <div v-for="d in chosenDevices" :key="d.id" class="card live-row" :class="statusOf(d.id).kind" @click="focus(d.id)">
                <span class="live-swatch" :style="{ background: colorOf(d.id) }"></span>
                <strong>{{ unitName(d) }}</strong>
                <span class="live-status">{{ statusOf(d.id).text }}</span>
            </div>
        </div>
    </div>
</template>

<style scoped>
.live-layout { display: grid; grid-template-columns: 260px 1fr; gap: 16px; align-items: start; }
@media (max-width: 800px) { .live-layout { grid-template-columns: 1fr; } }
.live-list { max-height: 70vh; overflow: auto; }
.live-item { display: flex; align-items: center; gap: 8px; padding: 6px 4px; cursor: pointer; }
.live-swatch { width: 10px; height: 10px; border-radius: 50%; flex: none; border: 1px solid rgba(0,0,0,.15); }
.live-map-card { padding: 0; overflow: hidden; }
.live-map { height: 62vh; min-height: 360px; }
.live-plain { position: relative; height: 62vh; min-height: 360px; background: repeating-linear-gradient(0deg, #f1f5f9, #f1f5f9 39px, #e2e8f0 40px), repeating-linear-gradient(90deg, transparent, transparent 39px, #e2e8f0 40px); }
.live-plain-dot { position: absolute; transform: translate(-50%, -50%); color: #fff; font-size: 12px; font-weight: 600; padding: 3px 7px; border-radius: 999px; }
.live-row { display: flex; align-items: center; gap: 10px; margin-top: 8px; padding: 10px 14px; cursor: pointer; }
.live-status { color: var(--text-faint, #64748b); font-size: 13px; }
.live-row.bad .live-status { color: #dc2626; }
.live-row.warn .live-status { color: #b45309; }
</style>

<style>
/* Los marcadores los crea Mapbox fuera del componente, por eso este bloque no es scoped. */
.live-pin { display: flex; flex-direction: column; align-items: center; pointer-events: none; }
.live-pin-label { background: var(--pin, #2563eb); color: #fff; font-size: 12px; font-weight: 700; padding: 2px 7px; border-radius: 999px; box-shadow: 0 1px 4px rgba(0,0,0,.35); }
.live-pin-dot { order: 2; width: 12px; height: 12px; margin-top: 3px; border-radius: 50%; background: var(--pin, #2563eb); border: 2px solid #fff; box-shadow: 0 0 0 2px rgba(0,0,0,.25); }
.live-pin.approx .live-pin-dot { background: #fff; border-color: var(--pin, #2563eb); }
</style>
