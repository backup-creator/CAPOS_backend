<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { Menu, Store, X } from 'lucide-vue-next';
import { computed, nextTick, ref, watch } from 'vue';

const page = usePage<{ auth?: { user: { role?: string } | null } }>();
const user = computed(() => page.props.auth?.user ?? null);
const isAuthenticated = computed(() => user.value !== null);
const dashboardHref = computed(() => (user.value?.role === 'platform_admin' ? '/admin/dashboard' : '/dashboard'));
const mobileMenuOpen = ref(false);
const mobileMenuToggle = ref<HTMLButtonElement | null>(null);
const mobileMenuFirstLink = ref<HTMLAnchorElement | null>(null);

watch(mobileMenuOpen, async (isOpen) => {
    if (isOpen) {
        await nextTick();
        mobileMenuFirstLink.value?.focus();
    }
});

function closeMobileMenu(restoreFocus = false): void {
    mobileMenuOpen.value = false;
    if (restoreFocus) {
        void nextTick(() => mobileMenuToggle.value?.focus());
    }
}
</script>

<template>
    <div class="min-h-screen bg-[#f7f2e8] text-[#1c3025]">
        <div
            v-if="!isAuthenticated"
            role="status"
            class="border-b border-amber-300 bg-amber-100 px-4 py-2 text-center text-xs leading-relaxed text-amber-900 sm:text-sm"
        >
            Notice: Candera POS is not yet officially launched. This is a preview/demo site only — accounts and data entered here may be reset
            anytime.
        </div>
        <header
            class="sticky top-0 z-50 border-b border-[#e4dac6]/90 bg-[#fffdf7]/95 shadow-sm shadow-[#153c2c]/5 backdrop-blur"
            @keydown.esc="mobileMenuOpen && closeMobileMenu(true)"
        >
            <div class="mx-auto flex max-w-7xl items-center justify-between gap-3 px-4 py-2 sm:px-5">
                <Link
                    href="/"
                    class="inline-flex shrink-0 items-center gap-2 rounded-lg font-extrabold tracking-tight text-[#153c2c] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-[#b37420]"
                >
                    <span class="grid size-8 place-items-center rounded-lg bg-[#153c2c] text-[#f9c869]">
                        <Store class="size-4" aria-hidden="true" />
                    </span>
                    <span
                        >CA-POS<span class="ml-2 hidden text-[10px] font-bold uppercase tracking-[0.16em] text-[#758174] sm:inline"
                            >Tindahan operations</span
                        ></span
                    >
                </Link>

                <nav
                    class="hidden flex-1 items-center justify-center gap-5 text-sm font-semibold text-[#526354] lg:flex"
                    aria-label="Main navigation"
                >
                    <a
                        href="/#features"
                        class="rounded py-2 transition hover:text-[#153c2c] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#b37420]"
                        >Features</a
                    >
                    <a
                        href="/#how-it-works"
                        class="rounded py-2 transition hover:text-[#153c2c] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#b37420]"
                        >How it works</a
                    >
                    <a
                        href="/#plans"
                        class="rounded py-2 transition hover:text-[#153c2c] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#b37420]"
                        >Cloud pricing</a
                    >
                    <a
                        href="/#standalone"
                        class="rounded py-2 transition hover:text-[#153c2c] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#b37420]"
                        >Standalone</a
                    >
                    <a
                        href="/downloads"
                        class="rounded py-2 transition hover:text-[#153c2c] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#b37420]"
                        >Downloads</a
                    >
                    <a
                        href="/#faq"
                        class="rounded py-2 transition hover:text-[#153c2c] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#b37420]"
                        >FAQ</a
                    >
                </nav>

                <div class="hidden shrink-0 items-center gap-3 lg:flex">
                    <Link
                        v-if="isAuthenticated"
                        :href="dashboardHref"
                        class="rounded-lg px-2 py-2 text-sm font-semibold text-[#526354] transition hover:text-[#153c2c] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#b37420]"
                    >
                        Dashboard
                    </Link>
                    <a
                        v-else
                        href="/login"
                        class="rounded-lg px-2 py-2 text-sm font-semibold text-[#526354] transition hover:text-[#153c2c] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#b37420]"
                    >
                        Sign in
                    </a>
                    <Link
                        href="/register"
                        class="inline-flex min-h-10 items-center justify-center rounded-xl bg-[#153c2c] px-4 text-sm font-bold text-white transition hover:bg-[#21593f] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#b37420]"
                    >
                        Start Cloud Free
                    </Link>
                </div>

                <div class="flex shrink-0 items-center gap-2 lg:hidden">
                    <Link
                        href="/register"
                        class="inline-flex min-h-10 items-center justify-center rounded-xl bg-[#153c2c] px-2.5 text-xs font-bold text-white transition hover:bg-[#21593f] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#b37420] sm:px-3 sm:text-sm"
                    >
                        Start Cloud Free
                    </Link>
                    <button
                        ref="mobileMenuToggle"
                        type="button"
                        class="grid size-10 place-items-center rounded-lg border border-[#ded6c6] text-[#153c2c] transition hover:bg-[#f7f2e8] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#b37420]"
                        :aria-expanded="mobileMenuOpen"
                        aria-controls="mobile-navigation"
                        :aria-label="mobileMenuOpen ? 'Close navigation menu' : 'Open navigation menu'"
                        @click="mobileMenuOpen = !mobileMenuOpen"
                    >
                        <X v-if="mobileMenuOpen" class="size-5" aria-hidden="true" />
                        <Menu v-else class="size-5" aria-hidden="true" />
                    </button>
                </div>
            </div>

            <div
                id="mobile-navigation"
                v-show="mobileMenuOpen"
                class="border-t border-[#e4dac6] bg-[#fffdf7] px-4 py-3 shadow-lg lg:hidden"
                :aria-hidden="!mobileMenuOpen"
            >
                <nav class="mx-auto grid max-w-7xl gap-1" aria-label="Mobile navigation">
                    <a
                        ref="mobileMenuFirstLink"
                        href="/#features"
                        class="rounded-lg px-3 py-3 text-sm font-semibold text-[#526354] hover:bg-[#f7f2e8] focus-visible:outline focus-visible:outline-2 focus-visible:outline-[#b37420]"
                        @click="closeMobileMenu()"
                    >
                        Features
                    </a>
                    <a
                        href="/downloads"
                        class="rounded-lg px-3 py-3 text-sm font-semibold text-[#526354] hover:bg-[#f7f2e8] focus-visible:outline focus-visible:outline-2 focus-visible:outline-[#b37420]"
                        @click="closeMobileMenu()"
                    >
                        Downloads
                    </a>
                    <a
                        href="/#how-it-works"
                        class="rounded-lg px-3 py-3 text-sm font-semibold text-[#526354] hover:bg-[#f7f2e8] focus-visible:outline focus-visible:outline-2 focus-visible:outline-[#b37420]"
                        @click="closeMobileMenu()"
                    >
                        How it works
                    </a>
                    <a
                        href="/#plans"
                        class="rounded-lg px-3 py-3 text-sm font-semibold text-[#526354] hover:bg-[#f7f2e8] focus-visible:outline focus-visible:outline-2 focus-visible:outline-[#b37420]"
                        @click="closeMobileMenu()"
                    >
                        Cloud pricing
                    </a>
                    <a
                        href="/#standalone"
                        class="rounded-lg px-3 py-3 text-sm font-semibold text-[#526354] hover:bg-[#f7f2e8] focus-visible:outline focus-visible:outline-2 focus-visible:outline-[#b37420]"
                        @click="closeMobileMenu()"
                    >
                        Standalone
                    </a>
                    <a
                        href="/#faq"
                        class="rounded-lg px-3 py-3 text-sm font-semibold text-[#526354] hover:bg-[#f7f2e8] focus-visible:outline focus-visible:outline-2 focus-visible:outline-[#b37420]"
                        @click="closeMobileMenu()"
                    >
                        FAQ
                    </a>
                    <Link
                        v-if="isAuthenticated"
                        :href="dashboardHref"
                        class="rounded-lg px-3 py-3 text-sm font-semibold text-[#526354] hover:bg-[#f7f2e8] focus-visible:outline focus-visible:outline-2 focus-visible:outline-[#b37420]"
                        @click="closeMobileMenu()"
                    >
                        Dashboard
                    </Link>
                    <a
                        v-else
                        href="/login"
                        class="rounded-lg px-3 py-3 text-sm font-semibold text-[#526354] hover:bg-[#f7f2e8] focus-visible:outline focus-visible:outline-2 focus-visible:outline-[#b37420]"
                        @click="closeMobileMenu()"
                    >
                        Sign in
                    </a>
                </nav>
            </div>
        </header>
        <slot />
        <footer class="border-t border-[#e4dac6] bg-[#fffdf7]">
            <div class="mx-auto flex max-w-7xl flex-col gap-3 px-5 py-7 text-sm text-[#657365] sm:flex-row sm:items-center sm:justify-between">
                <span>© {{ new Date().getFullYear() }} CA-POS · Made for Philippine stores, built for real shifts.</span>
                <div class="flex gap-5 font-semibold">
                    <Link href="/downloads" class="hover:text-[#153c2c]">Downloads</Link>
                    <Link href="/legal/terms" class="hover:text-[#153c2c]">Terms</Link
                    ><Link href="/legal/privacy" class="hover:text-[#153c2c]">Privacy</Link>
                </div>
            </div>
        </footer>
    </div>
</template>

<style>
html {
    scroll-behavior: smooth;
}

@media (prefers-reduced-motion: reduce) {
    html {
        scroll-behavior: auto;
    }
}
</style>
