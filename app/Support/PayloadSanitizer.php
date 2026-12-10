<?php

namespace App\Support;

class PayloadSanitizer
{
    public function sanitize(array $payload): array
    {
        $sanitized = [];
        foreach ($payload as $key => $value) {
            if (str_contains(mb_strtolower((string) $key), 'pin')) {
                continue;
            }
            $sanitized[$key] = is_array($value)
                ? $this->sanitize($value)
                : $value;
        }

        return $sanitized;
    }
}
