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

const STATES = {
    pending: ['warn', 'Programada'],
    running: ['warn', 'En curso'],
    finished: ['ok', 'Terminada'],
    cancelled: ['neutral', 'Cancelada'],
};
const SCOPES = { all: 'Todas las unidades', missing: 'Solo las que no la tienen' };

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
                <select id="ss" v-model="form.scope"><option value="missing">Solo las que no la tienen</option><option value="all">Todas</option></select></div>
            <div class="field"><label for="sr">Reintentar cada (min)</label><input id="sr" type="number" min="0" max="240" v-model="form.retry_every_min" /></div>
            <div class="field"><label for="sh">Durante (horas)</label><input id="sh" type="number" min="0" max="48" v-model="form.retry_hours" /></div>
            <div class="field"><label>&nbsp;</label><button class="btn primary" :disabled="saving" @click="create">{{ saving ? 'Guardando…' : 'Programar' }}</button></div>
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
                        <td>{{ SCOPES[s.scope] ?? s.scope }}</td>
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
