<?php

declare(strict_types=1);

namespace app\service\commerce;

use JsonException;
use RuntimeException;

final class CanonicalPayload
{
    public static function json(array $payload): string
    {
        try {
            return json_encode(
                self::normalize($payload),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            );
        } catch (JsonException $exception) {
            throw new RuntimeException('请求参数不能序列化为规范 JSON。', 0, $exception);
        }
    }

    public static function hash(array $payload): string
    {
        return hash('sha256', self::json($payload));
    }

    private static function normalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            if (is_float($value) && !is_finite($value)) {
                throw new RuntimeException('请求参数不能包含无穷大或非数字浮点值。');
            }

            return $value;
        }

        if (array_is_list($value)) {
            return array_map(static fn (mixed $item): mixed => self::normalize($item), $value);
        }

        ksort($value, SORT_STRING);
        foreach ($value as $key => $item) {
            $value[$key] = self::normalize($item);
        }

        return $value;
    }
}
