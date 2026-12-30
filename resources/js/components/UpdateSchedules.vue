<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue';
import api, { errorMessage } from '../lib/api';
import { formatDateTime } from '../lib/format';
import StatusBadge from './StatusBadge.vue';

const props = defineProps({
    updates: { type: Array, default: () => [] },
    selectedId: { type: String, default: '' },
});

const schedules = ref([]);
const schedulerAlive = ref(false);
const error = ref('');
const notice = ref('');
const saving = ref(false);
let timer = null;

const form = ref({ update_id: '', run_at: '', scope: 'missing', retry_every_min: 30, retry_hours: 6 });
const targets = ref([]); // unidades activas para elegir en "Solo unidades elegidas"
const pickedIds = ref([]);
const unitSearch = ref('');
const filteredTargets = computed(() => {
    const q = unitSearch.value.trim().toLowerCase();
    if (!q) return targets.value;
    return targets.value.filter((d) => String(d.unit_number ?? '').toLowerCase().includes(q) || String(d.label ?? '').toLowerCase().includes(q));
});
function togglePick(id) {
    const i = pickedIds.value.indexOf(id);
    if (i >= 0) pickedIds.value.splice(i, 1); else pickedIds.value.push(id);
}
function pickAllShown() {
    for (const d of filteredTargets.value) if (!pickedIds.value.includes(d.id)) pickedIds.value.push(d.id);
}
async function loadTargets() {
    try {
        const { data } = await api.get('/api/admin/updates/targets');
        targets.value = data.data;
    } catch { /* la lista de unidades es opcional: sin ella solo falta el modo "elegidas" */ }
}

const STATES = {
    pending: ['warn', 'Programada'],
    running: ['warn', 'En curso'],
    finished: ['ok', 'Terminada'],
    cancelled: ['neutral', 'Cancelada'],
};
const SCOPES = { all: 'Todas las unidades', missing: 'Solo las que no la tienen', selected: 'Unidades elegidas' };

const chosenId = computed(() => form.value.update_id || props.selectedId || props.updates[0]?.id || '');
const hasOpen = computed(() => schedules.value.some((s) => ['pending', 'running'].includes(s.status)));

async function load() {
    try {
        const { data } = await api.get('/api/admin/updates/schedules');
        schedules.value = data.data;
        schedulerAlive.value = data.scheduler_alive;
    } catch (e) {
        error.value = errorMessage(e);
    }
}

async function create() {
    error.value = '';
    notice.value = '';
    if (!chosenId.value) { error.value = 'Primero sube una versión.'; return; }
    if (form.value.scope === 'selected' && !pickedIds.value.length) { error.value = 'Elige al menos una unidad.'; return; }
    if (!form.value.run_at) { error.value = 'Elige la fecha y la hora.'; return; }
    // El campo da la hora local del navegador; se manda en UTC para que el servidor no dependa de su zona.
    const runAt = new Date(form.value.run_at);
    if (Number.isNaN(runAt.getTime())) { error.value = 'Fecha u hora no válida.'; return; }
    saving.value = true;
    try {
        await api.post('/api/admin/updates/schedules', {
            update_id: chosenId.value,
            run_at: runAt.toISOString(),
            scope: form.value.scope,
            device_ids: form.value.scope === 'selected' ? pickedIds.value : undefined,
            retry_every_min: Number(form.value.retry_every_min) || 0,
            retry_hours: Number(form.value.retry_hours) || 0,
        });
        notice.value = 'Programada. El servidor la soltará a esa hora (el servidor y las unidades deben estar encendidos).';
        await load();
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        saving.value = false;
    }
}

async function cancel(s) {
    if (!window.confirm(`¿Cancelar la programación de ${s.version_name}?`)) return;
    try {
        await api.post(`/api/admin/updates/schedules/${s.id}/cancel`);
        await load();
    } catch (e) {
        error.value = errorMessage(e);
    }
}

onMounted(() => {
    load();
    loadTargets();
    timer = setInterval(load, 15000);
});
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <div class="card" style="margin-bottom:16px">
        <h2 style="margin:0 0 4px;font-size:16px">Programar instalación</h2>
        <p class="sub" style="margin-top:0">Elige una hora (por ejemplo 2:30 a. m., cuando las unidades están paradas) y el servidor la suelta a todas por ti. Tu laptop puede estar apagada; lo que debe estar encendido es el servidor (con su tarea de programador) y las unidades con Tailscale.</p>

        <div class="filters">
            <div class="field"><label for="sv">Versión</label>
                <select id="sv" v-model="form.update_id">
                    <option value="">{{ props.updates.find((u) => u.id === props.selectedId)?.version_name ?? '—' }} (la elegida arriba)</option>
                    <option v-for="u in props.updates" :key="u.id" :value="u.id">{{ u.version_name }}<template v-if="u.version_code"> (código {{ u.version_code }})</template></option>
                </select></div>
            <div class="field"><label for="sw">Fecha y hora</label><input id="sw" type="datetime-local" v-model="form.run_at" /></div>
            <div class="field"><label for="ss">Unidades</label>
                <select id="ss" v-model="form.scope"><option value="missing">Solo las que no la tienen</option><option value="all">Todas</option><option value="selected">Solo unidades elegidas…</option></select></div>
            <div class="field"><label for="sr">Reintentar cada (min)</label><input id="sr" type="number" min="0" max="240" v-model="form.retry_every_min" /></div>
            <div class="field"><label for="sh">Durante (horas)</label><input id="sh" type="number" min="0" max="48" v-model="form.retry_hours" /></div>
            <div class="field"><label>&nbsp;</label><button class="btn primary" :disabled="saving" @click="create">{{ saving ? 'Guardando…' : 'Programar' }}</button></div>
        </div>
        <div v-if="form.scope === 'selected'" class="card" style="margin-top:8px">
            <div class="filters">
                <div class="field"><label for="us">Buscar unidad</label><input id="us" type="search" v-model="unitSearch" placeholder="Número o nombre" /></div>
                <div class="field"><label>&nbsp;</label><span><button type="button" class="btn sm" @click="pickAllShown">Marcar las que se ven</button> <button type="button" class="btn sm" @click="pickedIds = []">Quitar todas</button></span></div>
            </div>
            <p class="faint" style="margin:4px 0">{{ pickedIds.length }} elegidas</p>
            <div style="max-height:220px;overflow:auto;display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:4px">
                <label v-for="d in filteredTargets" :key="d.id" style="display:flex;gap:6px;align-items:center;cursor:pointer">
                    <input type="checkbox" :checked="pickedIds.includes(d.id)" @change="togglePick(d.id)" />
                    <span>{{ d.unit_number ? `Unidad ${d.unit_number}` : (d.label || 'Sin número') }}<span v-if="!d.tailscale_ip" class="faint"> (sin IP)</span></span>
                </label>
            </div>
        </div>
        <p class="faint" style="margin:4px 0 0">Los reintentos vuelven a intentar solo con las unidades que no respondieron (apagadas o sin red). Pon 0 para no reintentar.</p>

        <div v-if="error" class="alert error" role="alert">{{ error }}</div>
        <div v-if="notice" class="alert" role="status">{{ notice }}</div>
        <div v-if="hasOpen && !schedulerAlive" class="alert error" role="alert">
            El programador de tareas del servidor no ha corrido en los últimos minutos, así que la hora programada no se soltará. Revisa la tarea de Windows que ejecuta <span class="mono">php artisan schedule:run</span> cada minuto.
        </div>

        <div class="table-wrap" v-if="schedules.length" style="margin-top:12px">
            <table>
                <thead><tr><th>Cuándo</th><th>Versión</th><th>Unidades</th><th>Reintentos</th><th>Estado</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="s in schedules" :key="s.id">
                        <td>{{ formatDateTime(s.run_at) }}</td>
                        <td><strong>{{ s.version_name ?? '—' }}</strong></td>
                        <td>{{ SCOPES[s.scope] ?? s.scope }}<template v-if="s.scope === 'selected' && s.device_count"> ({{ s.device_count }})</template></td>
                        <td>{{ s.retry_every_min ? `cada ${s.retry_every_min} min hasta ${formatDateTime(s.retry_until)}` : 'No' }}</td>
                        <td><StatusBadge :kind="(STATES[s.status] ?? ['neutral'])[0]" :text="(STATES[s.status] ?? [0, s.status])[1]" />
                            <div v-if="s.note" class="faint">{{ s.note }}</div></td>
                        <td><button v-if="['pending', 'running'].includes(s.status)" class="btn sm" @click="cancel(s)">Cancelar</button></td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p v-else class="faint" style="margin-bottom:0">No hay programaciones.</p>
    </div>
</template>
