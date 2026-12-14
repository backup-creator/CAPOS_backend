<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import MarketingLayout from '@/layouts/MarketingLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { Coffee, Eye, EyeOff, LoaderCircle, Pill, Scale, Scissors, Sparkles, Store, Utensils } from 'lucide-vue-next';
import { computed, ref, watch, type Component } from 'vue';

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
const selectedPlanCode = typeof props.selectedPlanCode === 'string' ? props.selectedPlanCode : 'starter_free';
const icons: Record<string, Component> = { Store, Coffee, Utensils, Pill, Scissors, Scale };
const presetEntries = Object.entries(presets);
const form = useForm({
    organization_name: '',
    store_name: '',
    owner_name: '',
    email: '',
    password: '',
    password_confirmation: '',
    plan_code: saasPlans.some((plan) => plan.code === selectedPlanCode) ? selectedPlanCode : 'starter_free',
    store_mode: props.selectedBusinessType ?? 'retail',
    terms_accepted: false,
    website: '',
});
const showPassword = ref(false);
const showPasswordConfirmation = ref(false);
const availableModules = computed(() => {
    const modules = saasPlans.find((plan) => plan.code === form.plan_code)?.limits?.modules;

    return Array.isArray(modules) ? modules : [];
});
const peso = (centavos: number) =>
    new Intl.NumberFormat('en-PH', {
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

function secureRandomIndex(max: number): number {
    const range = 0x1_0000_0000;
    const limit = range - (range % max);
    const randomValues = new Uint32Array(1);
    let value: number;

    do {
        crypto.getRandomValues(randomValues);
        const randomValue = randomValues[0];
        if (randomValue === undefined) throw new Error('Unable to generate a secure password.');
        value = randomValue;
    } while (value >= limit);

    return value % max;
}

function suggestStrongPassword() {
    const characterSets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnopqrstuvwxyz', '23456789', '!@#$%&*+-=?'];
    const characters = characterSets.map((set) => set.charAt(secureRandomIndex(set.length)));
    const allCharacters = characterSets.join('');

    while (characters.length < 20) {
        characters.push(allCharacters.charAt(secureRandomIndex(allCharacters.length)));
    }

    for (let index = characters.length - 1; index > 0; index--) {
        const swapIndex = secureRandomIndex(index + 1);
        [characters[index], characters[swapIndex]] = [characters[swapIndex]!, characters[index]!];
    }

    const password = characters.join('');
    form.password = password;
    form.password_confirmation = password;
    form.clearErrors('password', 'password_confirmation');
    showPassword.value = true;
    showPasswordConfirmation.value = true;
}

watch(
    () => form.plan_code,
    () => {
        if (!presetAvailable(form.store_mode)) form.store_mode = 'retail';
    },
);

function submit() {
    form.post(route('register'), {
        onFinish: () => form.reset('password', 'password_confirmation'),
    });
}
</script>

<template>
    <Head title="Create your CA-POS workspace" />

    <MarketingLayout>
        <main class="overflow-hidden bg-[#f7f2e8] text-[#1c3025]">
            <section class="relative isolate overflow-hidden bg-[#153c2c] text-[#fffdf6]">
                <div class="pointer-events-none absolute -right-32 -top-40 size-[30rem] rounded-full border border-white/10"></div>
                <div class="pointer-events-none absolute -right-12 -top-20 size-[22rem] rounded-full border border-white/10"></div>

                <div class="relative mx-auto grid max-w-7xl items-start gap-10 px-5 py-10 lg:grid-cols-[0.8fr_1.2fr] lg:gap-16 lg:py-14">
                    <div class="max-w-xl lg:sticky lg:top-28">
                        <p
                            class="inline-flex items-center gap-2 rounded-full border border-white/20 bg-white/10 px-3 py-1.5 text-xs font-semibold uppercase tracking-[0.16em] text-[#f9c869]"
                        >
                            <span class="size-2 rounded-full bg-[#f9c869]"></span>
                            CA-POS · Built for local stores
                        </p>
                        <h1 class="mt-6 text-4xl font-black leading-tight tracking-[-0.045em] sm:text-5xl">
                            Start with one store.
                            <span class="mt-1 block text-[#f9c869]">Grow at your pace.</span>
                        </h1>
                        <p class="mt-5 max-w-lg text-base leading-7 text-white/75 sm:text-lg">
                            Set up your workspace, choose the way your business runs, and get your first store ready for everyday operations.
                        </p>
                        <div class="mt-8 grid gap-3 text-sm font-semibold text-white/85">
                            <span class="rounded-xl border border-white/20 bg-white/[0.08] px-4 py-3">Choose a plan that fits your store</span>
                            <span class="rounded-xl border border-white/20 bg-white/[0.08] px-4 py-3">Switch business type as your needs grow</span>
                            <span class="rounded-xl border border-white/20 bg-white/[0.08] px-4 py-3"
                                >Keep sales, inventory, and shifts connected</span
                            >
                        </div>
                    </div>

                    <section
                        class="mx-auto w-full max-w-3xl rounded-[1.75rem] border border-[#e7e0d2] bg-[#fffdf7] p-6 text-[#1c3025] shadow-[0_24px_70px_rgba(0,0,0,0.28)] sm:p-9"
                        aria-labelledby="signup-heading"
                    >
                        <div class="mb-7">
                            <span class="mb-5 grid size-11 place-items-center rounded-xl bg-[#153c2c] text-[#f9c869]">
                                <Store class="size-5" aria-hidden="true" />
                            </span>
                            <h2 id="signup-heading" class="text-2xl font-black tracking-tight sm:text-3xl">Create your workspace</h2>
                            <p class="mt-2 text-sm leading-6 text-[#657365]">Add your organization and first store to get started.</p>
                        </div>

                        <form class="flex flex-col gap-6" @submit.prevent="submit">
                            <div class="grid gap-5 sm:grid-cols-2">
                                <div class="grid gap-2">
                                    <Label for="organization_name" class="font-semibold text-[#36513f]">Organization name</Label>
                                    <Input
                                        id="organization_name"
                                        v-model="form.organization_name"
                                        required
                                        autocomplete="organization"
                                        placeholder="My organization"
                                        :aria-invalid="Boolean(form.errors.organization_name)"
                                        class="h-12 border-[#ddd5c7] bg-white text-[#1c3025] placeholder:text-[#899288] focus-visible:ring-[#b37420]"
                                    />
                                    <InputError :message="form.errors.organization_name" />
                                </div>
                                <div class="grid gap-2">
                                    <Label for="store_name" class="font-semibold text-[#36513f]">First store name</Label>
                                    <Input
                                        id="store_name"
                                        v-model="form.store_name"
                                        required
                                        autocomplete="organization"
                                        placeholder="Main branch"
                                        :aria-invalid="Boolean(form.errors.store_name)"
                                        class="h-12 border-[#ddd5c7] bg-white text-[#1c3025] placeholder:text-[#899288] focus-visible:ring-[#b37420]"
                                    />
                                    <InputError :message="form.errors.store_name" />
                                </div>
                                <div class="grid gap-2">
                                    <Label for="owner_name" class="font-semibold text-[#36513f]">Owner name</Label>
                                    <Input
                                        id="owner_name"
                                        v-model="form.owner_name"
                                        required
                                        autocomplete="name"
                                        placeholder="Full name"
                                        :aria-invalid="Boolean(form.errors.owner_name)"
                                        class="h-12 border-[#ddd5c7] bg-white text-[#1c3025] placeholder:text-[#899288] focus-visible:ring-[#b37420]"
                                    />
                                    <InputError :message="form.errors.owner_name" />
                                </div>
                                <div class="grid gap-2">
                                    <Label for="email" class="font-semibold text-[#36513f]">Email address</Label>
                                    <Input
                                        id="email"
                                        v-model="form.email"
                                        type="email"
                                        required
                                        autocomplete="email"
                                        placeholder="email@example.com"
                                        :aria-invalid="Boolean(form.errors.email)"
                                        class="h-12 border-[#ddd5c7] bg-white text-[#1c3025] placeholder:text-[#899288] focus-visible:ring-[#b37420]"
                                    />
                                    <InputError :message="form.errors.email" />
                                </div>
                            </div>

                            <div class="grid gap-2">
                                <Label for="plan_code" class="font-semibold text-[#36513f]">Starting plan</Label>
                                <p class="text-sm leading-6 text-[#657365]">
                                    These are Cloud workspace subscriptions. Standalone Offline Edition licensing is separate.
                                </p>
                                <select
                                    id="plan_code"
                                    v-model="form.plan_code"
                                    required
                                    class="min-h-12 rounded-md border border-[#ddd5c7] bg-white px-3 text-[#1c3025] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#b37420]"
                                    :aria-invalid="Boolean(form.errors.plan_code)"
                                >
                                    <option v-for="plan in saasPlans" :key="plan.code" :value="plan.code">
                                        {{ plan.name }} — {{ peso(plan.monthly_price_centavos) }}/month{{
                                            plan.trial_days ? ` · ${plan.trial_days}-day free trial` : ''
                                        }}
                                    </option>
                                </select>
                                <InputError :message="form.errors.plan_code" />
                            </div>

                            <section class="space-y-3" aria-labelledby="business-type-heading">
                                <div>
                                    <h3 id="business-type-heading" class="font-bold text-[#36513f]">Choose a business type</h3>
                                    <p class="mt-1 text-sm leading-6 text-[#657365]">We’ll set up the first store for the way your business works.</p>
                                </div>
                                <div class="grid gap-3 sm:grid-cols-2">
                                    <button
                                        v-for="[mode, preset] in presetEntries"
                                        :key="mode"
                                        type="button"
                                        class="min-h-28 rounded-xl border p-4 text-left transition focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#b37420] disabled:cursor-not-allowed disabled:opacity-50"
                                        :class="
                                            form.store_mode === mode
                                                ? 'border-[#153c2c] bg-[#edf6ed] ring-1 ring-[#153c2c]'
                                                : 'border-[#ddd5c7] bg-white hover:border-[#153c2c]'
                                        "
                                        :aria-pressed="form.store_mode === mode"
                                        :disabled="!presetAvailable(mode)"
                                        @click="choosePreset(mode)"
                                    >
                                        <component :is="icons[preset.icon]" class="mb-2 size-5 text-[#153c2c]" aria-hidden="true" />
                                        <span class="block text-sm font-bold text-[#1c3025]">{{ preset.label }}</span>
                                        <span class="mt-1 block text-xs leading-5 text-[#657365]">{{ preset.description }}</span>
                                        <span v-if="!presetAvailable(mode)" class="mt-2 block text-xs font-semibold text-amber-700">
                                            Requires a higher plan
                                        </span>
                                    </button>
                                </div>
                                <InputError :message="form.errors.store_mode" />
                            </section>

                            <div class="grid gap-5 sm:grid-cols-2">
                                <div class="grid gap-2">
                                    <div class="flex items-center justify-between gap-2">
                                        <Label for="password" class="font-semibold text-[#36513f]">Password</Label>
                                        <button
                                            type="button"
                                            class="inline-flex items-center gap-1 text-xs font-semibold text-[#236246] underline-offset-4 transition hover:text-[#153c2c] hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#b37420]"
                                            @click="suggestStrongPassword"
                                        >
                                            <Sparkles class="size-3.5" aria-hidden="true" />
                                            Suggest strong password
                                        </button>
                                    </div>
                                    <p class="min-h-10 text-xs leading-5 text-[#657365]">
                                        Generates a unique 20-character password with uppercase, lowercase, numbers, and symbols.
                                    </p>
                                    <div class="relative">
                                        <Input
                                            id="password"
                                            v-model="form.password"
                                            :type="showPassword ? 'text' : 'password'"
                                            required
                                            autocomplete="new-password"
                                            :aria-invalid="Boolean(form.errors.password)"
                                            class="h-12 border-[#ddd5c7] bg-white pr-12 text-[#1c3025] focus-visible:ring-[#b37420]"
                                        />
                                        <button
                                            type="button"
                                            class="absolute inset-y-0 right-0 inline-flex w-12 items-center justify-center rounded-r-md text-[#657365] transition hover:text-[#153c2c] focus-visible:z-10 focus-visible:outline focus-visible:outline-2 focus-visible:outline-[#b37420]"
                                            :aria-label="showPassword ? 'Hide password' : 'Show password'"
                                            :aria-pressed="showPassword"
                                            aria-controls="password"
                                            @click="showPassword = !showPassword"
                                        >
                                            <EyeOff v-if="showPassword" class="size-5" aria-hidden="true" />
                                            <Eye v-else class="size-5" aria-hidden="true" />
                                        </button>
                                    </div>
                                    <InputError :message="form.errors.password" />
                                </div>
                                <div class="grid gap-2">
                                    <Label for="password_confirmation" class="font-semibold text-[#36513f]">Confirm password</Label>
                                    <p class="min-h-10 text-xs leading-5 text-[#657365]">Enter the same password again to confirm.</p>
                                    <div class="relative">
                                        <Input
                                            id="password_confirmation"
                                            v-model="form.password_confirmation"
                                            :type="showPasswordConfirmation ? 'text' : 'password'"
                                            required
                                            autocomplete="new-password"
                                            :aria-invalid="Boolean(form.errors.password_confirmation)"
                                            class="h-12 border-[#ddd5c7] bg-white pr-12 text-[#1c3025] focus-visible:ring-[#b37420]"
                                        />
                                        <button
                                            type="button"
                                            class="absolute inset-y-0 right-0 inline-flex w-12 items-center justify-center rounded-r-md text-[#657365] transition hover:text-[#153c2c] focus-visible:z-10 focus-visible:outline focus-visible:outline-2 focus-visible:outline-[#b37420]"
                                            :aria-label="showPasswordConfirmation ? 'Hide confirmation password' : 'Show confirmation password'"
                                            :aria-pressed="showPasswordConfirmation"
                                            aria-controls="password_confirmation"
                                            @click="showPasswordConfirmation = !showPasswordConfirmation"
                                        >
                                            <EyeOff v-if="showPasswordConfirmation" class="size-5" aria-hidden="true" />
                                            <Eye v-else class="size-5" aria-hidden="true" />
                                        </button>
                                    </div>
                                    <InputError :message="form.errors.password_confirmation" />
                                </div>
                            </div>

                            <div class="absolute -left-[10000px] h-px w-px overflow-hidden" aria-hidden="true">
                                <Label for="website">Leave this field empty</Label>
                                <Input id="website" v-model="form.website" tabindex="-1" autocomplete="off" />
                            </div>

                            <div>
                                <label class="flex items-start gap-3 text-sm leading-6 text-[#526354]">
                                    <input
                                        v-model="form.terms_accepted"
                                        type="checkbox"
                                        required
                                        class="mt-1 size-4 rounded border-[#c8c0b2] text-[#153c2c] focus:ring-[#b37420]"
                                    />
                                    <span>
                                        I agree to the
                                        <Link href="/legal/terms" class="font-semibold text-[#153c2c] underline underline-offset-2"
                                            >Terms of Service</Link
                                        >
                                        and acknowledge the
                                        <Link href="/legal/privacy" class="font-semibold text-[#153c2c] underline underline-offset-2"
                                            >Privacy Notice</Link
                                        >.
                                    </span>
                                </label>
                                <InputError :message="form.errors.terms_accepted" />
                            </div>

                            <button
                                type="submit"
                                class="inline-flex min-h-12 w-full items-center justify-center gap-2 rounded-xl bg-[#153c2c] px-4 text-sm font-bold text-white transition hover:bg-[#21593f] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#b37420] disabled:cursor-not-allowed disabled:opacity-60"
                                :disabled="form.processing || !form.terms_accepted"
                            >
                                <LoaderCircle v-if="form.processing" class="size-4 animate-spin" aria-hidden="true" />
                                Create account
                            </button>
                        </form>

                        <p class="mt-6 text-center text-sm text-[#657365]">
                            Already have an account?
                            <Link
                                :href="route('login')"
                                class="font-bold text-[#153c2c] underline underline-offset-4 transition hover:text-[#21593f] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#b37420]"
                            >
                                Log in
                            </Link>
                        </p>
                    </section>
                </div>
            </section>
        </main>
    </MarketingLayout>
</template>
