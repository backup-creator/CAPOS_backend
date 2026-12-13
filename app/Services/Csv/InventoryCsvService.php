<?php

namespace App\Services\Csv;

use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Services\StoreInventoryService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class InventoryCsvService
{
    public const HEADER = [
        'sku', 'barcode', 'name', 'category', 'selling_price', 'stock_qty',
        'track_inventory', 'is_sc_pwd_eligible', 'variants_json', 'cost_price', 'reorder_level',
    ];

    public function export(int $tenantId, Store $store, StoreInventoryService $inventory): string
    {
        $rows = [$this->header()];
        $products = Product::query()
            ->with('category')
            ->where('tenant_id', $tenantId)
            ->orderBy('name')
            ->get();
        $stockLevels = $inventory->stockLevelsFor($store);
        foreach ($products as $product) {
            $rows[] = [
                $product->sku,
                $product->barcode,
                $product->name,
                $product->category?->name,
                number_format((float) $product->selling_price, 2, '.', ''),
                number_format($stockLevels[(int) $product->id] ?? 0, 2, '.', ''),
                $product->track_inventory ? '1' : '0',
                $product->is_sc_pwd_eligible ? '1' : '0',
                json_encode($product->variants->map(fn ($variant): array => [
                    'name' => $variant->name,
                    'sku' => $variant->sku,
                    'barcode' => $variant->barcode,
                    'selling_price' => (float) $variant->selling_price,
                    'cost_price' => (float) $variant->cost_price,
                ])->values()->all(), JSON_UNESCAPED_SLASHES),
                number_format((float) $product->cost_price, 2, '.', ''),
                $product->reorder_level === null
                    ? ''
                    : number_format((float) $product->reorder_level, 2, '.', ''),
            ];
        }

        return "\xEF\xBB\xBF".$this->serialize($rows);
    }

    public function parse(string $content): array
    {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
        $content = str_replace(["\r\n", "\r"], "\n", $content);
        $rows = $this->parseCsvRows($content);
        if ($rows === []) {
            throw new InvalidArgumentException('CSV is empty.');
        }
        $header = array_map(fn (string $value): string => trim($value), array_shift($rows));
        if ($header !== self::HEADER) {
            throw new InvalidArgumentException('Inventory CSV header does not match the required header.');
        }

        $seenSku = [];
        $seenBarcode = [];
        $parsed = [];
        foreach ($rows as $rowIndex => $row) {
            if ($row === [] || (count($row) === 1 && trim((string) $row[0]) === '')) {
                continue;
            }
            if (count($row) !== count(self::HEADER)) {
                throw new InvalidArgumentException('CSV row '.($rowIndex + 2).' has '.count($row).' fields.');
            }
            $record = array_combine(self::HEADER, $row);
            $sku = mb_strtolower(trim((string) $record['sku']));
            $barcode = mb_strtolower(trim((string) $record['barcode']));
            if ($sku !== '' && isset($seenSku[$sku])) {
                throw new InvalidArgumentException('Duplicate SKU in CSV: '.$record['sku']);
            }
            if ($barcode !== '' && isset($seenBarcode[$barcode])) {
                throw new InvalidArgumentException('Duplicate barcode in CSV: '.$record['barcode']);
            }
            if ($sku !== '') {
                $seenSku[$sku] = true;
            }
            if ($barcode !== '') {
                $seenBarcode[$barcode] = true;
            }
            if ($record['variants_json'] !== '' && json_decode((string) $record['variants_json'], true) === null
                && mb_strtolower(trim((string) $record['variants_json'])) !== 'null') {
                throw new InvalidArgumentException('Invalid variants_json on CSV row '.($rowIndex + 2).'.');
            }
            $parsed[] = $record;
        }

        return $parsed;
    }

    public function commit(
        int $tenantId,
        Store $store,
        array $rows,
        string $mode,
        StoreInventoryService $inventory,
    ): array {
        if (! in_array($mode, ['FAIL_ON_DUPLICATE', 'SKIP_EXISTING', 'UPDATE_EXISTING'], true)) {
            throw new InvalidArgumentException('Invalid duplicate mode.');
        }

        return DB::transaction(function () use ($tenantId, $store, $rows, $mode, $inventory): array {
            $created = 0;
            $updated = 0;
            $skipped = 0;
            foreach ($rows as $row) {
                $sku = trim((string) $row['sku']);
                $barcode = trim((string) $row['barcode']);
                $name = trim((string) $row['name']);
                $query = Product::query()->where('tenant_id', $tenantId);
                $existing = null;
                if ($sku !== '') {
                    $existing = (clone $query)->whereRaw('LOWER(sku) = ?', [mb_strtolower($sku)])->first();
                }
                if (! $existing && $barcode !== '') {
                    $existing = (clone $query)->whereRaw('LOWER(barcode) = ?', [mb_strtolower($barcode)])->first();
                }
                if (! $existing && $sku === '' && $name !== '') {
                    $existing = (clone $query)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
                }
                if ($existing && $mode === 'FAIL_ON_DUPLICATE') {
                    throw new InvalidArgumentException('Duplicate product: '.$name);
                }
                if ($existing && $mode === 'SKIP_EXISTING') {
                    $skipped++;

                    continue;
                }

                $category = Category::query()
                    ->where('tenant_id', $tenantId)
                    ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim((string) $row['category']))])
                    ->first();
                if (! $category) {
                    throw new InvalidArgumentException('Unknown category: '.$row['category']);
                }

                $values = [
                    'tenant_id' => $tenantId,
                    'category_id' => $category->id,
                    'sku' => $sku ?: null,
                    'barcode' => $barcode ?: null,
                    'name' => $name,
                    'selling_price' => (float) $row['selling_price'],
                    'track_inventory' => (bool) ((int) $row['track_inventory']),
                    'is_sc_pwd_eligible' => (bool) ((int) $row['is_sc_pwd_eligible']),
                    'cost_price' => (float) $row['cost_price'],
                    'reorder_level' => $row['reorder_level'] === '' ? null : (float) $row['reorder_level'],
                    'cost_price_centavos' => $this->pesoToCentavos((string) $row['cost_price']),
                ];
                if ($existing) {
                    $existing->update($values);
                    $updated++;
                } else {
                    $existing = Product::create([...$values, 'stock_qty' => 0, 'is_active' => true]);
                    $created++;
                }
                $stockChange = (float) $row['stock_qty'] - $inventory->stockFor($store, (int) $existing->id);
                if ($stockChange !== 0.0) {
                    $inventory->change($existing, $store, $stockChange);
                }
            }

            return [
                'created' => $created,
                'updated' => $updated,
                'skipped' => $skipped,
            ];
        });
    }

    private function header(): array
    {
        return self::HEADER;
    }

    private function serialize(array $rows): string
    {
        $stream = fopen('php://temp', 'r+');
        foreach ($rows as $row) {
            fputcsv($stream, $row, ',', '"', '\\');
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return str_replace("\n", "\r\n", str_replace("\r\n", "\n", $csv));
    }

    private function parseCsvRows(string $content): array
    {
        $rows = [];
        $row = [];
        $field = '';
        $inQuotes = false;
        $afterClosingQuote = false;
        $length = mb_strlen($content);

        for ($i = 0; $i < $length; $i++) {
            $char = mb_substr($content, $i, 1);
            if ($inQuotes) {
                if ($char === '"') {
                    if (mb_substr($content, $i + 1, 1) === '"') {
                        $field .= '"';
                        $i++;
                    } else {
                        $inQuotes = false;
                        $afterClosingQuote = true;
                    }
                } else {
                    $field .= $char;
                }

                continue;
            }
            if ($afterClosingQuote) {
                if ($char === ',') {
                    $row[] = $field;
                    $field = '';
                    $afterClosingQuote = false;
                } elseif ($char === "\n") {
                    $row[] = $field;
                    $rows[] = $row;
                    $row = [];
                    $field = '';
                    $afterClosingQuote = false;
                } elseif ($char === ' ' || $char === "\t") {
                    continue;
                } else {
                    throw new InvalidArgumentException('Unexpected character after closing CSV quote.');
                }

                continue;
            }
            if ($char === '"' && $field === '') {
                $inQuotes = true;
            } elseif ($char === '"') {
                throw new InvalidArgumentException('Unexpected quote in unquoted CSV field.');
            } elseif ($char === ',') {
                $row[] = $field;
                $field = '';
            } elseif ($char === "\n") {
                $row[] = $field;
                $rows[] = $row;
                $row = [];
                $field = '';
            } else {
                $field .= $char;
            }
        }
        if ($inQuotes) {
            throw new InvalidArgumentException('Unclosed CSV quote.');
        }
        if ($field !== '' || $row !== [] || $afterClosingQuote) {
            $row[] = $field;
            $rows[] = $row;
        }

        return $rows;
    }

    private function pesoToCentavos(string $amount): int
    {
        $negative = str_starts_with($amount, '-');
        $unsigned = ltrim($amount, '-');
        [$pesos, $centavos] = array_pad(explode('.', $unsigned, 2), 2, '0');
        $centavos = str_pad(substr($centavos, 0, 2), 2, '0');
        $result = ((int) $pesos * 100) + (int) $centavos;

        return $negative ? -$result : $result;
    }
}
