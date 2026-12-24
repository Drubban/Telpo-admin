<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue';
import api, { errorMessage } from '../lib/api';
import { timeAgo } from '../lib/format';
import StatusBadge from '../components/StatusBadge.vue';
import RouteMap from '../components/RouteMap.vue';

// --- Lista de recorridos ---
const recordings = ref([]);
const devices = ref([]);
const loading = ref(true);
const error = ref('');
const notice = ref('');

const hasActive = computed(() => recordings.value.some((r) => r.status === 'active'));

async function loadList() {
    const { data } = await api.get('/api/admin/bump-recordings');
    recordings.value = data.data;
    devices.value = data.devices;
}

// --- Iniciar una grabacion ---
const form = ref({ device_id: '', minutes: 180, name: '' });
const starting = ref(false);
async function start() {
    error.value = '';
    notice.value = '';
    if (!form.value.device_id) { error.value = 'Elige la unidad que va a grabar.'; return; }
    starting.value = true;
    try {
        const { data } = await api.post('/api/admin/bump-recordings', {
            device_id: form.value.device_id,
            minutes: Number(form.value.minutes),
            name: form.value.name.trim() || undefined,
        });
        notice.value = 'Grabación pedida. La unidad empieza en máximo 2 minutos (cuando reciba su siguiente pulso).';
        form.value.name = '';
        await loadList();
        await open(data.data.id);
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        starting.value = false;
    }
}
async function stop(r) {
    try {
        await api.post(`/api/admin/bump-recordings/${r.id}/stop`);
        notice.value = 'Grabación detenida. La unidad deja de grabar en máximo 2 minutos y manda lo que le falte.';
        await loadList();
        if (current.value?.id === r.id) await loadDetail();
    } catch (e) { error.value = errorMessage(e); }
}
async function remove(r) {
    if (!window.confirm('¿Borrar este recorrido con su traza y sus golpes? Los topes ya guardados no se borran.')) return;
    try {
        await api.delete(`/api/admin/bump-recordings/${r.id}`);
        if (current.value?.id === r.id) current.value = null;
        await loadList();
    } catch (e) { error.value = errorMessage(e); }
}

// --- Detalle ---
const current = ref(null);
const trace = ref([]);
const hits = ref([]);
const clusters = ref([]);
const existing = ref([]);
const minP2p = ref(4);
const selectedIdx = ref(-1);
const detailLoading = ref(false);

async function open(id) {
    current.value = recordings.value.find((r) => r.id === id) ?? { id };
    selectedIdx.value = -1;
    detailLoading.value = true;
    try {
        await Promise.all([loadDetail(), loadExisting()]);
    } finally {
        detailLoading.value = false;
    }
}
async function loadDetail() {
    if (!current.value) return;
    const id = current.value.id;
    try {
        const { data } = await api.get(`/api/admin/bump-recordings/${id}`, { params: { min_p2p: minP2p.value } });
        if (current.value?.id !== id) return; // el usuario abrio otro mientras tanto
        current.value = data.data;
        trace.value = data.points;
        hits.value = data.hits;
        clusters.value = data.clusters;
        if (selectedIdx.value >= clusters.value.length) selectedIdx.value = -1;
    } catch (e) { error.value = errorMessage(e); }
}
async function loadExisting() {
    try {
        const { data } = await api.get('/api/admin/speed-bumps/map');
        existing.value = data.data;
    } catch { existing.value = []; }
}
let sliderTimer = null;
function onSlider() {
    clearTimeout(sliderTimer);
    sliderTimer = setTimeout(loadDetail, 300);
}

// Mientras algo graba, se actualiza solo cada 10 s.
let timer = null;
async function tick() {
    try {
        await loadList();
        if (current.value && recordings.value.find((r) => r.id === current.value.id)?.status === 'active') await loadDetail();
    } catch { /* un fallo de red no detiene la vigilancia */ }
    timer = setTimeout(tick, hasActive.value ? 10000 : 30000);
}
onMounted(async () => {
    try { await loadList(); } catch (e) { error.value = errorMessage(e); } finally { loading.value = false; }
    timer = setTimeout(tick, 10000);
});
onBeforeUnmount(() => { clearTimeout(timer); clearTimeout(sliderTimer); });

// --- Candidatos ---
const COMPASS = ['N', 'NE', 'E', 'SE', 'S', 'SO', 'O', 'NO'];
function direction(b) {
    if (b === null || b === undefined) return 'Sin rumbo';
    return `${COMPASS[Math.round(b / 45) % 8]} (${b}°)`;
}
const selected = computed(() => (selectedIdx.value >= 0 ? clusters.value[selectedIdx.value] : null));
const form2 = ref({ name: '', both: false });
const saving = ref(false);
const similar = ref('');

function pick(i) {
    selectedIdx.value = i;
    similar.value = '';
    form2.value = { name: '', both: false };
}
async function accept(force = false) {
    const c = selected.value;
    if (!c) return;
    if (!form2.value.name.trim()) { error.value = 'Ponle un nombre al tope.'; return; }
    saving.value = true;
    error.value = '';
    similar.value = '';
    try {
        await api.post(`/api/admin/bump-recordings/${current.value.id}/accept`, {
            name: form2.value.name.trim(),
            hit_ids: c.hit_ids,
            both_directions: form2.value.both,
            force,
        });
        notice.value = `Tope «${form2.value.name.trim()}» guardado. Llega a todas las unidades en su siguiente sincronización.`;
        selectedIdx.value = -1;
        await loadDetail();
        await loadExisting();
    } catch (e) {
        if (e?.response?.status === 409) similar.value = e.response.data.message;
        else error.value = errorMessage(e);
    } finally {
        saving.value = false;
    }
}
async function discard() {
    const c = selected.value;
    if (!c || !window.confirm('¿Descartar este candidato como falso? Ya no se vuelve a proponer.')) return;
    try {
        await api.post(`/api/admin/bump-recordings/${current.value.id}/discard`, { hit_ids: c.hit_ids });
        selectedIdx.value = -1;
        await loadDetail();
    } catch (e) { error.value = errorMessage(e); }
}

// --- Diagnostico de la unidad (por que si o por que no salen golpes) ---
const diagInfo = computed(() => {
    const d = current.value?.diag;
    if (!d) return null;
    const nums = [
        `lecturas del sensor: ${d.samples ?? 0} (${d.hz ?? 0} por segundo)`,
        `vertical máx.: ${d.max_v ?? 0} m/s²`,
        `golpes detectados: ${d.detected ?? 0}`,
        `guardados: ${d.saved ?? 0}`,
        `descartados sin GPS reciente: ${d.no_fix ?? 0}`,
        `descartados por velocidad (fuera de 5 a 70 km/h): ${d.speed_out ?? 0}`,
    ];
    if (d.last_kmh !== undefined && d.last_kmh !== null) nums.push(`última velocidad con golpe: ${d.last_kmh} km/h`);
    let kind = 'ok';
    let text = `Funciona: detectó ${d.detected} golpe(s) y guardó ${d.saved}.`;
    if (d.manual > 0) nums.push(`marcados a mano: ${d.manual}`);
    if (d.sensor === false && (d.manual ?? 0) > 0) {
        text = `Esta unidad no tiene acelerómetro; los topes se marcan a mano con el botón. Lleva ${d.manual} marcado(s).`;
    } else if (d.sensor === false) {
        kind = 'warn';
        text = 'Esta unidad no tiene acelerómetro: no detecta golpes sola. Marca los topes con el botón TOPE que aparece en su pantalla (o usa otra unidad).';
    } else if (!(d.samples > 0) || (d.hz ?? 0) < 5) {
        kind = 'bad';
        text = 'El acelerómetro casi no entrega lecturas. Puede que el sistema lo limite con la pantalla apagada o que el sensor no funcione.';
    } else if ((d.detected ?? 0) === 0 && (d.max_v ?? 0) < 1.5) {
        kind = 'warn';
        text = `El sensor lee, pero casi no siente movimiento vertical (máximo ${d.max_v} m/s²). Si la unidad pasó por topes, el golpe no llega a la Telpo (montaje muy amortiguado) o el umbral de la app es muy alto.`;
    } else if ((d.detected ?? 0) === 0) {
        kind = 'warn';
        text = `El sensor siente movimiento (máximo ${d.max_v} m/s²) pero nada tiene forma de golpe de tope (pico hacia arriba y hacia abajo en menos de un segundo).`;
    } else if ((d.saved ?? 0) === 0) {
        kind = 'warn';
        text = `Detectó ${d.detected} golpe(s) pero no guardó ninguno: mira los descartes por GPS y por velocidad.`;
    }
    return { kind, text, nums };
});

// --- Grafica de golpes ---
const CW = 720;
const CH = 180;
const CP = { l: 38, r: 12, t: 12, b: 24 };
const chart = computed(() => {
    const hs = hits.value;
    if (!hs.length) return null;
    const t0 = Math.min(...hs.map((h) => h.t_ms), trace.value[0]?.[3] ?? Infinity);
    const t1 = Math.max(...hs.map((h) => h.t_ms), trace.value[trace.value.length - 1]?.[3] ?? -Infinity);
    const span = Math.max(t1 - t0, 1);
    const yMax = Math.max(10, ...hs.map((h) => h.p2p)) * 1.1;
    const x = (t) => CP.l + ((t - t0) / span) * (CW - CP.l - CP.r);
    const y = (v) => CH - CP.b - (v / yMax) * (CH - CP.t - CP.b);
    return {
        bars: hs.map((h) => ({ h, x: x(h.t_ms), y: y(h.p2p) })),
        base: CH - CP.b,
        thresholdY: y(minP2p.value),
        ticks: [0, yMax / 2, yMax].map((v) => ({ v: Math.round(v), y: y(v) })),
        t0, t1,
    };
});
function clock(ms) {
    return new Date(ms).toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit', timeZone: 'America/Mexico_City' });
}
const statusKind = { accepted: 'var(--s1)', discarded: 'var(--text-3)', new: '#f59e0b' };
</script>

<template>
    <div class="page-head">
        <div>
            <h1>Grabar recorridos</h1>
            <p class="sub">Una unidad recorre la ruta, siente los golpes con el acelerómetro y manda su posición, rumbo y velocidad. Aquí revisas los candidatos y los conviertes en topes de un sentido.</p>
        </div>
    </div>

    <div v-if="error" class="alert error" role="alert">{{ error }}</div>
    <div v-if="notice" class="alert" role="status">{{ notice }}</div>

    <!-- 1. Iniciar -->
    <div class="card" style="margin-bottom:16px">
        <h2 style="margin:0 0 8px;font-size:16px">1. Iniciar una grabación</h2>
        <p class="sub" style="margin-top:0">Usa una unidad que lleve la Telpo fija en el vehículo, con GPS y datos. Recorre la ruta en un sentido y luego en el otro (mejor dos veces cada uno). Mientras graba, el GPS se pide cada segundo y se mandan unos cientos de KB por hora.</p>
        <div class="filters">
            <div class="field"><label for="dev">Unidad</label>
                <select id="dev" v-model="form.device_id">
                    <option value="">Elige…</option>
                    <option v-for="d in devices" :key="d.id" :value="d.id">{{ d.unit_number || d.label || 'Sin número' }}{{ d.online ? ' · en línea' : '' }}</option>
                </select></div>
            <div class="field"><label for="min">Duración máxima</label>
                <select id="min" v-model="form.minutes">
                    <option :value="60">1 hora</option><option :value="120">2 horas</option><option :value="180">3 horas</option>
                    <option :value="240">4 horas</option><option :value="480">8 horas</option>
                </select></div>
            <div class="field"><label for="nm">Nombre (opcional)</label><input id="nm" type="text" maxlength="80" v-model="form.name" placeholder="ej. Ruta 12 ida y vuelta" /></div>
            <div class="field"><label>&nbsp;</label><button class="btn" :disabled="starting" @click="start">{{ starting ? 'Pidiendo…' : 'Iniciar grabación' }}</button></div>
        </div>
    </div>

    <!-- 2. Lista -->
    <div class="card" style="margin-bottom:16px">
        <h2 style="margin:0 0 8px;font-size:16px">2. Recorridos</h2>
        <p v-if="loading" class="faint">Cargando…</p>
        <p v-else-if="!recordings.length" class="empty">Todavía no hay recorridos grabados.</p>
        <div class="table-wrap" v-else>
            <table>
                <thead><tr><th>Unidad</th><th>Nombre</th><th>Estado</th><th>Inicio</th><th>Puntos</th><th>Golpes</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="r in recordings" :key="r.id" class="clickable" @click="open(r.id)">
                        <td><strong>{{ r.unit_number || r.device_label || '—' }}</strong></td>
                        <td>{{ r.name || '—' }}</td>
                        <td><StatusBadge :kind="r.status === 'active' ? 'warn' : 'neutral'" :text="r.status === 'active' ? 'Grabando' : 'Terminada'" /></td>
                        <td>{{ timeAgo(r.started_at) }}</td>
                        <td>{{ r.points_count }}</td>
                        <td>{{ r.hits_count }}</td>
                        <td style="white-space:nowrap">
                            <button class="btn sm" v-if="r.status === 'active'" @click.stop="stop(r)">Detener</button>
                            <button class="btn sm" @click.stop="remove(r)">Borrar</button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <!-- 3. Detalle -->
    <div class="card" v-if="current && current.started_at">
        <h2 style="margin:0 0 8px;font-size:16px">3. Revisar: unidad {{ current.unit_number || '—' }}{{ current.name ? ' · ' + current.name : '' }}</h2>
        <p v-if="current.status === 'active'" class="faint" style="margin-top:0">Grabando ahora; se actualiza solo cada 10 segundos. Los datos llegan por lotes cada ~30 s.</p>

        <div v-if="diagInfo" class="alert" :class="diagInfo.kind === 'bad' ? 'error' : ''" role="status" style="margin-bottom:8px">
            <StatusBadge :kind="diagInfo.kind" :text="diagInfo.kind === 'ok' ? 'Sensor bien' : diagInfo.kind === 'warn' ? 'Revisar' : 'Problema'" />
            {{ diagInfo.text }}
            <div class="faint" style="font-size:12px;margin-top:4px">{{ diagInfo.nums.join(' · ') }}<span v-if="current.diag_at"> · {{ timeAgo(current.diag_at) }}</span></div>
        </div>
        <p v-else-if="current.status === 'active'" class="faint" style="margin:0 0 8px">Aún no llega el diagnóstico de la unidad (llega cada ~30 s y requiere la versión más reciente de la app).</p>

        <div class="filters">
            <div class="field" style="min-width:260px"><label for="p2p">Golpe mínimo: {{ minP2p }} m/s²</label>
                <input id="p2p" type="range" min="2.5" max="14" step="0.5" v-model.number="minP2p" @input="onSlider" /></div>
            <div class="field"><label>Resumen</label><span>{{ current.points_count }} puntos · {{ current.hits_count }} golpes · {{ clusters.length }} candidatos</span></div>
        </div>
        <p class="faint" style="margin:0 0 8px">Sube el mínimo si salen candidatos que no son topes (baches, vías del tren); bájalo si faltan topes suaves. Rojo = 2 o más pasadas, naranja = una sola, verde = ya guardado. La flecha indica hacia dónde iba la unidad.</p>

        <RouteMap :trace="trace" :clusters="clusters" :existing="existing" :selected="selectedIdx" :fit-key="current.id" @select="pick" />

        <h3 style="margin:16px 0 4px;font-size:14px">Golpes en el tiempo</h3>
        <svg v-if="chart" :viewBox="`0 0 ${CW} ${CH}`" class="chart" role="img" aria-label="Fuerza de cada golpe a lo largo del recorrido">
            <g v-for="t in chart.ticks" :key="t.v">
                <line :x1="CP.l" :x2="CW - CP.r" :y1="t.y" :y2="t.y" stroke="currentColor" opacity="0.12" />
                <text :x="CP.l - 6" :y="t.y + 4" text-anchor="end" font-size="10" fill="currentColor" opacity="0.6">{{ t.v }}</text>
            </g>
            <line :x1="CP.l" :x2="CW - CP.r" :y1="chart.thresholdY" :y2="chart.thresholdY" stroke="#ef4444" stroke-dasharray="4 3" opacity="0.8" />
            <g v-for="b in chart.bars" :key="b.h.id">
                <circle v-if="b.h.source === 'manual'" :cx="b.x" :cy="chart.base - 8" r="5" fill="#8b5cf6" :opacity="b.h.status === 'discarded' ? 0.3 : 1">
                    <title>{{ clock(b.h.t_ms) }} · marcado a mano · {{ b.h.speed_kmh ?? '?' }} km/h · {{ direction(b.h.bearing) }}</title>
                </circle>
                <line v-else :x1="b.x" :x2="b.x" :y1="chart.base" :y2="b.y" :stroke="statusKind[b.h.status]" stroke-width="3" :opacity="b.h.p2p >= minP2p ? 1 : 0.35">
                    <title>{{ clock(b.h.t_ms) }} · {{ b.h.p2p }} m/s² · {{ b.h.speed_kmh ?? '?' }} km/h · {{ direction(b.h.bearing) }}</title>
                </line>
            </g>
            <text :x="CP.l" :y="CH - 6" font-size="10" fill="currentColor" opacity="0.6">{{ clock(chart.t0) }}</text>
            <text :x="CW - CP.r" :y="CH - 6" font-size="10" text-anchor="end" fill="currentColor" opacity="0.6">{{ clock(chart.t1) }}</text>
        </svg>
        <p v-else class="empty">Todavía no hay golpes registrados.</p>
        <p class="faint" style="margin:4px 0 0">Eje vertical: pico a pico en m/s². Línea roja: tu mínimo. Puntos morados: marcados a mano. Pasa el cursor sobre una barra para ver hora, velocidad y sentido.</p>

        <h3 style="margin:16px 0 4px;font-size:14px">Topes candidatos</h3>
        <p v-if="detailLoading" class="faint">Cargando…</p>
        <p v-else-if="!clusters.length" class="empty">No hay candidatos con ese mínimo.</p>
        <div class="table-wrap" v-else>
            <table>
                <thead><tr><th>#</th><th>Sentido</th><th>Pasadas</th><th>Golpes</th><th>Fuerza máx.</th><th>Velocidad</th><th>Estado</th></tr></thead>
                <tbody>
                    <tr v-for="(c, i) in clusters" :key="i" class="clickable" :class="{ selected: i === selectedIdx }" @click="pick(i)">
                        <td>{{ i + 1 }}</td>
                        <td>{{ direction(c.bearing) }}</td>
                        <td>{{ c.passes }}</td>
                        <td>{{ c.hits }}</td>
                        <td>{{ c.max_p2p === null ? 'a mano' : c.max_p2p + ' m/s²' }}<span v-if="c.manual && c.max_p2p !== null" class="faint"> (+{{ c.manual }} a mano)</span></td>
                        <td>{{ c.avg_speed_kmh ?? '—' }} km/h</td>
                        <td><StatusBadge :kind="c.accepted ? 'ok' : c.passes >= 2 ? 'warn' : 'neutral'" :text="c.accepted ? 'Guardado' : c.passes >= 2 ? 'Probable' : 'Una pasada'" /></td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="selected && !selected.accepted" class="card" style="margin-top:12px">
            <strong>Candidato {{ selectedIdx + 1 }}</strong>
            <span class="faint"> · {{ selected.lat }}, {{ selected.lng }} · {{ direction(selected.bearing) }}</span>
            <div class="filters" style="margin-top:8px">
                <div class="field"><label for="tn">Nombre del tope</label><input id="tn" type="text" maxlength="80" v-model="form2.name" placeholder="ej. Tope frente a la escuela (ida)" /></div>
                <div class="field"><label for="both">Sentido</label>
                    <label style="display:flex;gap:6px;align-items:center"><input id="both" type="checkbox" v-model="form2.both" :disabled="selected.bearing === null" /> Avisar en ambos sentidos</label></div>
                <div class="field"><label>&nbsp;</label><span>
                    <button class="btn" :disabled="saving" @click="accept(false)">Guardar como tope</button>
                    <button class="btn sm" @click="discard">Descartar</button></span></div>
            </div>
            <p v-if="selected.bearing === null" class="faint" style="margin:0">Este candidato no tiene rumbo, así que se guarda para ambos sentidos.</p>
            <div v-if="similar" class="alert error" role="alert">
                {{ similar }} <button class="btn sm" @click="accept(true)">Guardar igual</button>
            </div>
        </div>
    </div>
</template>
