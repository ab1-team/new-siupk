<script setup>
defineOptions({ inheritAttrs: false });

import { useId } from 'vue';
import { defaultPlaceholder } from '../composables/usePlaceholderText';
import AppIcon from './AppIcon.vue';
import AppTooltip from './AppTooltip.vue';

const model = defineModel({ type: [String, Number], default: '' });
const props = defineProps({
    id: { type: String, default: null },
    label: { type: String, required: true },
    type: { type: String, default: 'text' },
    icon: { type: String, default: null },
    error: { type: String, default: null },
    hint: { type: String, default: null },
    placeholder: { type: String, default: null },
    readonly: { type: Boolean, default: false },
    disabled: { type: Boolean, default: false },
    hideLabel: { type: Boolean, default: false },
    tooltip: { type: String, default: null },
    size: { type: String, default: 'default', validator: (v) => ['default', 'compact'].includes(v) },
});

const generatedId = useId();
const inputId = props.id || generatedId;
</script>

<template>
    <div class="min-w-0 space-y-1.5">
        <div v-if="!hideLabel" class="flex items-center gap-1.5 ml-1">
            <label :for="inputId" :class="['block text-sm font-medium', disabled ? 'text-on-surface-variant' : 'text-primary']">{{ label }}</label>
            <AppTooltip v-if="tooltip" :id="`${inputId}-tooltip`" :text="tooltip" />
        </div>
        <label v-else :for="inputId" class="sr-only">{{ label }}</label>
        <div class="relative">
            <AppIcon v-if="icon" :name="icon" class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-base leading-none text-outline" />
            <input
                :id="inputId"
                v-model="model"
                :type="type"
                :aria-invalid="Boolean(error)"
                :aria-describedby="[
                    error && `${inputId}-error`,
                    tooltip && `${inputId}-tooltip`
                ].filter(Boolean).join(' ') || undefined"
                :readonly="readonly"
                :disabled="disabled"
                :placeholder="(readonly || disabled) ? undefined : (placeholder ?? defaultPlaceholder('input', label))"
                :class="[
                    'h-10 rounded-lg px-3 text-sm',
                    'min-w-0 w-full border bg-surface-container-lowest text-primary transition placeholder:text-outline focus:border-primary-container focus:ring-2 focus:ring-primary-container/10 focus:outline-none read-only:cursor-default read-only:bg-surface-container-low read-only:text-on-surface-variant disabled:cursor-not-allowed disabled:bg-surface-container-low disabled:text-on-surface-variant disabled:opacity-70',
                    icon ? 'pl-9' : '',
                    $slots.trailing ? 'pr-10' : '',
                    error ? 'border-error' : 'border-outline-variant',
                ]"
                v-bind="$attrs"
            >
            <div v-if="$slots.trailing" class="absolute right-1.5 top-1/2 flex h-8 -translate-y-1/2 items-center justify-center">
                <slot name="trailing" />
            </div>
        </div>
        <p v-if="error" :id="`${inputId}-error`" class="ml-1 text-sm text-error">{{ error }}</p>
    </div>
</template>
