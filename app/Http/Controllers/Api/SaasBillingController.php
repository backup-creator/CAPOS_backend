<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BillingInvoice;
use App\Models\BillingPayment;
use App\Models\Tenant;
use App\Models\TenantStoreAddon;
use App\Models\TenantSubscription;
use App\Services\TenantWorkspaceService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SaasBillingController extends Controller
{
    public function checkout(Request $request, TenantWorkspaceService $workspaces): JsonResponse
    {
        abort_unless($request->user()->role === 'tenant_admin', 403);
        if (config('capos.payment_mode') !== 'sandbox_simulated') {
            return response()->json([
                'error' => [
                    'code' => 'PAYMENT_MODE_DISABLED',
                    'message' => 'Simulated checkout is unavailable in the configured payment mode.',
                ],
            ], 403);
        }

        $data = $request->validate([
            'plan_code' => ['required', 'in:cloud_standard,cloud_premium'],
            'billing_cycle' => ['required', 'in:monthly,annual'],
        ]);
        $tenant = $workspaces->rootForUser($request->user());
        $plan = config("capos_plans.{$data['plan_code']}");
        $amount = $data['billing_cycle'] === 'annual'
            ? (int) $plan['annual_price_centavos']
            : (int) $plan['monthly_price_centavos'];
        $subscription = TenantSubscription::query()->where('tenant_id', $tenant->id)->first();

        $invoice = BillingInvoice::create([
            'invoice_number' => 'INV-'.mb_strtoupper(Str::random(12)),
            'tenant_id' => $tenant->id,
            'subscription_id' => $subscription?->id,
            'plan_code' => $data['plan_code'],
            'billing_cycle' => $data['billing_cycle'],
            'amount_centavos' => $amount,
            'currency' => 'PHP',
            'status' => 'open',
            'issued_at' => now(),
            'due_at' => now()->addDays(7),
        ]);
        $sessionId = 'sandbox_'.(string) Str::uuid();

        return response()->json([
            'invoice' => $invoice,
            'checkout_session_id' => $sessionId,
            'mode' => 'sandbox_simulated',
        ], 201);
    }

    public function checkoutStoreAddon(Request $request, TenantWorkspaceService $workspaces): JsonResponse
    {
        abort_unless($request->user()->role === 'tenant_admin', 403);
        if (config('capos.payment_mode') !== 'sandbox_simulated') {
            return response()->json([
                'error' => [
                    'code' => 'PAYMENT_MODE_DISABLED',
                    'message' => 'Simulated checkout is unavailable in the configured payment mode.',
                ],
            ], 403);
        }

        $data = $request->validate([
            'quantity' => ['required', 'integer', 'min:1', 'max:1000'],
        ]);
        $tenant = $workspaces->rootForUser($request->user());
        $subscription = TenantSubscription::query()->where('tenant_id', $tenant->id)->first();

        if (! $subscription
            || $subscription->plan_code !== 'cloud_premium'
            || ! in_array($subscription->status, ['active', 'trialing'], true)
            || $subscription->cancel_at_period_end) {
            throw ValidationException::withMessages([
                'quantity' => ['Active Cloud Premium is required to add store locations.'],
            ]);
        }

        $unitPrice = (int) config('capos_plans.cloud_premium.store_addon_monthly_price_centavos', 0);
        abort_if($unitPrice <= 0, 503, 'Store add-on pricing is not configured.');

        $invoice = BillingInvoice::create([
            'invoice_number' => 'INV-'.mb_strtoupper(Str::random(12)),
            'tenant_id' => $tenant->id,
            'subscription_id' => $subscription->id,
            'plan_code' => 'cloud_premium',
            'billing_cycle' => 'monthly',
            'amount_centavos' => $unitPrice * $data['quantity'],
            'currency' => 'PHP',
            'status' => 'open',
            'issued_at' => now(),
            'due_at' => now()->addDays(7),
            'metadata_json' => [
                'type' => 'store_addon',
                'quantity' => $data['quantity'],
                'unit_price_centavos' => $unitPrice,
            ],
        ]);

        return response()->json([
            'invoice' => $invoice,
            'checkout_session_id' => 'sandbox_'.(string) Str::uuid(),
            'mode' => 'sandbox_simulated',
        ], 201);
    }

    public function simulateCheckout(Request $request, TenantWorkspaceService $workspaces): JsonResponse
    {
        abort_unless($request->user()->role === 'tenant_admin', 403);
        if (config('capos.payment_mode') !== 'sandbox_simulated') {
            return response()->json([
                'error' => [
                    'code' => 'PAYMENT_MODE_DISABLED',
                    'message' => 'Simulated checkout is unavailable in the configured payment mode.',
                ],
            ], 403);
        }

        $data = $request->validate([
            'invoice_id' => ['required', 'integer'],
            'outcome' => ['required', 'in:succeeded,failed'],
        ]);
        $invoice = BillingInvoice::query()
            ->where('tenant_id', $workspaces->rootForUser($request->user())->id)
            ->findOrFail($data['invoice_id']);
        $secret = (string) config('capos.payment_webhook_secret', '');
        if ($secret === '') {
            return response()->json([
                'error' => [
                    'code' => 'SIMULATION_UNAVAILABLE',
                    'message' => 'Sandbox payment simulation is not configured on the server.',
                ],
            ], 503);
        }

        $payload = [
            'event' => $data['outcome'] === 'succeeded' ? 'payment.succeeded' : 'payment.failed',
            'provider_reference' => 'sandbox_'.Str::uuid(),
            'invoice_number' => $invoice->invoice_number,
        ];
        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $signature = hash_hmac('sha256', $body, $secret);
        $webhookRequest = Request::create(
            '/api/v1/billing/webhooks/simulated',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            $body,
        );
        $webhookRequest->headers->set('X-Capos-Webhook-Signature', $signature);
        $webhookResponse = $this->webhook($webhookRequest);

        if ($webhookResponse->getStatusCode() >= HttpResponse::HTTP_BAD_REQUEST) {
            return $webhookResponse;
        }

        return response()->json([
            'result' => $webhookResponse->getData(true),
            'invoice' => $invoice->fresh(),
            'subscription' => TenantSubscription::query()
                ->where('tenant_id', $invoice->tenant_id)
                ->first(),
        ]);
    }

    public function downgrade(Request $request, TenantWorkspaceService $workspaces): JsonResponse
    {
        abort_unless($request->user()->role === 'tenant_admin', 403);
        $data = $request->validate([
            'plan_code' => ['required', 'in:starter_free,cloud_standard,cloud_premium'],
        ]);
        $tenant = $workspaces->rootForUser($request->user());
        $subscription = TenantSubscription::query()->firstOrCreate(
            ['tenant_id' => $tenant->id],
            ['plan_code' => 'starter_free', 'status' => 'active', 'billing_cycle' => 'monthly'],
        );
        $planRank = [
            'starter_free' => 0,
            'cloud_standard' => 1,
            'cloud_premium' => 2,
        ];
        if ($planRank[$data['plan_code']] >= ($planRank[$subscription->plan_code] ?? 0)) {
            throw ValidationException::withMessages([
                'plan_code' => ['Select a lower-tier plan to downgrade.'],
            ]);
        }

        $subscription->update([
            'plan_code' => $data['plan_code'],
            'status' => 'active',
            'cancel_at_period_end' => false,
            'grace_period_ends_at' => null,
            'cancelled_at' => null,
        ]);

        return response()->json(['subscription' => $subscription->fresh()]);
    }

    public function cancel(Request $request, TenantWorkspaceService $workspaces): JsonResponse
    {
        abort_unless($request->user()->role === 'tenant_admin', 403);
        $tenant = $workspaces->rootForUser($request->user());
        $subscription = TenantSubscription::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $subscription->update([
            'cancel_at_period_end' => true,
            'cancelled_at' => now(),
        ]);

        return response()->json(['subscription' => $subscription->fresh()]);
    }

    public function invoices(Request $request, TenantWorkspaceService $workspaces): JsonResponse
    {
        $tenant = $workspaces->rootForUser($request->user());

        return response()->json([
            'invoices' => BillingInvoice::query()->where('tenant_id', $tenant->id)
                ->latest('issued_at')->limit(100)->get(),
        ]);
    }

    public function webhook(Request $request): JsonResponse
    {
        if (config('capos.payment_mode') !== 'sandbox_simulated') {
            return response()->json([
                'error' => [
                    'code' => 'PAYMENT_MODE_DISABLED',
                    'message' => 'Simulated webhooks are unavailable in the configured payment mode.',
                ],
            ], 403);
        }

        $rawBody = $request->getContent();
        $signature = (string) $request->header('X-Capos-Webhook-Signature', '');
        $secret = (string) config('capos.payment_webhook_secret', '');
        $expected = hash_hmac('sha256', $rawBody, $secret);
        if ($signature === '' || $secret === '' || ! hash_equals($expected, $signature)) {
            return response()->json([
                'error' => ['code' => 'INVALID_WEBHOOK_SIGNATURE', 'message' => 'Invalid webhook signature.'],
            ], 401);
        }

        $decoded = json_decode($rawBody, true);
        $payload = Validator::make(is_array($decoded) ? $decoded : [], [
            'event' => ['required', 'in:payment.succeeded,payment.failed'],
            'provider_reference' => ['required', 'string', 'max:191'],
            'invoice_number' => ['required', 'string', 'max:191'],
        ])->validate();
        $event = $payload['event'];
        $providerReference = $payload['provider_reference'];
        $invoiceNumber = $payload['invoice_number'];
        $invoice = BillingInvoice::query()->where('invoice_number', $invoiceNumber)->firstOrFail();
        $existing = BillingPayment::query()->where('provider_reference', $providerReference)->first();
        if ($existing) {
            if ((int) $existing->invoice_id !== (int) $invoice->id) {
                return response()->json([
                    'error' => [
                        'code' => 'PROVIDER_REFERENCE_CONFLICT',
                        'message' => 'This provider reference is already associated with another invoice.',
                    ],
                ], 409);
            }

            return response()->json(['already_processed' => true]);
        }

        try {
            $result = $this->fulfillPayment($invoice, $event, $providerReference);
        } catch (UniqueConstraintViolationException) {
            $existing = BillingPayment::query()
                ->where('provider_reference', $providerReference)
                ->firstOrFail();
            if ((int) $existing->invoice_id !== (int) $invoice->id) {
                return response()->json([
                    'error' => [
                        'code' => 'PROVIDER_REFERENCE_CONFLICT',
                        'message' => 'This provider reference is already associated with another invoice.',
                    ],
                ], 409);
            }

            return response()->json(['already_processed' => true]);
        }

        if ($result === 'invoice_already_paid') {
            return response()->json([
                'error' => [
                    'code' => 'INVOICE_ALREADY_PAID',
                    'message' => 'This invoice has already been paid.',
                ],
            ], 409);
        }
        if ($result === 'provider_reference_conflict') {
            return response()->json([
                'error' => [
                    'code' => 'PROVIDER_REFERENCE_CONFLICT',
                    'message' => 'This provider reference is already associated with another invoice.',
                ],
            ], 409);
        }
        if ($result === 'store_addon_unavailable') {
            return response()->json([
                'error' => [
                    'code' => 'STORE_ADDON_UNAVAILABLE',
                    'message' => 'The Cloud Premium subscription is no longer eligible for this store add-on.',
                ],
            ], 409);
        }

        return response()->json(['already_processed' => $result === 'already_processed']);
    }

    private function fulfillPayment(BillingInvoice $invoice, string $event, string $providerReference): string
    {
        return DB::transaction(function () use ($invoice, $event, $providerReference): string {
            $invoice = BillingInvoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $existing = BillingPayment::query()
                ->where('provider_reference', $providerReference)
                ->first();
            if ($existing) {
                if ((int) $existing->invoice_id !== (int) $invoice->id) {
                    return 'provider_reference_conflict';
                }

                return 'already_processed';
            }
            if ($invoice->status === 'paid') {
                return 'invoice_already_paid';
            }

            $isStoreAddon = ($invoice->metadata_json['type'] ?? null) === 'store_addon';
            $storeAddonSubscription = null;
            $storeAddonQuantity = 0;
            if ($event === 'payment.succeeded' && $isStoreAddon) {
                $storeAddonSubscription = TenantSubscription::query()
                    ->where('tenant_id', $invoice->tenant_id)
                    ->lockForUpdate()
                    ->first();
                $storeAddonQuantity = (int) ($invoice->metadata_json['quantity'] ?? 0);
                $unitPrice = (int) ($invoice->metadata_json['unit_price_centavos'] ?? 0);

                if (! $storeAddonSubscription
                    || $storeAddonSubscription->plan_code !== 'cloud_premium'
                    || ! in_array($storeAddonSubscription->status, ['active', 'trialing'], true)
                    || $storeAddonSubscription->cancel_at_period_end
                    || $storeAddonQuantity < 1
                    || $unitPrice < 1
                    || $invoice->amount_centavos !== $storeAddonQuantity * $unitPrice) {
                    return 'store_addon_unavailable';
                }
            }

            if ($event === 'payment.succeeded') {
                BillingPayment::create([
                    'invoice_id' => $invoice->id,
                    'tenant_id' => $invoice->tenant_id,
                    'provider' => 'simulated_sandbox',
                    'provider_reference' => $providerReference,
                    'amount_centavos' => $invoice->amount_centavos,
                    'status' => 'succeeded',
                    'paid_at' => now(),
                    'payload_json' => ['event' => $event],
                ]);
                $invoice->update(['status' => 'paid', 'paid_at' => now()]);
                if ($isStoreAddon) {
                    TenantStoreAddon::create([
                        'tenant_id' => $invoice->tenant_id,
                        'subscription_id' => $storeAddonSubscription->id,
                        'invoice_id' => $invoice->id,
                        'quantity' => $storeAddonQuantity,
                        'starts_at' => now(),
                        'ends_at' => now()->addMonth(),
                    ]);
                } else {
                    TenantSubscription::query()->updateOrCreate(
                        ['tenant_id' => $invoice->tenant_id],
                        [
                            'plan_code' => $invoice->plan_code,
                            'billing_cycle' => $invoice->billing_cycle,
                            'status' => 'active',
                            'trial_ends_at' => null,
                            'current_period_start' => now(),
                            'current_period_end' => $invoice->billing_cycle === 'annual'
                                ? now()->addYear()
                                : now()->addMonth(),
                            'grace_period_ends_at' => null,
                            'cancel_at_period_end' => false,
                            'cancelled_at' => null,
                        ],
                    );
                    Tenant::query()
                        ->whereKey($invoice->tenant_id)
                        ->where('status', 'suspended')
                        ->where('suspension_reason', 'Subscription grace period expired.')
                        ->update([
                            'status' => 'active',
                            'suspended_at' => null,
                            'suspension_reason' => null,
                        ]);
                }
            } elseif ($event === 'payment.failed') {
                BillingPayment::create([
                    'invoice_id' => $invoice->id,
                    'tenant_id' => $invoice->tenant_id,
                    'provider' => 'simulated_sandbox',
                    'provider_reference' => $providerReference,
                    'amount_centavos' => $invoice->amount_centavos,
                    'status' => 'failed',
                    'payload_json' => ['event' => $event],
                ]);
                $invoice->update(['status' => 'failed']);
                if (! $isStoreAddon) {
                    TenantSubscription::query()->where('tenant_id', $invoice->tenant_id)->update([
                        'status' => 'past_due',
                        'grace_period_ends_at' => now()->addDays(7),
                    ]);
                }
            } else {
                throw ValidationException::withMessages([
                    'event' => ['Unsupported simulated payment event.'],
                ]);
            }

            return 'processed';
        });
    }
}
