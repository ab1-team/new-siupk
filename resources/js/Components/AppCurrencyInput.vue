<script setup>
defineOptions({ inheritAttrs: false });

import { ref, useId, watch } from 'vue';
import { defaultPlaceholder } from '../composables/usePlaceholderText';
import AppIcon from './AppIcon.vue';
import AppTooltip from './AppTooltip.vue';

const model = defineModel({ type: [String, Number], default: '' });
const props = defineProps({
    id: { type: String, default: null },
    label: { type: String, required: true },
    icon: { type: String, default: 'payments' },
    error: { type: String, default: null },
    hint: { type: String, default: null },
    placeholder: { type: String, default: null },
    readonly: { type: Boolean, default: false },
    showStepper: { type: Boolean, default: true },
    hideLabel: { type: Boolean, default: false },
    tooltip: { type: String, default: null },
    min: { type: Number, default: null },
    max: { type: Number, default: null },
    step: { type: Number, default: 1000 },
    allowDecimal: { type: Boolean, default: true },
    maxDecimals: { type: Number, default: 2 },
});

const generatedId = useId();
const inputId = props.id || generatedId;
const focused = ref(false);
const displayValue = ref('');

function formatCurrency(val) {
    if (val === null || val === undefined || val === '') return '';

    let str = String(val).trim();
    let negative = false;

    if (str.startsWith('-')) {
        negative = true;
        str = str.slice(1);
    } else if (typeof val === 'number' && val < 0) {
        negative = true;
    }

    // Number primitive dari JS native (mis. backend kirim 100000.5) → "100000.5".
    // Titik di sini = desimal JS, bukan ribuan. Normalisasi: kalau Number, kita
    // eksplisit tentukan format — integer tanpa desimal suffix, desimal dengan
    // koma (preserve digit count as-is, truncate ke maxDecimals kalau overflow).
    if (typeof val === 'number' && Number.isFinite(val)) {
        if (props.allowDecimal && !Number.isInteger(val)) {
            // Preserve digit count original (jangan pad ke maxDecimals). Pakai
            // String(val) untuk dapat representasi natural — mis. 100000.5 →
            // "100000.5", bukan "100000.50".
            str = String(val).replace('.', ',');
        } else {
            str = String(Math.trunc(val));
        }
    }

    // id-ID invariant: koma = desimal, titik = ribuan. Pisah via koma pertama.
    const firstComma = str.indexOf(',');
    let intPartRaw;
    let decPartRaw;

    if (firstComma >= 0) {
        intPartRaw = str.substring(0, firstComma);
        decPartRaw = str.substring(firstComma + 1);
    } else {
        intPartRaw = str;
        decPartRaw = '';
    }

    // Bersihkan: intPart — hanya digit (titik ribuan auto-strip).
    const intDigits = intPartRaw.replace(/\D/g, '');
    // Bersihkan: decPart — hanya digit (koma tambahan diabaikan — user error).
    const decDigits = decPartRaw.replace(/\D/g, '');

    if (intDigits === '' && decDigits === '') return negative ? '-' : '';

    const formattedInt = intDigits
        ? Number(intDigits).toLocaleString('id-ID')
        : '0';

    if (props.allowDecimal && decDigits !== '') {
        const slicedDec = decDigits.slice(0, props.maxDecimals);
        return `${negative ? '-' : ''}${formattedInt},${slicedDec}`;
    }

    return `${negative ? '-' : ''}${formattedInt}`;
}

function parseToNumber(val) {
    if (val === null || val === undefined || val === '') return null;
    let str = String(val).trim();
    let negative = false;

    if (str.startsWith('-')) {
        negative = true;
        str = str.slice(1);
    }

    // id-ID invariant: koma = desimal, titik = ribuan. Pisah via koma pertama.
    const firstComma = str.indexOf(',');
    let intRaw;
    let decRaw;

    if (firstComma >= 0) {
        intRaw = str.substring(0, firstComma);
        decRaw = str.substring(firstComma + 1);
    } else {
        intRaw = str;
        decRaw = '';
    }

    // Strip semua non-digit. Titik ribuan di intRaw otomatis hilang.
    const intDigits = intRaw.replace(/\D/g, '');
    const decDigits = decRaw.replace(/\D/g, '');

    if (intDigits === '' && decDigits === '') return null;

    const intNum = intDigits === '' ? 0 : parseInt(intDigits, 10);
    if (decDigits === '') return intNum;

    // Truncate ke maxDecimals, preserve nilai desimal via integer division.
    const slicedDec = decDigits.slice(0, props.maxDecimals);
    if (slicedDec === '') return intNum;

    const fractionValue = parseInt(slicedDec, 10);
    const divisor = Math.pow(10, slicedDec.length);

    const value = intNum + fractionValue / divisor;

    return negative ? -value : value;
}

watch(model, (newVal) => {
    const currentNum = parseToNumber(displayValue.value);
    const modelNum = typeof newVal === 'number' ? newVal : parseToNumber(newVal);

    if (!focused.value || currentNum !== modelNum) {
        displayValue.value = formatCurrency(newVal);
    }
}, { immediate: true });

function onInput(event) {
    let raw = event.target.value;

    if (raw === '') {
        displayValue.value = '';
        model.value = '';
        return;
    }

    const isTypingDecimal = props.allowDecimal && (raw.endsWith(',') || raw.endsWith('.'));

    let formatted = formatCurrency(raw);

    if (isTypingDecimal && !formatted.includes(',')) {
        formatted += ',';
    }

    displayValue.value = formatted;
    const num = parseToNumber(formatted);
    model.value = num ?? '';
}

function onFocus(event) {
    focused.value = true;
    if (!displayValue.value || displayValue.value === '0') {
        event.target.select();
    }
}

function onBlur() {
    focused.value = false;
    const num = parseToNumber(displayValue.value);

    if (num === null) {
        model.value = '';
        displayValue.value = '';
        return;
    }

    let finalNum = num;
    if (props.min !== null && finalNum >= 0 && finalNum < props.min) finalNum = props.min;
    if (props.max !== null && finalNum > props.max) finalNum = props.max;

    model.value = finalNum;
    displayValue.value = formatCurrency(finalNum);
}

watch(model, () => {
    const number = parseToNumber(model.value);
    if (number !== null && number >= 0 && props.min !== null && number < props.min) model.value = props.min;
});
</script>

<template>
    <div class="min-w-0 space-y-1.5">
        <div v-if="!hideLabel" class="ml-1 flex items-center gap-1.5">
            <label :for="inputId" class="block text-sm font-medium text-primary">{{ label }}</label>
            <AppTooltip v-if="tooltip" :id="`${inputId}-tooltip`" :text="tooltip" />
        </div>
        <label v-else :for="inputId" class="sr-only">{{ label }}</label>
        <div class="relative">
            <AppIcon v-if="icon" :name="icon" class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-base text-outline" />
            <input
                :id="inputId"
                :value="displayValue"
                inputmode="decimal"
                :aria-invalid="Boolean(error)"
                :aria-describedby="[
                    error && `${inputId}-error`,
                    tooltip && `${inputId}-tooltip`
                ].filter(Boolean).join(' ') || undefined"
                :readonly="readonly"
                :placeholder="readonly ? undefined : (placeholder ?? defaultPlaceholder('currency', label))"
                class="h-10 w-full min-w-0 rounded-lg border bg-surface-container-lowest px-3 text-sm text-primary transition placeholder:text-outline focus:border-primary-container focus:ring-2 focus:ring-primary-container/10 focus:outline-none read-only:cursor-default read-only:bg-surface-container-low read-only:text-on-surface-variant"
                :class="[error ? 'border-error' : 'border-outline-variant', icon && 'pl-10']"
                v-bind="$attrs"
                @input="onInput"
                @focus="onFocus"
                @blur="onBlur"
            >
        </div>
        <p v-if="error" :id="`${inputId}-error`" class="ml-1 text-sm text-error">{{ error }}</p>
    </div>
</template>
