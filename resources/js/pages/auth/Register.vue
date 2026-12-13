<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AuthBase from '@/layouts/AuthLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { Coffee, LoaderCircle, Pill, Scale, Scissors, Store, Utensils } from 'lucide-vue-next';
import { computed, watch, type Component } from 'vue';

type Plan = {
    code: string;
    name: string;
    monthly_price_centavos: number;
    annual_price_centavos: number;
    trial_days: number;
    limits?: { modules?: string[] };
};
type Preset = { label: string; description: string; icon: string; modules: string[] };
const props = withDefaults(
    defineProps<{
        saasPlans?: Plan[] | null;
        selectedPlanCode?: string | null;
        selectedBusinessType?: string | null;
        presets?: Record<string, Preset> | null;
    }>(),
    {
        saasPlans: () => [],
        selectedPlanCode: 'starter_free',
        selectedBusinessType: 'retail',
        presets: () => ({}),
    },
);
const saasPlans = Array.isArray(props.saasPlans) ? props.saasPlans : [];
const presets = props.presets && typeof props.presets === 'object' ? props.presets : {};
const selectedPlanCode =
    typeof props.selectedPlanCode === 'string' ? props.selectedPlanCode : 'starter_free';
const icons: Record<string, Component> = { Store, Coffee, Utensils, Pill, Scissors, Scale };
const presetEntries = Object.entries(presets);
const form = useForm({
    organization_name: '',
    store_name: '',
    owner_name: '',
    email: '',
    password: '',
    password_confirmation: '',
    plan_code: saasPlans.some((plan) => plan.code === selectedPlanCode)
        ? selectedPlanCode
        : 'starter_free',
    store_mode: props.selectedBusinessType ?? 'retail',
    terms_accepted: false,
    website: '',
});
const availableModules = computed(() => {
    const modules = saasPlans.find((plan) => plan.code === form.plan_code)?.limits?.modules;

    return Array.isArray(modules) ? modules : [];
});
const peso = (centavos: number) => new Intl.NumberFormat('en-PH', {
    style: 'currency',
    currency: 'PHP',
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
}).format(centavos / 100);

function presetAvailable(mode: string) {
    const modules = presets[mode]?.modules;

    return (Array.isArray(modules) ? modules : [mode]).every((module) => availableModules.value.includes(module));
}

function choosePreset(mode: string) {
    if (presetAvailable(mode)) form.store_mode = mode;
}

watch(() => form.plan_code, () => {
    if (!presetAvailable(form.store_mode)) form.store_mode = 'retail';
});

function submit() {
    form.post(route('register'), {
        onFinish: () => form.reset('password', 'password_confirmation'),
    });
}
</script>

<template>
    <AuthBase title="Start your workspace" description="Create an organization, add its first store, and choose a Cloud subscription">
        <Head title="Create your CA-POS workspace" />

        <form class="flex flex-col gap-6" @submit.prevent="submit">
            <div class="grid gap-5">
                <div class="grid gap-2">
                    <Label for="organization_name">Organization name</Label>
                    <Input id="organization_name" v-model="form.organization_name" required autocomplete="organization" placeholder="My organization" />
                    <InputError :message="form.errors.organization_name" />
                </div>
                <div class="grid gap-2">
                    <Label for="store_name">First store name</Label>
                    <Input id="store_name" v-model="form.store_name" required autocomplete="organization" placeholder="Main branch" />
                    <InputError :message="form.errors.store_name" />
                </div>
                <div class="grid gap-2">
                    <Label for="owner_name">Owner name</Label>
                    <Input id="owner_name" v-model="form.owner_name" required autocomplete="name" placeholder="Full name" />
                    <InputError :message="form.errors.owner_name" />
                </div>
                <div class="grid gap-2">
                    <Label for="email">Email address</Label>
                    <Input id="email" v-model="form.email" type="email" required autocomplete="email" placeholder="email@example.com" />
                    <InputError :message="form.errors.email" />
                </div>
                <section class="space-y-3">
                    <div>
                        <h2 class="text-sm font-medium">Choose a business type</h2>
                        <p class="text-xs text-muted-foreground">We’ll set up the first store for the way your business works.</p>
                    </div>
                    <div class="grid gap-2 sm:grid-cols-2">
                        <button
                            v-for="[mode, preset] in presetEntries"
                            :key="mode"
                            type="button"
                            class="min-h-24 rounded-lg border p-3 text-left hover:border-primary disabled:cursor-not-allowed disabled:opacity-50"
                            :class="form.store_mode === mode ? 'border-primary bg-primary/5 ring-1 ring-primary' : ''"
                            :disabled="!presetAvailable(mode)"
                            @click="choosePreset(mode)"
                        >
                            <component :is="icons[preset.icon]" class="mb-2 size-5 text-primary" aria-hidden="true" />
                            <span class="block text-sm font-medium">{{ preset.label }}</span>
                            <span class="mt-1 block text-xs text-muted-foreground">{{ preset.description }}</span>
                            <span v-if="!presetAvailable(mode)" class="mt-2 block text-xs font-medium text-amber-700">Requires a higher plan</span>
                        </button>
                    </div>
                    <InputError :message="form.errors.store_mode" />
                </section>
                <div class="grid gap-2">
                    <Label for="plan_code">Starting plan</Label>
                    <p class="text-xs text-muted-foreground">
                        These are Cloud workspace subscriptions. Standalone Offline Edition licensing is separate.
                    </p>
                    <select id="plan_code" v-model="form.plan_code" required class="min-h-11 rounded-md border bg-background px-3">
                        <option v-for="plan in saasPlans" :key="plan.code" :value="plan.code">
                            {{ plan.name }} — {{ peso(plan.monthly_price_centavos) }}/month{{ plan.trial_days ? ` · ${plan.trial_days}-day free trial` : '' }}
                        </option>
                    </select>
                    <InputError :message="form.errors.plan_code" />
                </div>
                <div class="grid gap-2">
                    <Label for="password">Password</Label>
                    <Input id="password" v-model="form.password" type="password" required autocomplete="new-password" />
                    <InputError :message="form.errors.password" />
                </div>
                <div class="grid gap-2">
                    <Label for="password_confirmation">Confirm password</Label>
                    <Input id="password_confirmation" v-model="form.password_confirmation" type="password" required autocomplete="new-password" />
                    <InputError :message="form.errors.password_confirmation" />
                </div>
                <div class="absolute -left-[10000px] h-px w-px overflow-hidden" aria-hidden="true">
                    <Label for="website">Leave this field empty</Label>
                    <Input id="website" v-model="form.website" tabindex="-1" autocomplete="off" />
                </div>
                <label class="flex items-start gap-3 text-sm leading-6">
                    <input v-model="form.terms_accepted" type="checkbox" required class="mt-1 size-4 rounded border">
                    <span>
                        I agree to the <Link href="/legal/terms" class="font-medium underline underline-offset-2">Terms of Service</Link>
                        and acknowledge the <Link href="/legal/privacy" class="font-medium underline underline-offset-2">Privacy Notice</Link>.
                    </span>
                </label>
                <InputError :message="form.errors.terms_accepted" />
                <Button type="submit" class="w-full" :disabled="form.processing || !form.terms_accepted">
                    <LoaderCircle v-if="form.processing" class="h-4 w-4 animate-spin" />
                    Create account
                </Button>
            </div>
            <div class="text-center text-sm text-muted-foreground">
                Already have an account? <Link :href="route('login')" class="underline underline-offset-4">Log in</Link>
            </div>
        </form>
    </AuthBase>
</template>
