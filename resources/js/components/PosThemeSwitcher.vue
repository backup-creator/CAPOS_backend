<script setup lang="ts">
const themes = [
    { key: 'default', label: 'Default / Store Brand' },
    { key: 'cafe', label: 'Café Coffee & Cream' },
    { key: 'fast-food', label: 'Fast Food Red & Yellow' },
    { key: 'fresh', label: 'Fresh Green' },
    { key: 'orange', label: 'Modern Orange' },
    { key: 'dark', label: 'Minimal Dark' },
] as const;

const props = defineProps<{ modelValue: string }>();
const emit = defineEmits<{ 'update:modelValue': [value: string] }>();
</script>

<template>
    <label class="grid gap-1.5 text-sm font-medium">
        Color theme
        <select
            :value="props.modelValue"
            class="min-h-12 rounded-xl border border-[var(--pos-border)] bg-[var(--pos-surface)] px-3 text-[var(--pos-text)]"
            @change="emit('update:modelValue', ($event.target as HTMLSelectElement).value)"
        >
            <option v-for="theme in themes" :key="theme.key" :value="theme.key">{{ theme.label }}</option>
        </select>
    </label>
</template>
