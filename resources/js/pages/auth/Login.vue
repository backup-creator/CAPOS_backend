<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import MarketingLayout from '@/layouts/MarketingLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { Eye, EyeOff, LoaderCircle, Store } from 'lucide-vue-next';
import { ref } from 'vue';

defineProps<{
    status?: string;
    canResetPassword: boolean;
}>();

const form = useForm({
    email: '',
    password: '',
    remember: false,
});
const showPassword = ref(false);

const submit = () => {
    form.post(route('login'), {
        onFinish: () => form.reset('password'),
    });
};
</script>

<template>
    <Head title="Log in" />

    <MarketingLayout>
        <main class="overflow-hidden bg-[#f7f2e8] text-[#1c3025]">
            <section class="relative isolate overflow-hidden bg-[#153c2c] text-[#fffdf6]">
                <div class="pointer-events-none absolute -right-32 -top-40 size-[30rem] rounded-full border border-white/10"></div>
                <div class="pointer-events-none absolute -right-12 -top-20 size-[22rem] rounded-full border border-white/10"></div>

                <div
                    class="relative mx-auto grid min-h-[calc(100svh-8rem)] max-w-7xl items-center gap-10 px-5 py-12 lg:grid-cols-[1fr_0.85fr] lg:gap-16 lg:py-16"
                >
                    <div class="max-w-xl">
                        <p
                            class="inline-flex items-center gap-2 rounded-full border border-white/20 bg-white/10 px-3 py-1.5 text-xs font-semibold uppercase tracking-[0.16em] text-[#f9c869]"
                        >
                            <span class="size-2 rounded-full bg-[#f9c869]"></span>
                            CA-POS · Tindahan operations
                        </p>
                        <h1 class="mt-6 text-4xl font-black leading-tight tracking-[-0.045em] sm:text-5xl">
                            Welcome back.
                            <span class="mt-1 block text-[#f9c869]">Your store is ready.</span>
                        </h1>
                        <p class="mt-5 max-w-lg text-base leading-7 text-white/75 sm:text-lg">
                            Sign in to manage sales, inventory, and your team—whether the signal is strong or not.
                        </p>
                        <div class="mt-8 flex flex-wrap gap-3 text-sm font-semibold text-white/85">
                            <span class="rounded-full border border-white/20 bg-white/[0.08] px-4 py-2">Offline-ready POS</span>
                            <span class="rounded-full border border-white/20 bg-white/[0.08] px-4 py-2">Made for local stores</span>
                        </div>
                    </div>

                    <section
                        class="mx-auto w-full max-w-lg rounded-[1.75rem] border border-[#e7e0d2] bg-[#fffdf7] p-6 text-[#1c3025] shadow-[0_24px_70px_rgba(0,0,0,0.28)] sm:p-9"
                        aria-labelledby="login-heading"
                    >
                        <div class="mb-7">
                            <span class="mb-5 grid size-11 place-items-center rounded-xl bg-[#153c2c] text-[#f9c869]">
                                <Store class="size-5" aria-hidden="true" />
                            </span>
                            <h2 id="login-heading" class="text-2xl font-black tracking-tight sm:text-3xl">Log in to your account</h2>
                            <p class="mt-2 text-sm leading-6 text-[#657365]">Enter your email and password to continue.</p>
                        </div>

                        <div
                            v-if="status"
                            role="status"
                            class="mb-5 rounded-xl border border-[#c9dfcb] bg-[#edf6ed] px-4 py-3 text-sm font-medium text-[#245b38]"
                        >
                            {{ status }}
                        </div>

                        <form class="flex flex-col gap-5" @submit.prevent="submit">
                            <div class="grid gap-2">
                                <Label for="email" class="font-semibold text-[#36513f]">Email address</Label>
                                <Input
                                    id="email"
                                    v-model="form.email"
                                    type="email"
                                    required
                                    autofocus
                                    autocomplete="email"
                                    placeholder="email@example.com"
                                    :aria-invalid="Boolean(form.errors.email)"
                                    class="h-12 border-[#ddd5c7] bg-white text-[#1c3025] placeholder:text-[#899288] focus-visible:ring-[#b37420]"
                                />
                                <InputError :message="form.errors.email" />
                            </div>

                            <div class="grid gap-2">
                                <div class="flex items-center justify-between gap-3">
                                    <Label for="password" class="font-semibold text-[#36513f]">Password</Label>
                                    <Link
                                        v-if="canResetPassword"
                                        :href="route('password.request')"
                                        class="text-sm font-semibold text-[#526354] underline-offset-4 transition hover:text-[#153c2c] hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#b37420]"
                                    >
                                        Forgot password?
                                    </Link>
                                </div>
                                <div class="relative">
                                    <Input
                                        id="password"
                                        v-model="form.password"
                                        :type="showPassword ? 'text' : 'password'"
                                        required
                                        autocomplete="current-password"
                                        placeholder="Password"
                                        :aria-invalid="Boolean(form.errors.password)"
                                        class="h-12 border-[#ddd5c7] bg-white pr-12 text-[#1c3025] placeholder:text-[#899288] focus-visible:ring-[#b37420]"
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

                            <Label for="remember" class="flex cursor-pointer items-center gap-3 text-sm text-[#526354]">
                                <Checkbox id="remember" v-model:checked="form.remember" />
                                <span>Remember me</span>
                            </Label>

                            <button
                                type="submit"
                                class="mt-1 inline-flex min-h-12 w-full items-center justify-center gap-2 rounded-xl bg-[#153c2c] px-4 text-sm font-bold text-white transition hover:bg-[#21593f] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#b37420] disabled:cursor-not-allowed disabled:opacity-60"
                                :disabled="form.processing"
                            >
                                <LoaderCircle v-if="form.processing" class="size-4 animate-spin" aria-hidden="true" />
                                Log in
                            </button>
                        </form>

                        <p class="mt-6 text-center text-sm text-[#657365]">
                            Don't have an account?
                            <Link
                                :href="route('register')"
                                class="font-bold text-[#153c2c] underline underline-offset-4 transition hover:text-[#21593f] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#b37420]"
                            >
                                Sign up
                            </Link>
                        </p>
                    </section>
                </div>
            </section>
        </main>
    </MarketingLayout>
</template>
