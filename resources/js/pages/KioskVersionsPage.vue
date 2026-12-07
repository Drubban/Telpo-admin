<script setup>
import { ref, computed } from 'vue';
import { useRouter } from 'vue-router';
import api, { errorMessage } from '../lib/api';
import { useList } from '../lib/useList';
import { timeAgo } from '../lib/format';
import Pager from '../components/Pager.vue';
import StatusBadge from '../components/StatusBadge.vue';

const router = useRouter();
// Se actualiza sola cada 2 minutos, en silencio.
const { filters, rows, meta, extra, loading, error, updatedAt, load, setPage } = useList('/api/admin/kiosk-versions', {
    q: '', state: '', per_page: 15,
}, { refreshMs: 120_000 });

const summary = computed(() => extra.value.summary ?? { total: 0, current: 0, outdated: 0, unknown: 0 });
const target = computed(() => extra.value.target ?? { code: null, name: null, source: 'none' });

const STATES = { current: ['ok', 'Al día'], outdated: ['warn', 'Actualizar'], unknown: ['neutral', 'Sin reporte'] };
// Misma regla que el servidor: sin codigo de version el equipo tiene una app anterior a la que lo reporta.
function stateOf(d) {
    if (!d.last_seen_at) return 'unknown';
    if (target.value.code === null) return d.app_version_code !== null ? 'current' : 'unknown';
    return d.app_version_code !== null && d.app_version_code >= target.value.code ? 'current' : 'outdated';
}
function installed(d) {
    if (d.app_version_code === null) return d.app_version ? `${d.app_version} (anterior, sin código)` : '—';
    return `${d.app_version || '?'} (${d.app_version_code})`;
}
const clock = (d) => (d ? d.toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit', second: '2-digit' }) : '');

// Version objetivo manual (vacio = automatica).
const editing = ref(false);
const form = ref({ version_code: '', version_name: '' });
const saving = ref(false);
const formError = ref('');
function startEdit() {
    form.value = { version_code: target.value.source === 'manual' ? target.value.code : '', version_name: target.value.name ?? '' };
    formError.value = '';
    editing.value = true;
}
async function save() {
    saving.value = true;
    formError.value = '';
    try {
        await api.put('/api/admin/kiosk-versions/target', {
            version_code: form.value.version_code === '' ? null : Number(form.value.version_code),
            version_name: form.value.version_name || null,
        });
        editing.value = false;
        await load();
    } catch (e) {
        formError.value = errorMessage(e);
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <div class="page-head">
        <div>
            <h1>Versión del kiosko</h1>
            <p class="sub">App launcher <span class="mono">{{ extra.package }}</span> · versión objetivo:
                <strong>{{ target.name || (target.code ? `código ${target.code}` : 'aún sin datos') }}</strong>
                <span v-if="target.code && target.name" class="faint">(código {{ target.code }})</span>
                <span class="faint">({{ target.source === 'manual' ? 'fijada por ti' : 'la más alta de la flota' }})</span></p>
        </div>
        <div class="actions"><button class="btn" @click="startEdit">Fijar versión objetivo</button></div>
    </div>

    <div v-if="editing" class="card" style="margin-bottom:16px">
        <p class="sub" style="margin-top:0">Pon el <strong>código de versión</strong> que quieres que tengan todas las unidades: es el número después del <code>+</code> en <code>version</code> del <code>pubspec.yaml</code> (por ejemplo, <code>1.2.0+7</code> es el código 7). Déjalo vacío para usar automáticamente la versión más alta que reporte la flota.</p>
        <div class="filters">
            <div class="field"><label for="vc">Código de versión</label><input id="vc" type="number" min="1" v-model="form.version_code" placeholder="Automático" /></div>
            <div class="field"><label for="vn">Nombre (opcional)</label><input id="vn" type="text" maxlength="40" v-model="form.version_name" placeholder="ej. 1.2.0" /></div>
            <div class="field"><label>&nbsp;</label><span><button class="btn" :disabled="saving" @click="save">Guardar</button> <button class="btn sm" @click="editing = false">Cancelar</button></span></div>
        </div>
        <div v-if="formError" class="alert error" role="alert">{{ formError }}</div>
    </div>

    <div class="grid kpis">
        <div class="card kpi"><div class="label">Al día</div><div class="value">{{ summary.current }} <span class="faint" style="font-size:16px">/ {{ summary.total }}</span></div></div>
        <div class="card kpi"><div class="label">Por actualizar</div><div class="value">{{ summary.outdated }}</div><div class="hint">Tienen una versión anterior a la objetivo</div></div>
        <div class="card kpi"><div class="label">Sin reporte</div><div class="value">{{ summary.unknown }}</div><div class="hint">Aún no se conectan</div></div>
    </div>

    <div class="filters">
        <div class="field"><label for="q">Buscar</label><input id="q" type="search" v-model="filters.q" placeholder="IMEI o unidad" maxlength="60" /></div>
        <div class="field"><label for="st">Estado</label>
            <select id="st" v-model="filters.state">
                <option value="">Todos</option><option value="outdated">Por actualizar</option><option value="current">Al día</option><option value="unknown">Sin reporte</option>
            </select></div>
        <span class="faint" style="align-self:end">Actualizado {{ clock(updatedAt) }} · se refresca solo cada 2 minutos</span>
    </div>

    <div v-if="error" class="alert error" role="alert">{{ error }} <button class="btn sm" @click="load">Reintentar</button></div>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Unidad</th><th>IMEI</th><th>Serie</th><th>Versión instalada</th><th>Estado</th><th>Última conexión</th></tr></thead>
            <tbody>
                <tr v-if="loading"><td colspan="6"><div class="skeleton"></div></td></tr>
                <tr v-for="d in rows" v-else :key="d.id" class="clickable" @click="router.push({ name: 'device', params: { id: d.id } })">
                    <td><strong>{{ d.unit_number || '—' }}</strong></td>
                    <td class="mono">{{ d.imei || 'Sin IMEI' }}</td>
                    <td class="mono">{{ d.serial || '—' }}</td>
                    <td>{{ installed(d) }}</td>
                    <td><StatusBadge :kind="STATES[stateOf(d)][0]" :text="STATES[stateOf(d)][1]" /></td>
                    <td>{{ timeAgo(d.last_seen_at) }}</td>
                </tr>
            </tbody>
        </table>
        <p v-if="!loading && !rows.length && !error" class="empty">Sin equipos para mostrar.</p>
    </div>
    <Pager :meta="meta" @page="setPage" />
</template>
