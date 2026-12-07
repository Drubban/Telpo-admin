import { reactive, ref, watch, onMounted, onBeforeUnmount } from 'vue';
import api, { errorMessage } from './api';
import { debounce } from './format';

/**
 * Lista paginada con filtros. Al cambiar un filtro vuelve a la pagina 1; el buscador espera 300 ms.
 * Si llegan respuestas fuera de orden se descartan las viejas.
 *
 * options.refreshMs: cada cuantos milisegundos se vuelve a pedir la pagina actual en silencio (sin
 * mostrar "cargando" ni perder filtros ni pagina). Se pausa con la pestana oculta y se pone al dia
 * en cuanto vuelve a verse. Sin esta opcion no se refresca solo.
 */
export function useList(url, defaults = {}, options = {}) {
    const filters = reactive({ ...defaults });
    const page = ref(1);
    const rows = ref([]);
    const meta = ref(null);
    const extra = ref({});
    const loading = ref(true);
    const error = ref('');
    const updatedAt = ref(null);
    const refreshMs = Number(options.refreshMs) || 0;
    let ticket = 0;
    let alive = true;
    let timer = null;

    function params() {
        const p = { page: page.value };
        for (const [k, v] of Object.entries(filters)) {
            if (v !== '' && v !== null && v !== undefined) p[k] = v;
        }
        return p;
    }

    async function run(silent) {
        const mine = ++ticket;
        if (!silent) {
            loading.value = true;
            error.value = '';
        }
        try {
            const { data } = await api.get(url, { params: params() });
            if (!alive || mine !== ticket) return;
            rows.value = data.data ?? [];
            meta.value = data.meta ?? null;
            const { data: _d, meta: _m, links: _l, ...rest } = data;
            extra.value = rest;
            updatedAt.value = new Date();
            error.value = '';
        } catch (e) {
            // Un refresco automatico que falla no borra lo que ya se ve: el siguiente reintenta solo.
            if (!alive || mine !== ticket || silent) return;
            error.value = errorMessage(e, 'No se pudo cargar la información.');
        } finally {
            if (!silent && alive && mine === ticket) loading.value = false;
        }
    }

    // Se envuelven para que `@click="load"` no pase el evento como argumento.
    const load = () => run(false);
    const refresh = () => run(true);

    const reloadFromStart = () => { page.value = 1; load(); };
    const reloadDebounced = debounce(reloadFromStart, 300);

    watch(() => filters.q, reloadDebounced);
    for (const key of Object.keys(defaults)) {
        if (key !== 'q') watch(() => filters[key], reloadFromStart);
    }

    function setPage(p) { page.value = p; load(); }
    function reset() { Object.assign(filters, defaults); }

    function onVisible() {
        if (document.hidden || !refreshMs || !updatedAt.value) return;
        if (Date.now() - updatedAt.value.getTime() >= refreshMs) refresh();
    }

    onMounted(() => {
        load();
        if (refreshMs) {
            timer = setInterval(() => { if (!document.hidden) refresh(); }, refreshMs);
            document.addEventListener('visibilitychange', onVisible);
        }
    });
    onBeforeUnmount(() => {
        alive = false;
        clearInterval(timer);
        document.removeEventListener('visibilitychange', onVisible);
    });

    return { filters, page, rows, meta, extra, loading, error, updatedAt, load, refresh, setPage, reset };
}
