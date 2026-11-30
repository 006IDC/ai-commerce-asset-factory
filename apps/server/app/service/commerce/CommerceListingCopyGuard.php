<?php

declare(strict_types=1);

namespace app\service\commerce;

use DomainException;

final class CommerceListingCopyGuard
{
    private const TEXT_LIMITS = [
        'title' => 60,
        'short_title' => 30,
        'merchant_recommendation' => 120,
        'product_introduction' => 500,
        'detail_description' => 3000,
        'specification_draft' => 1000,
    ];

    private const COPY_FIELDS = [
        'title',
        'short_title',
        'merchant_recommendation',
        'selling_points',
        'product_introduction',
        'detail_description',
        'specification_draft',
    ];

    /** @return array{copy:array<string,mixed>,provenance:array<string,list<string>>} */
    public function parse(string $content, array $dossier): array
    {
        $content = trim($content);
        if ($content === '' || !str_starts_with($content, '{') || !str_ends_with($content, '}')) {
            throw new DomainException('AI 文案必须返回单个 JSON 对象，不能包含 Markdown 或解释。');
        }
        $decoded = json_decode($content, true);
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new DomainException('AI 文案返回格式无法识别。');
        }

        return $this->normalize($decoded, $dossier);
    }

    /** @return array{copy:array<string,mixed>,provenance:array<string,list<string>>} */
    public function manual(array $copy, array $dossier): array
    {
        $allowed = $this->allowedSourcePaths($dossier);
        $copy['source_paths'] = array_fill_keys(self::COPY_FIELDS, $allowed);

        return $this->normalize($copy, $dossier);
    }

    /** @return array{copy:array<string,mixed>,provenance:array<string,list<string>>} */
    public function validateStored(array $copy, array $provenance, array $dossier): array
    {
        $copy['source_paths'] = $provenance;

        return $this->normalize($copy, $dossier);
    }

    public function sourceHash(array $dossier): string
    {
        return CanonicalPayload::hash([
            'title' => (string) ($dossier['title'] ?? ''),
            'category_ref' => (string) ($dossier['category_ref'] ?? ''),
            'skus' => (array) ($dossier['skus'] ?? []),
            'facts' => (array) ($dossier['facts'] ?? []),
            'images' => (array) ($dossier['images'] ?? []),
            'qualification_status' => (string) ($dossier['qualification_status'] ?? ''),
            'qualifications' => (array) ($dossier['qualifications'] ?? []),
            'fulfillment' => (array) ($dossier['fulfillment'] ?? []),
            'provenance' => (array) ($dossier['provenance'] ?? []),
            'supply_ref' => (string) ($dossier['supply_ref'] ?? ''),
            'supply_version' => (string) ($dossier['supply_version'] ?? ''),
            'version' => (int) ($dossier['version'] ?? 0),
        ]);
    }

    /** @return list<string> */
    public function allowedSourcePaths(array $dossier): array
    {
        $paths = [];
        foreach ((array) ($dossier['provenance'] ?? []) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $path = trim((string) ($entry['source_path'] ?? ''));
            if ($path !== '') {
                $paths[] = $path;
            }
        }
        $paths = array_values(array_unique($paths));
        sort($paths, SORT_STRING);
        if ($paths === []) {
            throw new DomainException('商品资料没有可供文案引用的字段来源。');
        }

        return $paths;
    }

    /** @return array{copy:array<string,mixed>,provenance:array<string,list<string>>} */
    private function normalize(array $payload, array $dossier): array
    {
        $expected = array_merge(self::COPY_FIELDS, ['source_paths']);
        $missing = array_values(array_diff($expected, array_keys($payload)));
        $extra = array_values(array_diff(array_keys($payload), $expected));
        if ($missing !== [] || $extra !== []) {
            throw new DomainException('上架文案字段不完整或包含未约定字段。');
        }

        $copy = [];
        foreach (self::TEXT_LIMITS as $field => $limit) {
            if (!is_scalar($payload[$field] ?? null)) {
                throw new DomainException('上架文案字段类型不正确：' . $field);
            }
            $value = trim((string) $payload[$field]);
            if ($value === '' || mb_strlen($value) > $limit) {
                throw new DomainException('上架文案字段为空或过长：' . $field);
            }
            $copy[$field] = $value;
        }

        $points = $payload['selling_points'] ?? null;
        if (!is_array($points) || !array_is_list($points)) {
            throw new DomainException('商品卖点必须是列表。');
        }
        $points = array_values(array_unique(array_filter(array_map(
            static fn (mixed $point): string => is_scalar($point) ? trim((string) $point) : '',
            $points
        ))));
        if ($points === [] || count($points) > 5) {
            throw new DomainException('商品卖点需填写 1 至 5 条。');
        }
        foreach ($points as $point) {
            if (mb_strlen($point) > 80) {
                throw new DomainException('单条商品卖点不能超过 80 个字符。');
            }
        }
        $copy['selling_points'] = $points;

        $allowed = array_flip($this->allowedSourcePaths($dossier));
        $sourcePaths = $payload['source_paths'] ?? null;
        if (!is_array($sourcePaths) || array_is_list($sourcePaths)) {
            throw new DomainException('上架文案缺少字段来源映射。');
        }
        $provenance = [];
        foreach (self::COPY_FIELDS as $field) {
            $paths = $sourcePaths[$field] ?? null;
            if (!is_array($paths) || !array_is_list($paths)) {
                throw new DomainException('上架文案字段缺少来源：' . $field);
            }
            $paths = array_values(array_unique(array_filter(array_map(
                static fn (mixed $path): string => is_scalar($path) ? trim((string) $path) : '',
                $paths
            ))));
            if ($paths === []) {
                throw new DomainException('上架文案字段缺少来源：' . $field);
            }
            foreach ($paths as $path) {
                if (!isset($allowed[$path])) {
                    throw new DomainException('上架文案引用了未确认的字段来源。');
                }
            }
            sort($paths, SORT_STRING);
            $provenance[$field] = $paths;
        }

        $sourceText = CanonicalPayload::json([
            'title' => (string) ($dossier['title'] ?? ''),
            'category_ref' => (string) ($dossier['category_ref'] ?? ''),
            'skus' => (array) ($dossier['skus'] ?? []),
            'facts' => (array) ($dossier['facts'] ?? []),
            'qualifications' => (array) ($dossier['qualifications'] ?? []),
            'fulfillment' => (array) ($dossier['fulfillment'] ?? []),
        ]);
        foreach ($this->riskyTokens(implode("\n", array_merge(
            array_map('strval', array_diff_key($copy, ['selling_points' => true])),
            $copy['selling_points']
        ))) as $token) {
            if (!in_array($token, $this->riskyTokens($sourceText), true)) {
                throw new DomainException('上架文案包含未在已确认资料中出现的数字或参数：' . $token);
            }
        }

        ksort($copy, SORT_STRING);
        ksort($provenance, SORT_STRING);

        return ['copy' => $copy, 'provenance' => $provenance];
    }

    /** @return list<string> */
    private function riskyTokens(string $text): array
    {
        preg_match_all('/(?<![\p{L}\p{N}])\d+(?:\.\d+)?\s*(?:%|元|¥|cm|mm|kg|g|ml|l|片|件|支|个|天|小时|分钟|码|寸|色|款|倍|级|年|月|日)?(?![\p{L}\p{N}])/iu', $text, $matches);
        $tokens = array_map(
            static fn (string $token): string => strtolower((string) preg_replace('/\s+/u', '', trim($token))),
            (array) ($matches[0] ?? [])
        );

        return array_values(array_unique(array_filter($tokens)));
    }
}
