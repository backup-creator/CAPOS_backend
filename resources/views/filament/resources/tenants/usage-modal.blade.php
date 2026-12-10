<div class="space-y-6">
    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <div class="rounded-xl bg-gray-50 p-4 dark:bg-gray-900">
            <p class="text-sm text-gray-500">Staff</p>
            <p class="mt-1 text-lg font-semibold">{{ number_format($usage['users']) }} / {{ $plan?->max_users ?? 'Unlimited' }}</p>
        </div>
        <div class="rounded-xl bg-gray-50 p-4 dark:bg-gray-900">
            <p class="text-sm text-gray-500">Sales this month</p>
            <p class="mt-1 text-lg font-semibold">{{ number_format($usage['monthly_sales']) }} / {{ $plan?->max_records_per_month ?? '—' }}</p>
        </div>
        <div class="rounded-xl bg-gray-50 p-4 dark:bg-gray-900">
            <p class="text-sm text-gray-500">Storage</p>
            <p class="mt-1 text-lg font-semibold">{{ number_format($usage['storage_bytes'] / 1048576, 2) }} / {{ $plan?->max_storage_mb ?? '—' }} MB</p>
        </div>
        <div class="rounded-xl bg-gray-50 p-4 dark:bg-gray-900">
            <p class="text-sm text-gray-500">API requests today</p>
            <p class="mt-1 text-lg font-semibold">{{ number_format($usage['api_calls_today']) }} / {{ $plan?->max_api_calls_per_day ?? '—' }}</p>
        </div>
    </div>

    <section>
        <h3 class="mb-3 text-base font-semibold">Recent simulated invoices</h3>
        <div class="overflow-x-auto rounded-xl border border-gray-200 dark:border-gray-700">
            <table class="w-full text-left text-sm">
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <th class="px-4 py-3 font-medium">Date</th>
                        <th class="px-4 py-3 font-medium">Plan</th>
                        <th class="px-4 py-3 font-medium">Amount</th>
                        <th class="px-4 py-3 font-medium">Status</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                    @forelse ($invoices as $invoice)
                        <tr>
                            <td class="px-4 py-3">{{ $invoice->created_at?->format('M j, Y') ?? '—' }}</td>
                            <td class="px-4 py-3">{{ $invoice->plan?->name ?? '—' }}</td>
                            <td class="px-4 py-3">₱{{ number_format((float) $invoice->amount, 2) }}</td>
                            <td class="px-4 py-3">{{ $invoice->status === 'simulated' ? 'Pending (simulated)' : ucfirst($invoice->status) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="px-4 py-3 text-gray-500">No invoices recorded.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>
