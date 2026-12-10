<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PosPinService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PosPinController extends Controller
{
    public function verify(Request $request, PosPinService $pins): JsonResponse
    {
        $data = $request->validate([
            'pin' => ['required', 'digits_between:4,6'],
            'user_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where('tenant_id', $request->user()->tenant_id),
            ],
        ]);

        $matches = $pins->matchingUsers($data['pin'], $data['user_id'] ?? null)
            ->map(fn ($user): array => $pins->verificationPayload($user, $data['pin']))
            ->values();

        if ($matches->isEmpty()) {
            throw ValidationException::withMessages(['pin' => ['That POS PIN is not valid for an active team member.']]);
        }

        return response()->json(['matches' => $matches]);
    }
}
