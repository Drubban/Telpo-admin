<script setup>
import { ref, computed, onMounted } from 'vue';
import api from '../lib/api';
import { useList } from '../lib/useList';
import { formatDateTime, todayLocal } from '../lib/format';
import Pager from '../components/Pager.vue';

// Registro permanente de pasos por topes: unidad, tope, hora, velocidad al pasar y que vez del dia.
function isoDaysAgo(n) {
    const d = new Date(`${todayLocal()}T00:00:00Z`);
    d.setUTCDate(d.getUTCDate() - n);
    return d.toISOString().slice(0, 10);
}
const { filters, rows, meta, extra, loading, error, load, setPage, reset } = useList('/api/admin/bump-passes', {
    device: '', bump: '', from: isoDaysAgo(6), to: todayLocal(), min_speed: '', per_page: 25,
});

const devices = ref([]);
const bumps = ref([]);
onMounted(async () => {
    try {
        const [d, b] = await Promise.all([
            api.get('/api/admin/devices', { params: { per_page: 100, sort: 'unit_number' } }),
            api.get('/api/admin/speed-bumps/map'),
        ]);
        devices.value = d.data.data;
        bumps.value = b.data.data;
    } catch { /* los filtros son opcionales */ }
});

const csvUrl = computed(() => {
    const q = new URLSearchParams({ format: 'csv' });
    for (const k of ['device', 'bump', 'from', 'to', 'min_speed']) if (filters[k] !== '' && filters[k] != null) q.set(k, filters[k]);
    return `/api/admin/bump-passes?${q}`;
});
const mapsUrl = (r) => `https://www.google.com/maps?q=${r.latitude},${r.longitude}`;
</script>

<template>
    <div class="page-head">
        <div>
            <h1>Pasos por topes</h1>
            <p class="sub">Registro permanente: cada vez que una unidad pasa por un tope queda guardada su velocidad y la hora. Nunca se borra con la limpieza automática.</p>
        </div>
        <div class="actions"><a class="btn" :href="csvUrl">Descargar CSV</a></div>
    </div>

    <div class="filters">
        <div class="field"><label for="bp-dev">Unidad</label>
            <select id="bp-dev" v-model="filters.device"><option value="">Todas</option><option v-for="d in devices" :key="d.id" :value="d.id">{{ d.unit_number || d.imei || 'Sin nombre' }}</option></select></div>
        <div class="field"><label for="bp-bump">Tope</label>
            <select id="bp-bump" v-model="filters.bump"><option value="">Todos</option><option v-for="b in bumps" :key="b.id" :value="b.id">{{ b.name }}</option></select></div>
        <div class="field"><label for="bp-from">Desde</label><input id="bp-from" type="date" v-model="filters.from" /></div>
        <div class="field"><label for="bp-to">Hasta</label><input id="bp-to" type="date" v-model="filters.to" /></div>
        <div class="field"><label for="bp-sp">Velocidad mínima (km/h)</label><input id="bp-sp" v-model="filters.min_speed" inputmode="numeric" placeholder="Cualquiera" /></div>
        <button class="btn" @click="reset">Restablecer</button>
    </div>

    <div v-if="error" class="alert error" role="alert">{{ error }} <button class="btn sm" @click="load">Reintentar</button></div>

    <div class="table-wrap">
        <table>
            <thead><tr><th>Fecha y hora</th><th>Unidad</th><th>Tope</th><th class="num">Velocidad al pasar</th><th class="num">Velocidad al aviso</th><th class="num">Vez del día</th><th></th></tr></thead>
            <tbody>
                <tr v-if="loading"><td colspan="7"><div class="skeleton"></div></td></tr>
                <tr v-for="r in rows" v-else :key="r.id">
                    <td>{{ formatDateTime(r.passed_at) }}</td>
                    <td><strong>{{ r.unit || '—' }}</strong></td>
                    <td>{{ r.bump_name || ('Tope #' + (r.bump_id ?? '?')) }}</td>
                    <td class="num">{{ r.speed_kmh != null ? r.speed_kmh + ' km/h' : '—' }}</td>
                    <td class="num faint">{{ r.approach_kmh != null ? r.approach_kmh + ' km/h' : '—' }}</td>
                    <td class="num">{{ r.pass_no }}</td>
                    <td><a v-if="r.latitude != null" :href="mapsUrl(r)" target="_blank" rel="noopener noreferrer">Mapa</a></td>
                </tr>
            </tbody>
        </table>
        <p v-if="!loading && !rows.length && !error" class="empty">No hay pasos en este rango. Aparecen cuando las Telpo con la app nueva sincronizan.</p>
    </div>
    <p class="faint" v-if="extra.range">Del {{ extra.range.from }} al {{ extra.range.to }}. "Velocidad al aviso" es la que llevaba la unidad cuando sonó el aviso, antes del tope; los pasos anteriores a la app nueva solo tienen ese dato.</p>
    <Pager :meta="meta" @page="setPage" />
</template>
