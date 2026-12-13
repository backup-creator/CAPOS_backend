<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Csv\InventoryCsvService;
use App\Services\Csv\SalesCsvService;
use App\Services\StoreAccessService;
use App\Services\StoreInventoryService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class CloudHqCsvController extends Controller
{
    public function inventoryExport(
        Request $request,
        InventoryCsvService $csv,
        StoreAccessService $storeAccess,
        StoreInventoryService $inventory,
    ): Response {
        $data = $request->validate([
            'store_uuid' => ['nullable', 'uuid', Rule::exists('stores', 'store_uuid')->where('tenant_id', $request->user()->tenant_id)],
        ]);
        $store = $storeAccess->resolve($request->user(), $data['store_uuid'] ?? null);
        $content = $csv->export((int) $request->user()->tenant_id, $store, $inventory);

        return response($content)
            ->header('Content-Type', 'text/csv; charset=UTF-8')
            ->header('Content-Disposition', 'attachment; filename="inventory.csv"');
    }

    public function inventoryImportPreview(Request $request, InventoryCsvService $csv, StoreAccessService $storeAccess)
    {
        $data = $request->validate([
            'file' => ['required', 'file'],
            'duplicate_mode' => ['required', 'in:FAIL_ON_DUPLICATE,SKIP_EXISTING,UPDATE_EXISTING'],
            'store_uuid' => ['nullable', 'uuid', Rule::exists('stores', 'store_uuid')->where('tenant_id', $request->user()->tenant_id)],
        ]);
        $storeAccess->resolve($request->user(), $data['store_uuid'] ?? null);
        try {
            $rows = $csv->parse((string) file_get_contents($request->file('file')->getRealPath()));

            return response()->json([
                'data' => [
                    'duplicate_mode' => $request->string('duplicate_mode')->toString(),
                    'row_count' => count($rows),
                    'rows' => $rows,
                ],
            ]);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'file' => [$exception->getMessage()],
            ]);
        }
    }

    public function inventoryImportCommit(
        Request $request,
        InventoryCsvService $csv,
        StoreAccessService $storeAccess,
        StoreInventoryService $inventory,
    ) {
        $data = $request->validate([
            'rows' => ['required', 'array'],
            'duplicate_mode' => ['required', 'in:FAIL_ON_DUPLICATE,SKIP_EXISTING,UPDATE_EXISTING'],
            'store_uuid' => ['nullable', 'uuid', Rule::exists('stores', 'store_uuid')->where('tenant_id', $request->user()->tenant_id)],
        ]);
        $store = $storeAccess->resolve($request->user(), $data['store_uuid'] ?? null);
        try {
            $result = $csv->commit(
                (int) $request->user()->tenant_id,
                $store,
                $data['rows'],
                $data['duplicate_mode'],
                $inventory,
            );

            return response()->json(['data' => $result]);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'rows' => [$exception->getMessage()],
            ]);
        }
    }

    public function salesExport(
        Request $request,
        SalesCsvService $csv,
        StoreAccessService $storeAccess,
    ): Response {
        $data = $request->validate([
            'store_uuid' => ['nullable', 'uuid'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $store = $storeAccess->resolve($request->user(), $data['store_uuid'] ?? null);
        $content = $csv->export(
            (int) $request->user()->tenant_id,
            $store->store_uuid,
            $data['from'] ?? null,
            $data['to'] ?? null,
        );

        return response($content)
            ->header('Content-Type', 'text/csv; charset=UTF-8')
            ->header('Content-Disposition', 'attachment; filename="sales.csv"');
    }
}
