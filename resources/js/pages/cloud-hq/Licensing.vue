<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

type Store = { id: number; tenant_id: number; store_uuid: string; name: string };
type PublicKey = { key_id: string; public_key_base64: string; status: 'ACTIVE' | 'VERIFY_ONLY' | 'RETIRED'; retired_at: string | null };
type SigningRequest = { id: number; store_uuid: string; tenant_id: number; licensee: string | null; duration_days: number | null; status: string; expires_at: string | null; signed_token: string | null; verified_by_key_id: string | null };

const props = defineProps<{ stores: Store[]; publicKeys: PublicKey[]; signingRequests: SigningRequest[] }>();
const copyText = ref('');
const requestForm = useForm({
    tenant_id: '' as number | '',
    store_uuid: '',
    licensee: '',
    duration_days: null as number | null,
    replaced_store_uuid: '',
});
const keyForm = useForm({ key_id: '', public_key_base64: '', status: 'ACTIVE' as 'ACTIVE' | 'VERIFY_ONLY' | 'RETIRED' });
const tokenForm = useForm({ signed_token: '' });
const selectedRequest = ref<SigningRequest | null>(null);
const command = ref('');
const verificationError = ref('');

async function createRequest() {
    const tenantId = props.stores.find((store) => store.store_uuid === requestForm.store_uuid)?.tenant_id;
    if (!tenantId) return;
    requestForm.tenant_id = tenantId;
    requestForm.post('/platform/licenses/requests', {
        preserveScroll: true,
        onSuccess: (page) => {
            const flash = (page.props as unknown as { flash?: { data?: { offline_signing_command?: string } } }).flash;
            command.value = flash?.data?.offline_signing_command || '';
            router.reload({ only: ['signingRequests'] });
        },
    });
}
const submitToken = (requestId: number) => {
    verificationError.value = '';
    tokenForm.post(`/platform/licenses/requests/${requestId}/submit`, {
        preserveScroll: true,
        onError: () => { verificationError.value = 'The signed token could not be verified. Check the payload and public key.'; },
        onSuccess: () => router.reload({ only: ['signingRequests'] }),
    });
};
const cancelRequest = (requestId: number) => router.post(`/platform/licenses/requests/${requestId}/cancel`, {}, { preserveScroll: true });
const supersedeRequest = (requestId: number) => router.post(`/platform/licenses/requests/${requestId}/supersede`, {}, { preserveScroll: true });
const registerKey = () => keyForm.post('/platform/licenses/public-keys', {
    preserveScroll: true,
    onSuccess: () => { keyForm.reset(); router.reload({ only: ['publicKeys'] }); },
});
const updateKeyStatus = (keyId: string, status: 'VERIFY_ONLY' | 'RETIRED') => router.post(`/platform/licenses/public-keys/${encodeURIComponent(keyId)}/status`, { status }, { preserveScroll: true });
const copyCommand = async () => {
    await navigator.clipboard.writeText(command.value);
    copyText.value = 'Copied';
    window.setTimeout(() => { copyText.value = ''; }, 1600);
};
</script>

<template>
    <Head title="Pro Licensing" />
    <AppLayout :breadcrumbs="[{ title: 'Pro Licensing', href: '/platform/licensing' }]">
        <main class="space-y-6 p-4 md:p-6">
            <header><h1 class="text-2xl font-semibold">Offline Pro Licensing</h1><p class="text-sm text-muted-foreground">Create signing requests and manage Ed25519 public verification keys. Private keys never enter Laravel.</p></header>

            <section class="grid gap-4 lg:grid-cols-2">
                <form class="space-y-4 rounded-xl border bg-card p-5" @submit.prevent="createRequest">
                    <h2 class="font-semibold">Create Signing Request</h2>
                    <label class="grid gap-1 text-sm">Store / branch
                        <select v-model="requestForm.store_uuid" required class="min-h-11 rounded-md border bg-background px-3">
                            <option value="">Select a branch</option><option v-for="store in props.stores" :key="store.id" :value="store.store_uuid">{{ store.name }}</option>
                        </select>
                    </label>
                    <label class="grid gap-1 text-sm">Licensee (optional)<input v-model="requestForm.licensee" class="min-h-11 rounded-md border bg-background px-3"></label>
                    <label class="grid gap-1 text-sm">Duration
                        <select v-model="requestForm.duration_days" class="min-h-11 rounded-md border bg-background px-3">
                            <option :value="null">Lifetime</option><option :value="365">365 days</option><option :value="30">30 days</option>
                        </select>
                    </label>
                    <label class="grid gap-1 text-sm">Replacement Store UUID (optional)<input v-model="requestForm.replaced_store_uuid" class="min-h-11 rounded-md border bg-background px-3" placeholder="New or replacement store UUID"></label>
                    <button class="min-h-11 rounded-md bg-primary px-4 text-sm font-medium text-primary-foreground" :disabled="requestForm.processing">Create request</button>
                </form>

                <form class="space-y-4 rounded-xl border bg-card p-5" @submit.prevent="registerKey">
                    <h2 class="font-semibold">Register Public Key</h2>
                    <label class="grid gap-1 text-sm">Key ID<input v-model="keyForm.key_id" required class="min-h-11 rounded-md border bg-background px-3"></label>
                    <label class="grid gap-1 text-sm">Base64 Public Key<textarea v-model="keyForm.public_key_base64" required rows="3" class="rounded-md border bg-background px-3 py-2"></textarea></label>
                    <label class="grid gap-1 text-sm">Status<select v-model="keyForm.status" class="min-h-11 rounded-md border bg-background px-3"><option value="ACTIVE">ACTIVE</option><option value="VERIFY_ONLY">VERIFY_ONLY</option><option value="RETIRED">RETIRED</option></select></label>
                    <button class="min-h-11 rounded-md border px-4 text-sm font-medium" :disabled="keyForm.processing">Register key</button>
                </form>
            </section>

            <section v-if="command" class="rounded-xl border border-emerald-300 bg-emerald-50 p-5">
                <div class="flex items-center justify-between gap-3"><h2 class="font-semibold text-emerald-950">Offline Signing Command</h2><button type="button" class="min-h-11 rounded-md border bg-white px-3 text-sm" @click="copyCommand">{{ copyText || 'Copy command' }}</button></div>
                <code class="mt-3 block overflow-x-auto rounded-lg bg-slate-950 p-4 text-xs text-white">{{ command }}</code>
            </section>

            <section class="rounded-xl border bg-card p-5">
                <h2 class="font-semibold">Signing Requests</h2>
                <div class="mt-4 space-y-3">
                    <article v-for="request in props.signingRequests" :key="request.id" class="rounded-lg border p-4">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <div><p class="font-semibold">Request #{{ request.id }} · {{ request.status }}</p><p class="text-xs text-muted-foreground">{{ request.store_uuid }} · {{ request.duration_days ? `${request.duration_days} days` : 'Lifetime' }}</p></div>
                            <div class="flex gap-2">
                                <button v-if="['PENDING_SIGNATURE', 'ISSUED'].includes(request.status)" type="button" class="min-h-11 rounded-md border px-3 text-sm" @click="cancelRequest(request.id)">Cancel</button>
                                <button v-if="request.status === 'PENDING_SIGNATURE'" type="button" class="min-h-11 rounded-md border px-3 text-sm" @click="supersedeRequest(request.id)">Supersede</button>
                            </div>
                        </div>
                        <form v-if="request.status === 'PENDING_SIGNATURE'" class="mt-4 grid gap-3 md:grid-cols-[1fr_auto]" @submit.prevent="submitToken(request.id)">
                            <label class="grid gap-1 text-sm">CAPOS1 Token<textarea v-model="tokenForm.signed_token" required rows="2" class="rounded-md border bg-background px-3 py-2"></textarea></label>
                            <button class="min-h-11 self-end rounded-md bg-primary px-4 text-sm text-primary-foreground" :disabled="tokenForm.processing">Verify &amp; Issue</button>
                        </form>
                        <p v-if="request.status === 'ISSUED'" class="mt-3 text-sm text-emerald-700">Issued · Key {{ request.verified_by_key_id || '—' }} · Expires {{ request.expires_at || 'Lifetime' }}</p>
                        <p v-if="verificationError" class="mt-2 text-sm text-destructive">{{ verificationError }}</p>
                    </article>
                </div>
            </section>

            <section class="rounded-xl border bg-card p-5">
                <h2 class="font-semibold">Public Key Registry</h2>
                <div class="mt-4 overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="border-b text-muted-foreground"><tr><th class="py-2">Key ID</th><th>Public Key</th><th>Status</th><th>Retired</th><th></th></tr></thead>
                        <tbody class="divide-y"><tr v-for="key in props.publicKeys" :key="key.key_id"><td class="py-3 font-medium">{{ key.key_id }}</td><td class="max-w-xs truncate">{{ key.public_key_base64.slice(0, 16) }}…</td><td>{{ key.status }}</td><td>{{ key.retired_at || '—' }}</td><td><div v-if="key.status !== 'RETIRED'" class="flex gap-2"><button v-if="key.status === 'ACTIVE'" class="min-h-11 rounded border px-2" @click="updateKeyStatus(key.key_id, 'VERIFY_ONLY')">Verify only</button><button class="min-h-11 rounded border px-2 text-destructive" @click="updateKeyStatus(key.key_id, 'RETIRED')">Retire</button></div></td></tr></tbody>
                    </table>
                </div>
            </section>
        </main>
    </AppLayout>
</template>
