<script setup lang="ts">
import AppLogoIcon from '@/components/AppLogoIcon.vue';
</script>

<template>
    <div class="flex min-w-0 flex-1 items-center gap-2">
        <span class="grid size-9 shrink-0 place-items-center rounded-xl bg-sidebar-primary text-sidebar-primary-foreground shadow-sm">
            <AppLogoIcon class="size-5" />
        </span>
        <span class="grid min-w-0 flex-1 text-left leading-tight group-data-[collapsible=icon]:hidden">
            <span class="truncate text-sm font-extrabold tracking-tight">CA-POS</span>
            <span class="mt-0.5 truncate text-[9px] font-semibold uppercase tracking-[0.14em] text-sidebar-foreground/65"> Tindahan operations </span>
        </span>
    </div>
</template>
