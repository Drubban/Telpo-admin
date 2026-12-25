<script setup>
import { ref, onMounted } from 'vue';
import api, { errorMessage } from '../lib/api';

// Volumen general del aviso de tope. Solo afecta al sonido del aviso, no al volumen de la Telpo.
const current = ref(null); // valor guardado en el servidor (null = sin ajuste)
const value = ref(80);
const min = ref(10);
const max = ref(100);
const withOwn = ref(0);
const loading = ref(true);
const saving = ref(false);
const error = ref('');
const notice = ref('');

function apply(data) {
    current.value = data.volume;
    min.value = data.min ?? 10;
    max.value = data.max ?? 100;
    withOwn.value = data.devices_with_own_volume ?? 0;
    if (data.volume !== null) value.value = data.volume;
}

async function load() {
    try {
        const { data } = await api.get('/api/admin/bump-volume');
        apply(data);
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
}

async function save(volume) {
    saving.value = true;
    error.value = '';
    notice.value = '';
    try {
        const { data } = await api.put('/api/admin/bump-volume', { volume });
        apply(data);
        notice.value = volume === null
            ? 'Ajuste quitado: el aviso suena como antes. Llega a las unidades en unos 2 minutos.'
            : `Volumen del aviso: ${volume} %. Llega a las unidades en unos 2 minutos.`;
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        saving.value = false;
    }
}

onMounted(load);
</script>

<template>
    <div class="card" style="margin-bottom:16px">
        <h2 style="margin:0 0 4px;font-size:16px">Volumen del aviso de tope</h2>
        <p class="sub" style="margin-top:0">
            Ajusta solo el sonido del aviso, aparte del volumen general de la Telpo.
            <span class="faint">Al fijar un porcentaje, la app deja el canal de alarma al máximo y baja el aviso a ese porcentaje, así suena igual aunque cambien el volumen.</span>
        </p>
        <p v-if="loading" class="faint">Cargando…</p>
        <template v-else>
            <div class="filters" style="align-items:center">
                <div class="field" style="min-width:260px">
                    <label for="bvol">Volumen: <strong>{{ value }} %</strong></label>
                    <input id="bvol" type="range" :min="min" :max="max" step="5" v-model.number="value" />
                </div>
                <div class="field"><label>&nbsp;</label>
                    <button class="btn primary" :disabled="saving" @click="save(value)">{{ saving ? 'Guardando…' : 'Guardar' }}</button></div>
                <div class="field"><label>&nbsp;</label>
                    <button class="btn" :disabled="saving || current === null" @click="save(null)">Quitar ajuste</button></div>
            </div>
            <p class="faint" style="margin-bottom:0">
                Ahora: <strong>{{ current === null ? 'sin ajuste (suena como antes)' : current + ' %' }}</strong>.
                <span v-if="withOwn"> {{ withOwn }} unidad(es) tienen un volumen propio que manda sobre este (se cambia en Control remoto).</span>
            </p>
        </template>
        <div v-if="error" class="alert error" role="alert">{{ error }}</div>
        <div v-if="notice" class="alert" role="status">{{ notice }}</div>
    </div>
</template>
