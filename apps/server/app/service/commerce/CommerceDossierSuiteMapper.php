<?php

declare(strict_types=1);

namespace app\service\commerce;

use DomainException;

final class CommerceDossierSuiteMapper
{
    /**
     * Map a confirmed dossier into the existing product-suite brief contract.
     * This method is pure: persistence, safety checks, plan limits, billing and
     * generation remain owned by the existing Studio flow.
     *
     * @return array{name:string,category:string,confirmed_facts:string,selling_points:list<string>,references:list<array{url:string,backup_url:string}>,dossier_id:int,dossier_version:int}
     */
    public function map(array $dossier): array
    {
        if ((string) ($dossier['status'] ?? '') !== 'confirmed'
            || (int) ($dossier['id'] ?? 0) <= 0
            || (int) ($dossier['version'] ?? 0) <= 0) {
            throw new DomainException('只有已确认且版本有效的商品资料包可以进入套图。');
        }
        $title = trim((string) ($dossier['title'] ?? ''));
        $category = trim((string) ($dossier['category_ref'] ?? ''));
        if ($title === '' || $category === '') {
            throw new DomainException('商品资料包缺少已确认名称或类目。');
        }

        $references = [];
        foreach ((array) ($dossier['images'] ?? []) as $image) {
            if (!is_array($image) || ($image['usage_authorized'] ?? false) !== true) {
                continue;
            }
            $url = trim((string) ($image['file_url'] ?? $image['url'] ?? ''));
            if (!$this->validReferenceUrl($url)) {
                continue;
            }
            $backupUrl = trim((string) ($image['backup_file_url'] ?? $image['backup_url'] ?? ''));
            $references[] = [
                'url' => $url,
                'backup_url' => $this->validReferenceUrl($backupUrl) ? $backupUrl : '',
            ];
        }
        $references = array_slice($references, 0, 6);
        if ($references === []) {
            throw new DomainException('商品资料包还没有可供套图使用的已授权参考图。');
        }

        $factLines = [];
        $this->appendFacts($factLines, (array) ($dossier['facts'] ?? []), '商品');
        foreach ((array) ($dossier['skus'] ?? []) as $index => $sku) {
            if (is_array($sku)) {
                $this->appendFacts($factLines, $sku, 'SKU ' . ($index + 1));
            }
        }
        $factLines[] = '资质状态：' . trim((string) ($dossier['qualification_status'] ?? ''));
        $this->appendFacts($factLines, (array) ($dossier['fulfillment'] ?? []), '履约');
        $confirmedFacts = mb_strimwidth(implode("\n", array_values(array_unique(array_filter($factLines)))), 0, 4000, '');
        if ($confirmedFacts === '') {
            throw new DomainException('商品资料包没有可用于套图的已确认事实。');
        }

        $confirmedCopy = (string) ($dossier['copy_status'] ?? '') === 'confirmed'
            ? (array) ($dossier['copy_payload'] ?? [])
            : [];

        return [
            'name' => mb_strimwidth($title, 0, 160, ''),
            'category' => mb_strimwidth($category, 0, 100, ''),
            'confirmed_facts' => $confirmedFacts,
            'selling_points' => array_values(array_filter(array_map(
                static fn (mixed $point): string => is_scalar($point) ? trim((string) $point) : '',
                (array) ($confirmedCopy['selling_points'] ?? [])
            ))),
            'references' => $references,
            'dossier_id' => (int) $dossier['id'],
            'dossier_version' => (int) $dossier['version'],
        ];
    }

    /** @param list<string> $lines */
    private function appendFacts(array &$lines, array $facts, string $prefix): void
    {
        foreach ($facts as $key => $value) {
            $label = $prefix . ' / ' . trim((string) $key);
            if (is_array($value)) {
                $this->appendFacts($lines, $value, $label);
                continue;
            }
            if ($value === null || $value === '') {
                continue;
            }
            if (is_bool($value)) {
                $value = $value ? '是' : '否';
            } elseif (!is_scalar($value)) {
                continue;
            }
            $lines[] = $label . '：' . trim((string) $value);
        }
    }

    private function validReferenceUrl(string $url): bool
    {
        if ($url === '' || str_starts_with($url, '//')) {
            return false;
        }
        if (str_starts_with($url, '/')) {
            return !str_contains($url, "\0") && !str_contains($url, '..');
        }
        if (filter_var($url, FILTER_VALIDATE_URL) === false
            || strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https'
            || parse_url($url, PHP_URL_USER) !== null
            || parse_url($url, PHP_URL_PASS) !== null) {
            return false;
        }

        return true;
    }
}
