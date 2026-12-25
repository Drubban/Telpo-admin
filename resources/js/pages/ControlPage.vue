<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue';
import api, { errorMessage } from '../lib/api';
import { timeAgo } from '../lib/format';
import StatusBadge from '../components/StatusBadge.vue';

const devices = ref([]);
const actions = ref([]);
const adbReady = ref(true);
const globalVolume = ref(null);
const search = ref('');
const selectedId = ref('');
const loading = ref(true);
const error = ref('');

const recent = ref([]);
const lastStatus = ref(null);
const unitVolume = ref(null); // volumen propio de la unidad elegida (null = usa el general)
const volumeDraft = ref(80);
const busy = ref(false); // hay una orden en curso
const notice = ref('');
let pollTimer = null;

const selected = computed(() => devices.value.find((d) => d.id === selectedId.value) ?? null);
const filtered = computed(() => {
    const q = search.value.trim().toLowerCase();
    if (!q) return devices.value;
    return devices.value.filter((d) => String(d.unit_number ?? '').toLowerCase().includes(q)
        || String(d.label ?? '').toLowerCase().includes(q) || String(d.tailscale_ip ?? '').includes(q));
});
const normalActions = computed(() => actions.value.filter((a) => a.key !== 'status'));

const CMD_STATES = {
    pending: ['neutral', 'En cola'],
    running: ['warn', 'Ejecutando…'],
    success: ['ok', 'Listo'],
    failed: ['bad', 'Falló'],
    unreachable: ['bad', 'Sin conexión'],
    unauthorized: ['bad', 'No autorizado'],
};

function unitName(d) {
    return d.unit_number ? `Unidad ${d.unit_number}` : (d.label || 'Sin número');
}

async function loadDevices() {
    try {
        const { data } = await api.get('/api/admin/control/devices');
        devices.value = data.data;
        actions.value = data.actions;
        adbReady.value = data.adb_ready;
        globalVolume.value = data.bump_volume_global;
        if (!selectedId.value && devices.value.length) await choose(devices.value[0].id);
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
}

async function loadSelected() {
    if (!selectedId.value) return;
    const { data } = await api.get(`/api/admin/control/devices/${selectedId.value}`);
    recent.value = data.recent;
    lastStatus.value = data.last_status;
    unitVolume.value = data.bump_volume;
    volumeDraft.value = data.bump_volume ?? globalVolume.value ?? 80;
    busy.value = data.recent.some((c) => ['pending', 'running'].includes(c.status));
}

async function choose(id) {
    stopPolling();
    selectedId.value = id;
    notice.value = '';
    error.value = '';
    try { await loadSelected(); } catch (e) { error.value = errorMessage(e); }
    if (busy.value) startPolling(recent.value.find((c) => ['pending', 'running'].includes(c.status))?.id);
}

function stopPolling() {
    if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
}

// Consulta la orden cada 2 s hasta que termine (maximo ~4 min).
function startPolling(commandId) {
    stopPolling();
    if (!commandId) return;
    let tries = 0;
    busy.value = true;
    pollTimer = setInterval(async () => {
        tries++;
        try {
            const { data } = await api.get(`/api/admin/control/commands/${commandId}`);
            if (!['pending', 'running'].includes(data.status)) {
                stopPolling();
                notice.value = `${data.label}: ${data.message ?? CMD_STATES[data.status]?.[1] ?? data.status}`;
                await loadSelected();
            }
        } catch (e) {
            stopPolling();
            busy.value = false;
            error.value = errorMessage(e);
        }
        if (tries > 120) { stopPolling(); busy.value = false; }
    }, 2000);
}

function confirmText(a, d) {
    const name = unitName(d);
    if (a.key === 'poweroff') return `Vas a APAGAR la ${name}. No se puede volver a encender desde la web: hay que presionar el botón de la unidad. ¿Apagarla?`;
    if (a.key === 'wifi_off') return `Apagar el Wi-Fi de la ${name}. Si la unidad está conectada al servidor solo por Wi-Fi, perderás el control hasta que alguien lo encienda. ¿Continuar?`;
    if (a.key === 'data_off') return `Apagar los datos móviles de la ${name}. Si no tiene Wi-Fi, perderás el control hasta que alguien los encienda. ¿Continuar?`;
    if (a.key === 'reboot') return `¿Reiniciar la ${name}? Tarda 1 a 2 minutos en volver.`;
    if (a.key === 'airplane_cycle') return `La ${name} pierde la red unos segundos. ¿Continuar?`;
    if (a.key === 'restart_app') return `¿Reiniciar el kiosko de la ${name}?`;
    return null;
}

async function run(a) {
    const d = selected.value;
    if (!d || busy.value) return;
    const text = confirmText(a, d);
    if (text && !window.confirm(text)) return;
    error.value = '';
    notice.value = '';
    busy.value = true;
    try {
        const { data } = await api.post(`/api/admin/control/devices/${d.id}/commands`, { action: a.key });
        if (data.hint) error.value = data.hint;
        recent.value = [data.command, ...recent.value];
        startPolling(data.command.id);
    } catch (e) {
        busy.value = false;
        error.value = errorMessage(e);
    }
}

async function saveUnitVolume(volume) {
    const d = selected.value;
    if (!d) return;
    error.value = '';
    try {
        const { data } = await api.put(`/api/admin/control/devices/${d.id}/bump-volume`, { volume });
        unitVolume.value = data.bump_volume;
        d.bump_volume = data.bump_volume;
        notice.value = volume === null
            ? `${unitName(d)} usa el volumen general (${globalVolume.value === null ? 'sin ajuste' : globalVolume.value + ' %'}).`
            : `${unitName(d)}: volumen del aviso ${volume} %. Llega en unos 2 minutos.`;
    } catch (e) {
        error.value = errorMessage(e);
    }
}

function yesNo(v, yes = 'Sí', no = 'No') {
    return v === null || v === undefined ? '—' : (v ? yes : no);
}
function uptimeText(s) {
    if (s === null || s === undefined) return '—';
    const d = Math.floor(s / 86400), h = Math.floor((s % 86400) / 3600), m = Math.floor((s % 3600) / 60);
    return d ? `${d} d ${h} h` : (h ? `${h} h ${m} min` : `${m} min`);
}

const status = computed(() => lastStatus.value?.result ?? null);

onMounted(loadDevices);
onBeforeUnmount(stopPolling);
</script>

<template>
    <div class="page-head">
        <div>
            <h1>Control remoto</h1>
            <p class="sub">Elige una Telpo y mándale una orden por adb (Tailscale). Solo hay acciones de una lista fija; nada se escribe a mano. Cada orden queda en la bitácora.</p>
        </div>
    </div>

    <div v-if="!adbReady" class="alert error" role="alert">El servidor no encuentra <strong>adb</strong>. Revisa <span class="mono">TELPO_ADB_PATH</span> en el <span class="mono">.env</span>.</div>
    <div v-if="error" class="alert error" role="alert">{{ error }}</div>

    <p v-if="loading" class="faint">Cargando…</p>
    <div v-else class="control-layout">
        <!-- Lista de unidades -->
        <div class="card control-list">
            <div class="field"><label for="cs" class="sr-only">Buscar</label><input id="cs" type="search" v-model="search" placeholder="Buscar unidad o IP" /></div>
            <p v-if="!filtered.length" class="empty">Sin unidades.</p>
            <button v-for="d in filtered" :key="d.id" type="button" class="control-item" :class="{ active: d.id === selectedId }" @click="choose(d.id)">
                <span><strong>{{ unitName(d) }}</strong>
                    <span class="faint mono" style="display:block">{{ d.tailscale_ip || 'sin IP de Tailscale' }}</span></span>
                <StatusBadge :kind="d.online ? 'ok' : 'neutral'" :text="d.online ? 'En línea' : 'Sin señal'" />
            </button>
        </div>

        <!-- Panel de la unidad -->
        <div v-if="selected">
            <div class="card" style="margin-bottom:16px">
                <h2 style="margin:0 0 4px;font-size:16px">{{ unitName(selected) }}</h2>
                <p class="faint" style="margin-top:0">
                    <span class="mono">{{ selected.tailscale_ip || 'sin IP' }}</span> · app {{ selected.app_version || '—' }} · última señal {{ selected.last_seen_at ? timeAgo(selected.last_seen_at) : '—' }}
                </p>
                <div v-if="!selected.tailscale_ip" class="alert error" role="alert">Esta unidad no tiene IP de Tailscale. Captúrala o impórtala en Actualizaciones.</div>

                <div class="control-actions">
                    <button class="btn primary" :disabled="busy || !selected.tailscale_ip" @click="run({ key: 'status' })">{{ busy ? 'Trabajando…' : 'Ver estado' }}</button>
                    <button v-for="a in normalActions" :key="a.key" class="btn" :class="{ danger: a.danger === 'high' }"
                        :disabled="busy || !selected.tailscale_ip" @click="run(a)">{{ a.label }}</button>
                </div>
                <p class="faint" style="margin-bottom:0">Apagar deja la unidad apagada hasta que alguien presione su botón. Apagar Wi-Fi o datos puede dejarte sin conexión con ella. Quitar modo avión solo sirve si la unidad es alcanzable (por ejemplo por Wi-Fi).</p>
                <div v-if="notice" class="alert" role="status">{{ notice }}</div>
            </div>

            <!-- Estado -->
            <div class="card" style="margin-bottom:16px">
                <h2 style="margin:0 0 8px;font-size:16px">Estado <span v-if="lastStatus" class="faint" style="font-weight:400">· leído {{ timeAgo(lastStatus.finished_at) }}</span></h2>
                <p v-if="!status" class="faint" style="margin:0">Aún no se ha leído. Presiona "Ver estado".</p>
                <div v-else class="control-status">
                    <div><span class="faint">Modo avión</span><strong>{{ yesNo(status.airplane_mode, 'ACTIVADO', 'Apagado') }}</strong></div>
                    <div><span class="faint">Datos móviles</span><strong>{{ yesNo(status.mobile_data, 'Encendidos', 'Apagados') }}</strong></div>
                    <div><span class="faint">Wi-Fi</span><strong>{{ yesNo(status.wifi, 'Encendido', 'Apagado') }}</strong></div>
                    <div><span class="faint">Batería</span><strong>{{ status.battery_percent ?? '—' }}<template v-if="status.battery_percent !== null"> %</template>
                        <template v-if="status.battery_charging"> (cargando)</template></strong></div>
                    <div><span class="faint">Encendida hace</span><strong>{{ uptimeText(status.uptime_s) }}</strong></div>
                    <div><span class="faint">Almacenamiento</span><strong v-if="status.storage">{{ status.storage.used_percent }} % usado ({{ status.storage.free_mb }} MB libres)</strong><strong v-else>—</strong></div>
                    <div><span class="faint">Versión del kiosko</span><strong>{{ status.app_version || '—' }}</strong></div>
                    <div><span class="faint">Android</span><strong>{{ status.android || '—' }}</strong></div>
                </div>
            </div>

            <!-- Volumen del aviso -->
            <div class="card" style="margin-bottom:16px">
                <h2 style="margin:0 0 4px;font-size:16px">Volumen del aviso de tope en esta unidad</h2>
                <p class="faint" style="margin-top:0">Ahora: <strong>{{ unitVolume === null ? `el general (${globalVolume === null ? 'sin ajuste' : globalVolume + ' %'})` : unitVolume + ' % (propio)' }}</strong>. Solo cambia el aviso, no el volumen de la unidad.</p>
                <div class="filters" style="align-items:center">
                    <div class="field" style="min-width:240px"><label for="uvol">Volumen: <strong>{{ volumeDraft }} %</strong></label>
                        <input id="uvol" type="range" min="10" max="100" step="5" v-model.number="volumeDraft" /></div>
                    <div class="field"><label>&nbsp;</label><button class="btn primary" @click="saveUnitVolume(volumeDraft)">Guardar para esta unidad</button></div>
                    <div class="field"><label>&nbsp;</label><button class="btn" :disabled="unitVolume === null" @click="saveUnitVolume(null)">Usar el general</button></div>
                </div>
            </div>

            <!-- Historial -->
            <div class="card">
                <h2 style="margin:0 0 8px;font-size:16px">Últimas órdenes</h2>
                <p v-if="!recent.length" class="faint" style="margin:0">Todavía no hay órdenes para esta unidad.</p>
                <div v-else class="table-wrap">
                    <table>
                        <thead><tr><th>Cuándo</th><th>Orden</th><th>Resultado</th></tr></thead>
                        <tbody>
                            <tr v-for="c in recent" :key="c.id">
                                <td>{{ timeAgo(c.created_at) }}</td>
                                <td>{{ c.label }}</td>
                                <td><StatusBadge :kind="(CMD_STATES[c.status] ?? ['neutral'])[0]" :text="(CMD_STATES[c.status] ?? [0, c.status])[1]" />
                                    <span v-if="c.message" class="faint"> {{ c.message }}</span></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</template>

<style scoped>
.control-layout { display: grid; grid-template-columns: minmax(220px, 300px) 1fr; gap: 16px; align-items: start; }
.control-list { max-height: 78vh; overflow: auto; display: flex; flex-direction: column; gap: 6px; }
.control-item { display: flex; justify-content: space-between; align-items: center; gap: 8px; text-align: left; padding: 8px 10px; border: 1px solid rgba(127, 127, 127, .25); border-radius: 8px; background: transparent; color: inherit; cursor: pointer; font: inherit; }
.control-item.active { border-color: currentColor; background: rgba(127, 127, 127, .12); }
.control-actions { display: flex; flex-wrap: wrap; gap: 8px; margin: 10px 0; }
.control-status { display: grid; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); gap: 12px; }
.control-status > div { display: flex; flex-direction: column; gap: 2px; }
.sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); }
@media (max-width: 800px) { .control-layout { grid-template-columns: 1fr; } .control-list { max-height: 260px; } }
</style>
