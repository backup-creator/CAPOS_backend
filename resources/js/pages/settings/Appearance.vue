<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

import AppearanceTabs from '@/components/AppearanceTabs.vue';
import HeadingSmall from '@/components/HeadingSmall.vue';
import { type BreadcrumbItem } from '@/types';

import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/settings/Layout.vue';

type WorkspaceTheme = { key: string; label: string; premium: boolean };

const props = defineProps<{
    workspaceTheme: string;
    workspaceName: string | null;
    canManageWorkspaceTheme: boolean;
    canUsePremiumThemes: boolean;
    workspaceThemes: WorkspaceTheme[];
}>();

const form = useForm({ theme_key: props.workspaceTheme });
const themeStatus = ref('');

function saveWorkspaceTheme() {
    themeStatus.value = '';
    form.patch('/settings/appearance/theme', {
        preserveScroll: true,
        onSuccess: () => {
            themeStatus.value = 'Business template saved.';
        },
    });
}

const breadcrumbItems: BreadcrumbItem[] = [
    {
        title: 'Appearance settings',
        href: '/settings/appearance',
    },
];
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbItems">
        <Head title="Appearance settings" />

        <SettingsLayout>
            <div class="space-y-8">
                <section class="grid gap-4">
                    <HeadingSmall title="Appearance settings" description="Choose your personal light or dark mode." />
                    <AppearanceTabs />
                </section>

                <section v-if="canManageWorkspaceTheme" class="grid gap-4 rounded-xl border border-border p-4 sm:p-6">
                    <HeadingSmall
                        title="Business template"
                        :description="`Choose the visual theme for ${workspaceName || 'this business'}. It applies across the app and follows your Light/Dark/System setting.`"
                    />

                    <form class="grid gap-3 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-end" @submit.prevent="saveWorkspaceTheme">
                        <label class="grid gap-2 text-sm font-medium">
                            Template
                            <select
                                v-model="form.theme_key"
                                class="min-h-11 rounded-md border border-input bg-background px-3 text-foreground"
                                :disabled="form.processing"
                            >
                                <option
                                    v-for="theme in workspaceThemes"
                                    :key="theme.key"
                                    :value="theme.key"
                                    :disabled="theme.premium && !canUsePremiumThemes"
                                >
                                    {{ theme.label }}{{ theme.premium ? ' · Premium' : ' · Free' }}
                                </option>
                            </select>
                        </label>
                        <button
                            type="submit"
                            class="min-h-11 rounded-md bg-primary px-4 text-sm font-semibold text-primary-foreground disabled:cursor-not-allowed disabled:opacity-50"
                            :disabled="form.processing || !form.isDirty"
                        >
                            {{ form.processing ? 'Saving…' : 'Save template' }}
                        </button>
                    </form>

                    <p v-if="form.errors.theme_key" class="text-sm text-destructive" role="alert">
                        {{ form.errors.theme_key }}
                    </p>
                    <p v-else-if="!canUsePremiumThemes" class="text-sm text-muted-foreground">
                        Premium templates require Cloud Premium.
                        <Link href="/billing" class="font-medium text-primary underline underline-offset-4">View Plan &amp; Billing</Link>
                    </p>
                    <p v-if="themeStatus" class="text-sm text-emerald-700 dark:text-emerald-400" role="status">
                        {{ themeStatus }}
                    </p>
                </section>
                <p v-else-if="workspaceName" class="text-sm text-muted-foreground">
                    Business templates are managed by a business admin.
                </p>
            </div>
        </SettingsLayout>
    </AppLayout>
</template>
