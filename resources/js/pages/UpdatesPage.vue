<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue';
import api, { errorMessage } from '../lib/api';
import { formatBytes, timeAgo } from '../lib/format';
import StatusBadge from '../components/StatusBadge.vue';
import UpdateSchedules from '../components/UpdateSchedules.vue';

// --- Estado general ---
const updates = ref([]);
const adb = ref({ ready: true, path: 'adb', port: 5555 });
const limits = ref({ max_mb: 200, php_mb: null });
const pkg = ref('');
const targets = ref([]);
const runs = ref({}); // id del equipo -> ultimo intento con la actualizacion elegida
const summary = ref({});
const activeRuns = ref(0);
const selectedId = ref('');
const loading = ref(true);
const error = ref('');
const notice = ref('');

const selectedUpdate = computed(() => updates.value.find((u) => u.id === selectedId.value) ?? null);

// Estado de cada envio (badge, texto).
const RUN_STATES = {
    pending: ['neutral', 'En cola'],
    running: ['warn', 'Instalando…'],
    success: ['ok', 'Instalada'],
    failed: ['bad', 'Falló'],
    unreachable: ['bad', 'Sin conexión'],
    unauthorized: ['bad', 'No autorizado'],
    cancelled: ['neutral', 'Cancelada'],
};
const RETRYABLE = ['failed', 'unreachable', 'unauthorized', 'cancelled'];
const ACTIVE = ['pending', 'running'];

async function loadUpdates() {
    const { data } = await api.get('/api/admin/updates');
    updates.value = data.data;
    adb.value = data.adb;
    limits.value = data.limits;
    pkg.value = data.package;
    if (!selectedId.value || !updates.value.some((u) => u.id === selectedId.value)) {
        selectedId.value = updates.value[0]?.id ?? '';
    }
}
async function loadTargets() {
    const { data } = await api.get('/api/admin/updates/targets');
    targets.value = data.data;
}
async function loadRuns() {
    if (!selectedId.value) {
        runs.value = {};
        summary.value = {};
        activeRuns.value = 0;
        return;
    }
    const { data } = await api.get(`/api/admin/updates/${selectedId.value}/runs`);
    const map = {};
    for (const r of data.data) if (r.device_id) map[r.device_id] = r;
    runs.value = map;
    summary.value = data.summary;
    activeRuns.value = data.active;
}
async function loadAll() {
    error.value = '';
    try {
        await Promise.all([loadUpdates(), loadTargets()]);
        await loadRuns();
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
}
async function chooseUpdate(id) {
    selectedId.value = id;
    selected.value = [];
    try { await loadRuns(); } catch (e) { error.value = errorMessage(e); }
}

// Mientras hay instalaciones en curso se consulta cada 3 s; si no, cada 20 s.
let timer = null;
let ticks = 0;
async function tick() {
    ticks++;
    try {
        await loadRuns();
        // La version instalada de cada equipo cambia al terminar una instalacion.
        if (activeRuns.value > 0 || ticks % 6 === 0) await loadTargets();
        if (ticks % 6 === 0) await loadUpdates();
    } catch (e) { /* un fallo de red no detiene la vigilancia */ }
    timer = setTimeout(tick, activeRuns.value > 0 ? 3000 : 20000);
}
onMounted(async () => { await loadAll(); timer = setTimeout(tick, 3000); });
onBeforeUnmount(() => clearTimeout(timer));

// --- Subir un APK ---
const form = ref({ version_name: '', version_code: '', notes: '', file: null });
const fileInput = ref(null);
const uploading = ref(false);
const progress = ref(0);
const uploadError = ref('');
function pickFile(e) { form.value.file = e.target.files?.[0] ?? null; }
async function upload() {
    uploadError.value = '';
    if (!form.value.file) { uploadError.value = 'Selecciona el archivo APK.'; return; }
    if (!form.value.version_name.trim()) { uploadError.value = 'Escribe el nombre de la versión (ej. 6.4.2).'; return; }
    const fd = new FormData();
    fd.append('version_name', form.value.version_name.trim());
    if (form.value.version_code !== '') fd.append('version_code', String(form.value.version_code));
    if (form.value.notes.trim()) fd.append('notes', form.value.notes.trim());
    fd.append('apk', form.value.file);
    uploading.value = true;
    progress.value = 0;
    try {
        const { data } = await api.post('/api/admin/updates', fd, {
            timeout: 0, // un APK grande tarda mas de los 30 s por omision
            onUploadProgress: (e) => { progress.value = e.total ? Math.round((e.loaded * 100) / e.total) : 0; },
        });
        form.value = { version_name: '', version_code: '', notes: '', file: null };
        if (fileInput.value) fileInput.value.value = '';
        await loadUpdates();
        await chooseUpdate(data.data.id);
        notice.value = `APK ${data.data.version_name} subido. Elige los equipos y pulsa Instalar.`;
    } catch (e) {
        uploadError.value = errorMessage(e, 'No se pudo subir el APK.');
    } finally {
        uploading.value = false;
    }
}
async function removeUpdate(u) {
    if (!window.confirm(`¿Borrar la actualización ${u.version_name}? El archivo se elimina del servidor.`)) return;
    try {
        await api.delete(`/api/admin/updates/${u.id}`);
        await loadUpdates();
        await loadRuns();
    } catch (e) {
        error.value = errorMessage(e);
    }
}

// --- Equipos ---
const filters = ref({ q: '', show: 'all' });
const selected = ref([]);
const busy = ref(false);

const isCurrent = (d) => {
    const u = selectedUpdate.value;
    if (!u) return false;
    if (runs.value[d.id]?.status === 'success') return true;
    return u.version_code !== null && d.app_version_code !== null && d.app_version_code >= u.version_code;
};
const isActive = (d) => ACTIVE.includes(runs.value[d.id]?.status);
const canSelect = (d) => !!d.tailscale_ip && !isActive(d);

const rows = computed(() => {
    const q = filters.value.q.trim().toLowerCase();
    return targets.value.filter((d) => {
        if (q && !`${d.unit_number ?? ''} ${d.label ?? ''} ${d.tailscale_ip ?? ''}`.toLowerCase().includes(q)) return false;
        switch (filters.value.show) {
            case 'missing': return !isCurrent(d);
            case 'failed': return RETRYABLE.includes(runs.value[d.id]?.status);
            case 'noip': return !d.tailscale_ip;
            default: return true;
        }
    });
});
const withIp = computed(() => targets.value.filter((d) => d.tailscale_ip).length);
const withoutIp = computed(() => targets.value.length - withIp.value);
const failedCount = computed(() => targets.value.filter((d) => RETRYABLE.includes(runs.value[d.id]?.status) && runs.value[d.id]?.status !== 'cancelled').length);
const missingCount = computed(() => targets.value.filter((d) => d.tailscale_ip && !isCurrent(d) && !isActive(d)).length);
const selectableRows = computed(() => rows.value.filter(canSelect));
const allChecked = computed(() => selectableRows.value.length > 0 && selectableRows.value.every((d) => selected.value.includes(d.id)));
function toggleAll() {
    selected.value = allChecked.value ? [] : selectableRows.value.map((d) => d.id);
}

function versionText(d) {
    if (!d.app_version && d.app_version_code === null) return '—';
    return `${d.app_version || '?'}${d.app_version_code !== null ? ` (${d.app_version_code})` : ''}`;
}

async function install(scope) {
    if (!selectedUpdate.value || busy.value) return;
    if (scope === 'all' && !window.confirm(`¿Instalar ${selectedUpdate.value.version_name} en TODOS los equipos con IP (${withIp.value})? Se reinstala aunque ya la tengan.`)) return;
    busy.value = true;
    error.value = '';
    notice.value = '';
    try {
        const { data } = await api.post(`/api/admin/updates/${selectedId.value}/runs`, {
            scope,
            device_ids: scope === 'selected' ? selected.value : undefined,
        });
        const parts = [`${data.queued} equipo(s) en cola`];
        if (data.skipped_active) parts.push(`${data.skipped_active} ya estaban en curso`);
        if (data.without_ip) parts.push(`${data.without_ip} sin IP de Tailscale`);
        notice.value = parts.join(' · ');
        if (data.hint) error.value = data.hint;
        selected.value = [];
        await loadRuns();
        clearTimeout(timer);
        timer = setTimeout(tick, 2000);
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}
async function cancelPending() {
    try {
        const { data } = await api.post(`/api/admin/updates/${selectedId.value}/runs/cancel`);
        notice.value = `${data.cancelled} pendiente(s) cancelada(s).`;
        await loadRuns();
    } catch (e) {
        error.value = errorMessage(e);
    }
}

// --- IP de Tailscale por equipo ---
const editingId = ref('');
const editValue = ref('');
const ipError = ref('');
function startEdit(d) { editingId.value = d.id; editValue.value = d.tailscale_ip ?? ''; ipError.value = ''; }
async function saveIp(d) {
    ipError.value = '';
    try {
        const { data } = await api.put(`/api/admin/devices/${d.id}/tailscale-ip`, { ip: editValue.value.trim() || null });
        d.tailscale_ip = data.tailscale_ip;
        d.tailscale_ip_source = data.tailscale_ip_source;
        editingId.value = '';
        await loadTargets(); // si la IP era de otro equipo, se le quito
    } catch (e) {
        ipError.value = errorMessage(e);
    }
}

// --- Importar IP desde el CSV de Tailscale ---
const csvFile = ref(null);
const csvInput = ref(null);
const importing = ref(false);
const importResult = ref(null);
const importError = ref('');
function pickCsv(e) { csvFile.value = e.target.files?.[0] ?? null; importResult.value = null; importError.value = ''; }
async function runImport(apply) {
    if (!csvFile.value) { importError.value = 'Selecciona el CSV de Tailscale.'; return; }
    importing.value = true;
    importError.value = '';
    const fd = new FormData();
    fd.append('file', csvFile.value);
    if (apply) fd.append('apply', '1');
    try {
        const { data } = await api.post('/api/admin/tailscale/import', fd);
        importResult.value = data;
        if (apply) {
            notice.value = `IP de Tailscale guardada en ${data.applied} equipo(s).`;
            await loadTargets();
        }
    } catch (e) {
        importError.value = errorMessage(e);
    } finally {
        importing.value = false;
    }
}
const importCounts = computed(() => {
    const m = importResult.value?.matched ?? [];
    return {
        change: m.filter((x) => x.status === 'change').length,
        same: m.filter((x) => x.status === 'same').length,
        protectedIp: m.filter((x) => x.status === 'protected').length,
    };
});
const changes = computed(() => (importResult.value?.matched ?? []).filter((x) => x.status === 'change'));
</script>

<template>
    <div class="page-head">
        <div>
            <h1>Actualizaciones del kiosko</h1>
            <p class="sub">Sube el APK y el servidor lo instala por adb en las unidades, usando su IP de Tailscale. Es lo mismo que <span class="mono">adb connect</span> + <span class="mono">install</span> + <span class="mono">am start</span> a mano.</p>
        </div>
    </div>

    <div v-if="!adb.ready" class="alert error" role="alert">
        El servidor no encuentra <strong>adb</strong> (<span class="mono">{{ adb.path }}</span>). Instala platform-tools en el servidor y pon la ruta completa de <span class="mono">adb.exe</span> en <span class="mono">TELPO_ADB_PATH</span> del <span class="mono">.env</span>; luego corre <span class="mono">php artisan config:clear</span>.
    </div>
    <div v-if="error" class="alert error" role="alert">{{ error }}</div>
    <div v-if="notice" class="alert" role="status">{{ notice }}</div>

    <!-- 1. Subir APK -->
    <div class="card" style="margin-bottom:16px">
        <h2 style="margin:0 0 8px;font-size:16px">1. Subir una versión</h2>
        <p class="sub" style="margin-top:0">Usa el APK de <span class="mono">build\app\outputs\flutter-apk\app-release.apk</span>. Se revisa que sea el de <span class="mono">{{ pkg }}</span>.
            <span :class="limits.php_mb !== null && limits.php_mb < 100 ? '' : 'faint'">Límite de subida de PHP: {{ limits.php_mb === null ? 'sin límite' : limits.php_mb + ' MB' }}.</span></p>
        <div v-if="limits.php_mb !== null && limits.php_mb < 100" class="alert error" role="alert">
            PHP solo deja subir {{ limits.php_mb }} MB. Un APK de Flutter suele pesar más: sube <span class="mono">upload_max_filesize</span> y <span class="mono">post_max_size</span> a 200M en <span class="mono">php.ini</span> y reinicia el servidor.
        </div>
        <div class="filters">
            <div class="field"><label for="vn">Versión</label><input id="vn" type="text" maxlength="40" v-model="form.version_name" placeholder="ej. 6.4.2" /></div>
            <div class="field"><label for="vc">Código (opcional)</label><input id="vc" type="number" min="1" v-model="form.version_code" placeholder="ej. 7" /></div>
            <div class="field"><label for="nt">Notas (opcional)</label><input id="nt" type="text" maxlength="500" v-model="form.notes" placeholder="Qué cambia" /></div>
            <div class="field"><label for="apk">Archivo APK</label><input id="apk" ref="fileInput" type="file" accept=".apk" @change="pickFile" /></div>
            <div class="field"><label>&nbsp;</label><button class="btn" :disabled="uploading" @click="upload">{{ uploading ? `Subiendo ${progress}%` : 'Subir' }}</button></div>
        </div>
        <div v-if="uploading" style="height:6px;background:rgba(127,127,127,.25);border-radius:3px;overflow:hidden;margin-top:8px">
            <div :style="{ width: progress + '%', height: '100%', background: 'currentColor', opacity: .7 }"></div>
        </div>
        <div v-if="uploadError" class="alert error" role="alert">{{ uploadError }}</div>
        <p class="faint" style="margin-bottom:0">El código es el número después del <span class="mono">+</span> en <span class="mono">version</span> del pubspec.yaml. Si lo pones, la web marca como "al día" a las unidades que ya lo tengan.</p>
    </div>

    <!-- 2. Versiones subidas -->
    <div class="card" style="margin-bottom:16px">
        <h2 style="margin:0 0 8px;font-size:16px">2. Versión a instalar</h2>
        <p v-if="loading" class="faint">Cargando…</p>
        <p v-else-if="!updates.length" class="empty">Todavía no hay versiones subidas.</p>
        <div class="table-wrap" v-else>
            <table>
                <thead><tr><th></th><th>Versión</th><th>Archivo</th><th>Tamaño</th><th>Subida</th><th>Notas</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="u in updates" :key="u.id" class="clickable" @click="chooseUpdate(u.id)">
                        <td><input type="radio" name="update" :checked="u.id === selectedId" :aria-label="`Elegir ${u.version_name}`" /></td>
                        <td><strong>{{ u.version_name }}</strong> <span v-if="u.version_code" class="faint">(código {{ u.version_code }})</span>
                            <StatusBadge v-if="u.active_runs" kind="warn" :text="`${u.active_runs} en curso`" /></td>
                        <td class="mono">{{ u.filename }}</td>
                        <td>{{ formatBytes(u.size_bytes) }}</td>
                        <td>{{ timeAgo(u.created_at) }}</td>
                        <td>{{ u.notes || '—' }}</td>
                        <td><button class="btn sm" @click.stop="removeUpdate(u)">Borrar</button></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Programar -->
    <UpdateSchedules :updates="updates" :selected-id="selectedId" />

    <!-- 3. Equipos -->
    <div class="card" v-if="selectedUpdate" style="margin-bottom:16px">
        <h2 style="margin:0 0 8px;font-size:16px">3. Instalar {{ selectedUpdate.version_name }} en los equipos</h2>
        <div class="grid kpis">
            <div class="card kpi"><div class="label">Instaladas</div><div class="value">{{ summary.success ?? 0 }}</div></div>
            <div class="card kpi"><div class="label">En curso</div><div class="value">{{ activeRuns }}</div><div class="hint">En cola o instalando</div></div>
            <div class="card kpi"><div class="label">Con problema</div><div class="value">{{ (summary.failed ?? 0) + (summary.unreachable ?? 0) + (summary.unauthorized ?? 0) }}</div></div>
            <div class="card kpi"><div class="label">Sin IP de Tailscale</div><div class="value">{{ withoutIp }}</div><div class="hint">No se les puede mandar nada</div></div>
        </div>
        <div class="filters">
            <div class="field"><label for="q">Buscar</label><input id="q" type="search" v-model="filters.q" placeholder="Unidad o IP" maxlength="60" /></div>
            <div class="field"><label for="sh">Mostrar</label>
                <select id="sh" v-model="filters.show">
                    <option value="all">Todos</option><option value="missing">Los que faltan</option><option value="failed">Con problema</option><option value="noip">Sin IP</option>
                </select></div>
        </div>
        <div class="actions" style="display:flex;gap:8px;flex-wrap:wrap;margin:8px 0">
            <button class="btn" :disabled="busy || !selected.length || !adb.ready" @click="install('selected')">Instalar en seleccionados ({{ selected.length }})</button>
            <button class="btn" :disabled="busy || !missingCount || !adb.ready" @click="install('missing')">Solo los que faltan ({{ missingCount }})</button>
            <button class="btn" :disabled="busy || !withIp || !adb.ready" @click="install('all')">Instalar en todos ({{ withIp }})</button>
            <button class="btn" :disabled="busy || !failedCount || !adb.ready" @click="install('failed')">Reintentar fallidos ({{ failedCount }})</button>
            <button class="btn sm" v-if="summary.pending" @click="cancelPending">Cancelar pendientes ({{ summary.pending }})</button>
        </div>
        <div v-if="ipError" class="alert error" role="alert">{{ ipError }}</div>
        <div class="table-wrap">
            <table>
                <thead><tr>
                    <th><input type="checkbox" :checked="allChecked" aria-label="Seleccionar todos" @change="toggleAll" /></th>
                    <th>Unidad</th><th>IP de Tailscale</th><th>Versión instalada</th><th>Envío</th>
                </tr></thead>
                <tbody>
                    <tr v-for="d in rows" :key="d.id">
                        <td><input type="checkbox" :value="d.id" v-model="selected" :disabled="!canSelect(d)" :aria-label="`Seleccionar unidad ${d.unit_number}`" /></td>
                        <td><strong>{{ d.unit_number || '—' }}</strong> <span v-if="d.online" class="faint">· en línea</span></td>
                        <td>
                            <template v-if="editingId === d.id">
                                <input type="text" v-model="editValue" maxlength="45" placeholder="100.x.x.x" style="width:140px" @keyup.enter="saveIp(d)" />
                                <button class="btn sm" @click="saveIp(d)">Guardar</button>
                                <button class="btn sm" @click="editingId = ''">×</button>
                            </template>
                            <template v-else>
                                <span class="mono" v-if="d.tailscale_ip">{{ d.tailscale_ip }}</span><span v-else class="faint">Sin IP</span>
                                <button class="btn sm" @click="startEdit(d)">{{ d.tailscale_ip ? 'Cambiar' : 'Poner' }}</button>
                            </template>
                        </td>
                        <td>{{ versionText(d) }} <StatusBadge v-if="isCurrent(d)" kind="ok" text="Al día" /></td>
                        <td>
                            <template v-if="runs[d.id]">
                                <StatusBadge :kind="RUN_STATES[runs[d.id].status][0]" :text="RUN_STATES[runs[d.id].status][1]" />
                                <div class="faint" style="font-size:12px">{{ runs[d.id].message }} <span v-if="runs[d.id].finished_at">· {{ timeAgo(runs[d.id].finished_at) }}</span></div>
                            </template>
                            <span v-else class="faint">—</span>
                        </td>
                    </tr>
                </tbody>
            </table>
            <p v-if="!rows.length" class="empty">Sin equipos para mostrar.</p>
        </div>
    </div>

    <!-- 4. IP desde el CSV de Tailscale -->
    <div class="card">
        <h2 style="margin:0 0 8px;font-size:16px">IP de Tailscale de los equipos</h2>
        <p class="sub" style="margin-top:0">Las unidades con la app nueva reportan su IP solas en cada sincronización. Para las demás, descarga el CSV en Tailscale (<em>Machines → Download CSV</em>) y súbelo: la unidad sale del nombre de la máquina (<span class="mono">132-citrus</span> = unidad 132). Primero ves qué cambiaría.</p>
        <div class="filters">
            <div class="field"><label for="csv">CSV de Tailscale</label><input id="csv" ref="csvInput" type="file" accept=".csv,text/csv" @change="pickCsv" /></div>
            <div class="field"><label>&nbsp;</label><span>
                <button class="btn" :disabled="importing || !csvFile" @click="runImport(false)">Ver qué cambiaría</button>
                <button class="btn" :disabled="importing || !importResult || !importCounts.change" @click="runImport(true)">Aplicar {{ importCounts.change }} cambio(s)</button>
            </span></div>
        </div>
        <div v-if="importError" class="alert error" role="alert">{{ importError }}</div>
        <div v-if="importResult">
            <p>
                <strong>{{ importCounts.change }}</strong> por guardar · {{ importCounts.same }} ya estaban igual<span v-if="importCounts.protectedIp"> · {{ importCounts.protectedIp }} conservan la IP que reportó la Telpo</span>
                · {{ importResult.unmatched.length }} sin equipo en la web · {{ importResult.ambiguous.length }} ambiguos
                · {{ importResult.devices_without_ip }} equipos de la web seguirán sin IP.
            </p>
            <div class="table-wrap" v-if="changes.length">
                <table>
                    <thead><tr><th>Unidad</th><th>Máquina en Tailscale</th><th>IP actual</th><th>IP nueva</th></tr></thead>
                    <tbody><tr v-for="c in changes" :key="c.unit"><td><strong>{{ c.unit }}</strong></td><td class="mono">{{ c.name }}</td><td class="mono">{{ c.current_ip || '—' }}</td><td class="mono">{{ c.ip }}</td></tr></tbody>
                </table>
            </div>
            <details v-if="importResult.unmatched.length || importResult.ambiguous.length" style="margin-top:8px">
                <summary>Ver los que no se pudieron asignar ({{ importResult.unmatched.length + importResult.ambiguous.length }})</summary>
                <ul>
                    <li v-for="u in importResult.unmatched" :key="'u' + u.name"><span class="mono">{{ u.name }}</span> — {{ u.reason }}</li>
                    <li v-for="a in importResult.ambiguous" :key="'a' + a.unit"><span class="mono">{{ a.name }}</span> — {{ a.reason }}</li>
                </ul>
            </details>
        </div>
    </div>
</template>
