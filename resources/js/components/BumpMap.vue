<script>
import api from '../lib/api';

// Configuracion del mapa y carga del script de Google, una sola vez para toda la app.
let configPromise = null;
let scriptPromise = null;

function loadConfig() {
    configPromise ??= api.get('/api/admin/map-config').then((r) => r.data.google_maps_key || null).catch(() => null);
    return configPromise;
}

function loadGoogle(key) {
    if (window.google?.maps) return Promise.resolve(window.google.maps);
    scriptPromise ??= new Promise((resolve, reject) => {
        const s = document.createElement('script');
        s.src = `https://maps.googleapis.com/maps/api/js?key=${encodeURIComponent(key)}&v=weekly&language=es&region=MX`;
        s.async = true;
        s.onload = () => (window.google?.maps ? resolve(window.google.maps) : reject(new Error('sin maps')));
        s.onerror = () => { scriptPromise = null; reject(new Error('no cargo')); };
        document.head.appendChild(s);
    });
    return scriptPromise;
}
</script>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

// Mapa de topes. Con TELPO_GOOGLE_MAPS_KEY usa Google Maps (marcadores, zoom, calles, satelite).
// Sin clave, o si Google no carga, muestra un plano simple y, si hay un tope elegido, el mapa
// incrustado de Google de ese tope. Los topes elegidos (selected) son los unicos que se dibujan; si no
// hay ninguno elegido se dibujan todos.
const props = defineProps({
    points: { type: Array, default: () => [] }, // { id, name, latitude, longitude, active }
    highlight: { type: String, default: '' },
    selected: { type: Array, default: () => [] }, // ids elegidos
});
const emit = defineEmits(['select']);

const el = ref(null);
const mode = ref('loading'); // loading | google | plain
const failed = ref('');
let map = null;
let markers = [];
let info = null;
let alive = true;

const shown = computed(() => {
    const valid = props.points.filter((p) => Number.isFinite(p.latitude) && Number.isFinite(p.longitude));
    if (!props.selected.length) return valid;
    const set = new Set(props.selected);
    return valid.filter((p) => set.has(p.id));
});

function draw() {
    if (!map || !window.google?.maps) return;
    const g = window.google.maps;
    markers.forEach((m) => m.setMap(null));
    markers = [];
    const bounds = new g.LatLngBounds();
    for (const p of shown.value) {
        const isHi = p.id === props.highlight;
        const marker = new g.Marker({
            map,
            position: { lat: p.latitude, lng: p.longitude },
            title: p.name,
            zIndex: isHi ? 10 : 1,
            icon: {
                path: g.SymbolPath.CIRCLE,
                scale: isHi ? 10 : 7,
                fillColor: p.active ? '#1f9d4c' : '#8a8f98',
                fillOpacity: 1,
                strokeColor: isHi ? '#1d4ed8' : '#ffffff',
                strokeWeight: isHi ? 3 : 2,
            },
        });
        marker.addListener('click', () => {
            info ??= new g.InfoWindow();
            const box = document.createElement('div');
            const name = document.createElement('strong');
            name.textContent = p.name;
            const link = document.createElement('a');
            link.href = `https://www.google.com/maps?q=${p.latitude},${p.longitude}`;
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
            link.textContent = 'Abrir en Google Maps';
            link.style.display = 'block';
            box.append(name, link);
            info.setContent(box);
            info.open(map, marker);
            emit('select', p);
        });
        markers.push(marker);
        bounds.extend(marker.getPosition());
    }
    if (!markers.length) return;
    if (markers.length === 1) {
        map.setCenter(bounds.getCenter());
        map.setZoom(17);
    } else {
        map.fitBounds(bounds, 48);
    }
}

onMounted(async () => {
    const key = await loadConfig();
    if (!alive) return;
    if (!key) { mode.value = 'plain'; return; }
    try {
        const g = await loadGoogle(key);
        if (!alive) return;
        mode.value = 'google';
        await nextTick();
        map = new g.Map(el.value, {
            center: { lat: 19.8, lng: -99.1 }, zoom: 11, mapTypeControl: true, streetViewControl: false, fullscreenControl: true,
        });
        draw();
    } catch {
        failed.value = 'No se pudo cargar Google Maps (revisa la clave y la conexión). Se muestra el plano simple.';
        mode.value = 'plain';
    }
});
onBeforeUnmount(() => { alive = false; markers.forEach((m) => m.setMap(null)); markers = []; map = null; });
watch([shown, () => props.highlight], draw);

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

// Mapa incrustado sin clave: solo cuando hay exactamente un tope a la vista.
const embedUrl = computed(() => {
    if (shown.value.length !== 1) return '';
    const p = shown.value[0];
    return `https://maps.google.com/maps?q=${p.latitude},${p.longitude}&z=17&output=embed`;
});
</script>

<template>
    <div class="bump-map">
        <div v-if="mode === 'loading'" class="skeleton" style="height:260px"></div>

        <div v-show="mode === 'google'" ref="el" class="gmap" role="application" :aria-label="`Mapa con ${shown.length} topes`"></div>

        <template v-if="mode === 'plain'">
            <p v-if="failed" class="alert error" role="alert" style="margin:0 0 8px">{{ failed }}</p>
            <iframe v-if="embedUrl" :src="embedUrl" class="gmap" title="Mapa del tope" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>
            <svg v-else :viewBox="`0 0 ${W} ${H}`" class="chart" role="img" :aria-label="`Plano con ${shown.length} topes`" @mouseleave="hover = null">
                <rect x="0.5" y="0.5" :width="W - 1" :height="H - 1" rx="8" class="axis" fill="none" />
                <g v-for="p in projected" :key="p.id">
                    <circle :cx="p.x" :cy="p.y" :r="p.id === highlight ? 8 : 5" :fill="p.active ? 'var(--s1)' : 'var(--text-3)'"
                        :stroke="p.id === highlight ? 'var(--s4)' : 'none'" stroke-width="2" class="bar"
                        @mouseenter="hover = p" @click="emit('select', p)" />
                </g>
                <text v-if="!projected.length" :x="W / 2" :y="H / 2" text-anchor="middle">Aún no hay topes para mostrar</text>
            </svg>
            <p class="faint" style="margin:6px 0 0">
                <template v-if="embedUrl">Mapa de Google del tope elegido. Para ver varios topes juntos agrega <code>TELPO_GOOGLE_MAPS_KEY</code> al .env.</template>
                <template v-else>{{ hover ? `${hover.name} · ${hover.latitude.toFixed(6)}, ${hover.longitude.toFixed(6)}` : 'Plano simple. Elige un tope para verlo en Google Maps; para ver varios juntos agrega TELPO_GOOGLE_MAPS_KEY al .env. El norte queda arriba.' }}</template>
            </p>
        </template>
    </div>
</template>

<style scoped>
.gmap { width: 100%; height: 340px; border: 0; border-radius: 8px; }
</style>
