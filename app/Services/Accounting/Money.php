<?php

namespace App\Services\Accounting;

use InvalidArgumentException;

class Money
{
    public function pesosToCentavos(string|int $amount): int
    {
        if (is_float($amount)) {
            $amount = number_format($amount, 2, '.', '');
        }

        $text = trim((string) $amount);
        if (! preg_match('/^-?\d+(?:\.\d{1,2})?$/', $text)) {
            throw new InvalidArgumentException('Invalid peso amount.');
        }

        $negative = str_starts_with($text, '-');
        $unsigned = ltrim($text, '-');
        [$pesos, $centavos] = array_pad(explode('.', $unsigned, 2), 2, '0');
        $centavos = str_pad(substr($centavos, 0, 2), 2, '0');
        $result = ((int) $pesos * 100) + (int) $centavos;

        return $negative ? -$result : $result;
    }

    public function centavosToPesos(int $centavos): string
    {
        $negative = $centavos < 0;
        $unsigned = abs($centavos);
        $pesos = intdiv($unsigned, 100);
        $remainder = $unsigned % 100;

        return ($negative ? '-' : '').$pesos.'.'.str_pad((string) $remainder, 2, '0', STR_PAD_LEFT);
    }
}
