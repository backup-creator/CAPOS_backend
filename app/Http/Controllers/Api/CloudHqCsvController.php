<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Csv\InventoryCsvService;
use App\Services\Csv\SalesCsvService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class CloudHqCsvController extends Controller
{
    public function inventoryExport(Request $request, InventoryCsvService $csv): Response
    {
        $content = $csv->export((int) $request->user()->tenant_id);

        return response($content)
            ->header('Content-Type', 'text/csv; charset=UTF-8')
            ->header('Content-Disposition', 'attachment; filename="inventory.csv"');
    }

    public function inventoryImportPreview(Request $request, InventoryCsvService $csv)
    {
        $request->validate([
            'file' => ['required', 'file'],
            'duplicate_mode' => ['required', 'in:FAIL_ON_DUPLICATE,SKIP_EXISTING,UPDATE_EXISTING'],
        ]);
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

    public function inventoryImportCommit(Request $request, InventoryCsvService $csv)
    {
        $data = $request->validate([
            'rows' => ['required', 'array'],
            'duplicate_mode' => ['required', 'in:FAIL_ON_DUPLICATE,SKIP_EXISTING,UPDATE_EXISTING'],
        ]);
        try {
            $result = $csv->commit(
                (int) $request->user()->tenant_id,
                $data['rows'],
                $data['duplicate_mode'],
            );

            return response()->json(['data' => $result]);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'rows' => [$exception->getMessage()],
            ]);
        }
    }

    public function salesExport(Request $request, SalesCsvService $csv): Response
    {
        $data = $request->validate([
            'store_uuid' => ['nullable', 'uuid'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $content = $csv->export(
            (int) $request->user()->tenant_id,
            $data['store_uuid'] ?? null,
            $data['from'] ?? null,
            $data['to'] ?? null,
        );

        return response($content)
            ->header('Content-Type', 'text/csv; charset=UTF-8')
            ->header('Content-Disposition', 'attachment; filename="sales.csv"');
    }
}
