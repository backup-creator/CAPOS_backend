<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { ref, watch } from 'vue';

type StoreOption = { id: number; store_uuid: string; name: string };
type User = { id: number; name: string; email: string; role: string; is_active: boolean; has_pin: boolean; has_pos_pin: boolean; commission_rate: string; created_at: string; store_uuids: string[]; store_names: string[] };
const props = defineProps<{ users: User[]; stores: StoreOption[]; enabledModules: string[] }>();
const hasService = props.enabledModules.includes('service');
const editing = ref<number | null>(null);

const form = useForm<{ name: string; email: string; role: string; password: string; pin: string; clear_pin: boolean; pos_pin: string; clear_pos_pin: boolean; is_active: boolean; commission_rate: number; store_uuids: string[] }>({ name: '', email: '', role: 'tenant_user', password: '', pin: '', clear_pin: false, pos_pin: '', clear_pos_pin: false, is_active: true, commission_rate: 0, store_uuids: [] });
watch(() => form.role, (role) => {
    if (role === 'tenant_user') {
        form.pin = '';
        form.clear_pin = false;
        form.clearErrors('pin');
    }
});
function edit(user: User) {
    editing.value = user.id;
    form.defaults({ name: user.name, email: user.email, role: user.role, password: '', pin: '', clear_pin: false, pos_pin: '', clear_pos_pin: false, is_active: user.is_active, commission_rate: Number(user.commission_rate), store_uuids: [...user.store_uuids] }).reset();
}
function submit() {
    form.transform((data) => {
        const payload = { ...data };
        if (payload.role === 'tenant_admin') {
            delete payload.store_uuids;
        }
        return payload;
    });
    const options = { onSuccess: () => { form.reset(); editing.value = null; } };
    if (editing.value) {
        form.put(`/users/${editing.value}`, options);
    } else {
        form.post('/users', options);
    }
}
function toggle(user: User) {
    router.put(`/users/${user.id}`, {
        name: user.name,
        email: user.email,
        role: user.role,
        is_active: !user.is_active,
        ...(user.role === 'tenant_admin' ? {} : { store_uuids: user.store_uuids }),
    });
}
</script>

<template>
    <Head title="Users & Cashiers" />
    <AppLayout :breadcrumbs="[{ title: 'Users & Cashiers', href: '/users' }]">
        <main class="space-y-6 p-4 md:p-6">
            <header><h1 class="text-2xl font-semibold">Users & cashiers</h1><p class="text-sm text-muted-foreground">Manage staff roles, passwords, PINs, and access.</p></header>
            <section class="grid gap-6 xl:grid-cols-3">
                <form class="space-y-4 rounded-xl border bg-card p-5" @submit.prevent="submit">
                    <h2 class="font-semibold">{{ editing ? 'Edit staff account' : 'Create staff account' }}</h2>
                    <label class="grid gap-1 text-sm">Full name<input v-model="form.name" autocomplete="name" required class="rounded-md border bg-background px-3 py-2"><span v-if="form.errors.name" class="text-xs text-destructive">{{ form.errors.name }}</span></label>
                    <label class="grid gap-1 text-sm">Email<input v-model="form.email" type="email" autocomplete="username" required class="rounded-md border bg-background px-3 py-2"><span v-if="form.errors.email" class="text-xs text-destructive">{{ form.errors.email }}</span></label>
                    <label class="grid gap-1 text-sm">Role<select v-model="form.role" class="rounded-md border bg-background px-3 py-2"><option value="tenant_admin">Owner</option><option value="manager">Manager</option><option value="tenant_user">Staff</option></select><span v-if="form.errors.role" class="text-xs text-destructive">{{ form.errors.role }}</span></label>
                    <fieldset v-if="form.role !== 'tenant_admin'" class="grid gap-2 text-sm">
                        <legend class="font-medium">Branch access</legend>
                        <label v-for="store in stores" :key="store.store_uuid" class="flex items-center gap-2">
                            <input v-model="form.store_uuids" type="checkbox" :value="store.store_uuid">
                            {{ store.name }}
                        </label>
                        <span v-if="form.errors.store_uuids" class="text-xs text-destructive">{{ form.errors.store_uuids }}</span>
                    </fieldset>
                    <p v-else class="text-xs text-muted-foreground">Owners can access all branches.</p>
                    <label v-if="hasService" class="grid gap-1 text-sm">Commission rate (%)<input v-model.number="form.commission_rate" type="number" min="0" max="100" step="0.01" class="rounded-md border bg-background px-3 py-2"><span class="text-xs text-muted-foreground">Snapshotted when a sale is synced.</span></label>
                    <label class="grid gap-1 text-sm">{{ editing ? 'New password (optional)' : 'Password' }}<input v-model="form.password" type="password" :required="!editing" minlength="8" autocomplete="new-password" class="rounded-md border bg-background px-3 py-2"><span v-if="form.errors.password" class="text-xs text-destructive">{{ form.errors.password }}</span></label>
                    <label v-if="form.role !== 'tenant_user'" class="grid gap-1 text-sm">Manager PIN for void approvals (optional)<input v-model="form.pin" type="password" inputmode="numeric" pattern="[0-9]{4,6}" minlength="4" maxlength="6" autocomplete="new-password" class="rounded-md border bg-background px-3 py-2"><span v-if="form.errors.pin" class="text-xs text-destructive">{{ form.errors.pin }}</span></label>
                    <label v-if="editing && form.role !== 'tenant_user'" class="flex items-center gap-2 text-sm"><input v-model="form.clear_pin" type="checkbox"> Clear existing PIN</label>
                    <label class="grid gap-1 text-sm">POS PIN (4–6 digits)<input v-model="form.pos_pin" type="password" inputmode="numeric" pattern="[0-9]{4,6}" minlength="4" maxlength="6" autocomplete="new-password" class="rounded-md border bg-background px-3 py-2"><span v-if="form.errors.pos_pin" class="text-xs text-destructive">{{ form.errors.pos_pin }}</span></label>
                    <label v-if="editing" class="flex items-center gap-2 text-sm"><input v-model="form.clear_pos_pin" type="checkbox"> Clear existing POS PIN</label>
                    <label class="flex items-center gap-2 text-sm"><input v-model="form.is_active" type="checkbox"> Active account</label>
                    <div class="flex gap-2"><button class="rounded-md bg-primary px-4 py-2 text-sm text-primary-foreground" :disabled="form.processing">{{ editing ? 'Save changes' : 'Create user' }}</button><button v-if="editing" type="button" class="rounded-md border px-4 py-2 text-sm" @click="editing = null; form.reset()">Cancel</button></div>
                    <p v-if="form.hasErrors" class="text-sm text-destructive">Check the submitted user details.</p>
                </form>

                <section class="rounded-xl border bg-card p-5 xl:col-span-2">
                    <h2 class="mb-4 font-semibold">Staff accounts ({{ users.length }})</h2>
                    <div class="overflow-x-auto">
                        <table class="w-full min-w-[600px] text-left text-sm">
                            <thead class="border-b text-muted-foreground"><tr><th class="py-2">Name</th><th>Email</th><th>Role</th><th v-if="hasService">Commission</th><th>PINs</th><th>Status</th><th></th></tr></thead>
                            <tbody class="divide-y">
                                <tr v-for="user in users" :key="user.id">
                                    <td class="py-3 font-medium">{{ user.name }}</td><td>{{ user.email }}</td><td class="capitalize">{{ user.role }}</td><td v-if="hasService">{{ user.commission_rate }}%</td>
                                    <td>
                                        <div class="flex flex-wrap gap-1">
                                            <span class="rounded-full px-2 py-1 text-xs" :class="user.has_pos_pin ? 'bg-emerald-100 text-emerald-800' : 'bg-muted text-muted-foreground'">{{ user.has_pos_pin ? 'POS PIN set' : 'No POS PIN' }}</span>
                                            <span v-if="user.role !== 'tenant_user'" class="rounded-full px-2 py-1 text-xs" :class="user.has_pin ? 'bg-emerald-100 text-emerald-800' : 'bg-muted text-muted-foreground'">{{ user.has_pin ? 'Manager PIN set' : 'No Manager PIN' }}</span>
                                        </div>
                                    </td>
                                    <td><span class="rounded-full px-2 py-1 text-xs" :class="user.is_active ? 'bg-emerald-100 text-emerald-800' : 'bg-muted text-muted-foreground'">{{ user.is_active ? 'Active' : 'Disabled' }}</span></td>
                                    <td class="space-x-3 whitespace-nowrap"><button class="underline" @click="edit(user)">Edit</button><button class="underline" @click="toggle(user)">{{ user.is_active ? 'Deactivate' : 'Activate' }}</button></td>
                                </tr>
                                <tr v-if="!users.length"><td :colspan="hasService ? 7 : 6" class="py-8 text-center text-muted-foreground">No staff accounts yet.</td></tr>
                            </tbody>
                        </table>
                    </div>
                </section>
            </section>
        </main>
    </AppLayout>
</template>
