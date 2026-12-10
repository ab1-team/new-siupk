<script setup>
defineOptions({ inheritAttrs: false });

import { useId } from 'vue';
import { defaultPlaceholder } from '../composables/usePlaceholderText';
import AppIcon from './AppIcon.vue';

const model = defineModel({ type: String, default: '' });
const props = defineProps({
    id: { type: String, default: null },
    label: { type: String, required: true },
    icon: { type: String, default: null },
    error: { type: String, default: null },
    hint: { type: String, default: null },
    placeholder: { type: String, default: null },
    readonly: { type: Boolean, default: false },
});

const inputId = props.id || useId();
</script>

<template>
    <div class="min-w-0 space-y-1.5">
        <div class="ml-1 flex items-center gap-1.5">
            <label :for="inputId" class="block text-sm font-medium text-primary">{{ label }}</label>
        </div>
        <div class="relative">
            <AppIcon v-if="icon" :name="icon" class="pointer-events-none absolute left-3.5 top-3 text-lg text-outline" />
            <textarea
                :id="inputId"
                v-model="model"
                :aria-invalid="Boolean(error)"
                :aria-describedby="error ? `${inputId}-error` : undefined"
                :readonly="readonly"
                :placeholder="readonly ? undefined : (placeholder ?? defaultPlaceholder('textarea', label))"
                class="min-h-24 w-full min-w-0 resize-y rounded-lg border bg-surface-container-lowest px-3 py-2.5 text-sm text-primary transition placeholder:text-outline focus:border-primary-container focus:ring-2 focus:ring-primary-container/10 focus:outline-none read-only:cursor-default read-only:bg-surface-container-low read-only:text-on-surface-variant"
                :class="[icon && 'pl-10', error ? 'border-error' : 'border-outline-variant']"
                v-bind="$attrs"
            />
        </div>
        <p v-if="error" :id="`${inputId}-error`" class="ml-1 text-sm text-error">{{ error }}</p>
    </div>
</template>
