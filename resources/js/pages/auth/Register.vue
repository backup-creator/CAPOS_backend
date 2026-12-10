<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import TextLink from '@/components/TextLink.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AuthBase from '@/layouts/AuthLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { Coffee, LoaderCircle, Pill, Scale, Scissors, Store, Utensils } from 'lucide-vue-next';
import { computed, watch, type Component } from 'vue';

type Plan = { slug: string; name: string; monthly_price: string; trial_days: number; available_modules: string[] };
type Preset = { label: string; description: string; icon: string; modules: string[] };
const props = defineProps<{ plans: Plan[]; selectedPlan: string; selectedBusinessType: string; presets: Record<string, Preset> }>();
const icons: Record<string, Component> = { Store, Coffee, Utensils, Pill, Scissors, Scale };
const presetEntries = Object.entries(props.presets);
const form = useForm({
    store_name: '',
    name: '',
    email: '',
    password: '',
    password_confirmation: '',
    plan: props.plans.some((plan) => plan.slug === props.selectedPlan) ? props.selectedPlan : 'free',
    store_mode: props.selectedBusinessType,
    website: '',
});
const activePlan = computed(() => props.plans.find((plan) => plan.slug === form.plan));
const availableModules = computed(() => activePlan.value?.available_modules ?? []);
function presetAvailable(mode: string) {
    return (props.presets[mode]?.modules ?? [mode]).every((module) => availableModules.value.includes(module));
}
function choosePreset(mode: string) {
    if (presetAvailable(mode)) form.store_mode = mode;
}
watch(() => form.plan, () => {
    if (!presetAvailable(form.store_mode)) form.store_mode = 'retail';
});

const submit = () => {
    form.post(route('register'), {
        onFinish: () => form.reset('password', 'password_confirmation'),
    });
};
</script>

<template>
    <AuthBase title="Start your workspace" description="Create a store workspace and choose a plan">
        <Head title="Create your POS workspace" />

        <form @submit.prevent="submit" class="flex flex-col gap-6">
            <div class="grid gap-6">
                <div class="grid gap-2">
                    <Label for="store_name">Business name</Label>
                    <Input id="store_name" type="text" required autofocus autocomplete="organization" v-model="form.store_name" placeholder="My business" />
                    <InputError :message="form.errors.store_name" />
                </div>
                <section class="space-y-3">
                    <div><h2 class="text-sm font-medium">Choose your business type</h2><p class="text-xs text-muted-foreground">We’ll set up the POS for the way your store works.</p></div>
                    <div class="grid gap-2 sm:grid-cols-2">
                        <button v-for="[mode, preset] in presetEntries" :key="mode" type="button" class="min-h-24 rounded-lg border p-3 text-left hover:border-primary disabled:cursor-not-allowed disabled:opacity-50" :class="form.store_mode === mode ? 'border-primary bg-primary/5 ring-1 ring-primary' : ''" :disabled="!presetAvailable(mode)" @click="choosePreset(mode)">
                            <component :is="icons[preset.icon]" class="mb-2 size-5 text-primary" aria-hidden="true" />
                            <span class="block text-sm font-medium">{{ preset.label }}</span>
                            <span class="mt-1 block text-xs text-muted-foreground">{{ preset.description }}</span>
                            <span v-if="!presetAvailable(mode)" class="mt-2 block text-xs font-medium text-amber-700">Requires a higher plan</span>
                        </button>
                    </div>
                    <InputError :message="form.errors.store_mode" />
                </section>
                <div class="grid gap-2">
                    <Label for="name">Name</Label>
                    <Input id="name" type="text" required tabindex="1" autocomplete="name" v-model="form.name" placeholder="Full name" />
                    <InputError :message="form.errors.name" />
                </div>

                <div class="grid gap-2">
                    <Label for="email">Email address</Label>
                    <Input id="email" type="email" required tabindex="2" autocomplete="email" v-model="form.email" placeholder="email@example.com" />
                    <InputError :message="form.errors.email" />
                </div>

                <div class="grid gap-2">
                    <Label for="plan">Plan</Label>
                    <select id="plan" v-model="form.plan" class="rounded-md border bg-background px-3 py-2">
                        <option v-for="plan in plans" :key="plan.slug" :value="plan.slug">
                            {{ plan.name }} — ₱{{ Number(plan.monthly_price).toLocaleString() }}/month{{ plan.trial_days ? ` · ${plan.trial_days}-day trial` : '' }}
                        </option>
                    </select>
                    <InputError :message="form.errors.plan" />
                </div>
                <div class="absolute -left-[10000px] h-px w-px overflow-hidden" aria-hidden="true">
                    <Label for="website">Leave this field empty</Label>
                    <Input id="website" v-model="form.website" tabindex="-1" autocomplete="off" />
                </div>

                <div class="grid gap-2">
                    <Label for="password">Password</Label>
                    <Input
                        id="password"
                        type="password"
                        required
                        tabindex="3"
                        autocomplete="new-password"
                        v-model="form.password"
                        placeholder="Password"
                    />
                    <InputError :message="form.errors.password" />
                </div>

                <div class="grid gap-2">
                    <Label for="password_confirmation">Confirm password</Label>
                    <Input
                        id="password_confirmation"
                        type="password"
                        required
                        tabindex="4"
                        autocomplete="new-password"
                        v-model="form.password_confirmation"
                        placeholder="Confirm password"
                    />
                    <InputError :message="form.errors.password_confirmation" />
                </div>

                <Button type="submit" class="mt-2 w-full" tabindex="5" :disabled="form.processing">
                    <LoaderCircle v-if="form.processing" class="h-4 w-4 animate-spin" />
                    Create account
                </Button>
            </div>

            <div class="text-center text-sm text-muted-foreground">
                Already have an account?
                <TextLink :href="route('login')" class="underline underline-offset-4" :tabindex="6">Log in</TextLink>
            </div>
        </form>
    </AuthBase>
</template>
