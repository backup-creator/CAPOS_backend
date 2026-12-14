<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import MarketingLayout from '@/layouts/MarketingLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { KeyRound, LoaderCircle, Mail } from 'lucide-vue-next';

defineProps<{
    status?: string;
}>();

const form = useForm({
    email: '',
});

const submit = () => {
    form.post(route('password.email'));
};
</script>

<template>
    <Head title="Forgot password" />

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
                            Account recovery
                        </p>
                        <h1 class="mt-6 text-4xl font-black leading-tight tracking-[-0.045em] sm:text-5xl">
                            Let’s get you
                            <span class="mt-1 block text-[#f9c869]">back to business.</span>
                        </h1>
                        <p class="mt-5 max-w-lg text-base leading-7 text-white/75 sm:text-lg">
                            Enter the email address linked to your CA-POS account. We’ll send you a secure link to reset your password.
                        </p>
                        <div class="mt-8 flex flex-wrap gap-3 text-sm font-semibold text-white/85">
                            <span class="rounded-full border border-white/20 bg-white/[0.08] px-4 py-2">Secure account recovery</span>
                            <span class="rounded-full border border-white/20 bg-white/[0.08] px-4 py-2">Your store data stays protected</span>
                        </div>
                    </div>

                    <section
                        class="mx-auto w-full max-w-lg rounded-[1.75rem] border border-[#e7e0d2] bg-[#fffdf7] p-6 text-[#1c3025] shadow-[0_24px_70px_rgba(0,0,0,0.28)] sm:p-9"
                        aria-labelledby="forgot-password-heading"
                    >
                        <div class="mb-7">
                            <span class="mb-5 grid size-11 place-items-center rounded-xl bg-[#153c2c] text-[#f9c869]">
                                <KeyRound class="size-5" aria-hidden="true" />
                            </span>
                            <h2 id="forgot-password-heading" class="text-2xl font-black tracking-tight sm:text-3xl">Reset your password</h2>
                            <p class="mt-2 text-sm leading-6 text-[#657365]">We’ll email you a link to choose a new password.</p>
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
                                <div class="relative">
                                    <Mail
                                        class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-[#899288]"
                                        aria-hidden="true"
                                    />
                                    <Input
                                        id="email"
                                        v-model="form.email"
                                        type="email"
                                        required
                                        autocomplete="email"
                                        autofocus
                                        placeholder="email@example.com"
                                        :aria-invalid="Boolean(form.errors.email)"
                                        class="h-12 border-[#ddd5c7] bg-white pl-10 text-[#1c3025] placeholder:text-[#899288] focus-visible:ring-[#b37420]"
                                    />
                                </div>
                                <InputError :message="form.errors.email" />
                            </div>

                            <button
                                type="submit"
                                class="inline-flex min-h-12 w-full items-center justify-center gap-2 rounded-xl bg-[#153c2c] px-4 text-sm font-bold text-white transition hover:bg-[#21593f] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#b37420] disabled:cursor-not-allowed disabled:opacity-60"
                                :disabled="form.processing"
                            >
                                <LoaderCircle v-if="form.processing" class="size-4 animate-spin" aria-hidden="true" />
                                Send reset link
                            </button>
                        </form>

                        <p class="mt-6 text-center text-sm text-[#657365]">
                            Remembered your password?
                            <Link
                                :href="route('login')"
                                class="font-bold text-[#153c2c] underline underline-offset-4 transition hover:text-[#21593f] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#b37420]"
                            >
                                Back to log in
                            </Link>
                        </p>
                    </section>
                </div>
            </section>
        </main>
    </MarketingLayout>
</template>
