<?php

declare(strict_types=1);

namespace app\service\commerce;

use app\support\Web;
use DomainException;
use InvalidArgumentException;
use think\facade\Db;

final class CommerceSupplyRepository
{
    private const ALLOWED_SOURCES = [
        'merchant_input',
        'merchant_file',
        'authorized_supplier_api',
        'authorized_erp',
        'official_api',
    ];

    public function register(int $merchantId, array $supply): array
    {
        if ($merchantId <= 0) {
            throw new InvalidArgumentException('商户标识无效。');
        }
        foreach (['supply_ref', 'supply_version', 'source_type', 'title', 'category_ref', 'qualification_status'] as $field) {
            if (trim((string) ($supply[$field] ?? '')) === '') {
                throw new InvalidArgumentException("合法货源缺少 {$field}。");
            }
        }
        if (!in_array((string) $supply['source_type'], self::ALLOWED_SOURCES, true)) {
            throw new InvalidArgumentException('货源必须来自商家确认、官方接口或已获授权的供应方。');
        }
        if (!in_array((string) $supply['qualification_status'], ['pending', 'verified', 'not_required'], true)) {
            throw new InvalidArgumentException('货源资质状态无效。');
        }
        foreach (['skus', 'facts', 'images', 'qualifications', 'fulfillment', 'provenance'] as $field) {
            if (!is_array($supply[$field] ?? null)) {
                throw new InvalidArgumentException("货源 {$field} 必须是结构化资料。");
            }
        }
        if ($supply['skus'] === [] || $supply['facts'] === [] || $supply['provenance'] === []) {
            throw new InvalidArgumentException('货源必须包含 SKU、商品硬事实和字段来源。');
        }
        foreach ($supply['skus'] as $index => $sku) {
            if (!is_array($sku)
                || trim((string) ($sku['sku_ref'] ?? '')) === ''
                || !is_numeric($sku['price'] ?? null)
                || !is_numeric($sku['inventory'] ?? null)
                || (float) ($sku['price'] ?? -1) < 0
                || (int) ($sku['inventory'] ?? -1) < 0
                || (float) (int) ($sku['inventory'] ?? -1) !== (float) ($sku['inventory'] ?? -1)) {
                throw new InvalidArgumentException("货源 SKU {$index} 的编号、价格或库存无效。");
            }
        }
        foreach ($supply['images'] as $index => $image) {
            if (!is_array($image)) {
                throw new InvalidArgumentException("货源图片 {$index} 的资料无效。");
            }
            $assetRef = trim((string) ($image['asset_ref'] ?? ''));
            if ($assetRef === '' || strlen($assetRef) > 1000 || str_contains($assetRef, "\0")) {
                throw new InvalidArgumentException("货源图片 {$index} 的素材引用无效。");
            }
            $fileUrl = trim((string) ($image['file_url'] ?? ''));
            if ($fileUrl !== '' && !$this->validReferenceUrl($fileUrl)) {
                throw new InvalidArgumentException("货源图片 {$index} 的文件地址不安全。");
            }
            if (($image['usage_authorized'] ?? false) !== true) {
                throw new InvalidArgumentException("货源图片 {$index} 尚未确认使用授权。");
            }
        }

        $stored = [
            'merchant_id' => $merchantId,
            'supply_ref' => trim((string) $supply['supply_ref']),
            'supply_version' => trim((string) $supply['supply_version']),
            'source_type' => trim((string) $supply['source_type']),
            'title' => trim((string) $supply['title']),
            'category_ref' => trim((string) $supply['category_ref']),
            'skus_json' => CanonicalPayload::json($supply['skus']),
            'facts_json' => CanonicalPayload::json($supply['facts']),
            'images_json' => CanonicalPayload::json($supply['images']),
            'qualification_status' => trim((string) $supply['qualification_status']),
            'qualifications_json' => CanonicalPayload::json($supply['qualifications']),
            'fulfillment_json' => CanonicalPayload::json($supply['fulfillment']),
            'provenance_json' => CanonicalPayload::json($supply['provenance']),
            'status' => 'active',
        ];
        $existing = Db::name('commerce_supply_items')
            ->where('merchant_id', $merchantId)
            ->where('supply_ref', $stored['supply_ref'])
            ->where('supply_version', $stored['supply_version'])
            ->find();
        if ($existing) {
            foreach ($stored as $field => $value) {
                if ((string) ($existing[$field] ?? '') !== (string) $value) {
                    throw new DomainException('同一货源版本已经存在且内容不同，请创建新版本。');
                }
            }

            return $this->item($merchantId, (int) $existing['id']);
        }

        $now = Web::now();
        $id = (int) Db::name('commerce_supply_items')->insertGetId($stored + [
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->item($merchantId, $id);
    }

    public function deactivate(int $merchantId, int $supplyItemId): array
    {
        $this->owned($merchantId, $supplyItemId);
        Db::name('commerce_supply_items')->where('id', $supplyItemId)->update([
            'status' => 'inactive',
            'updated_at' => Web::now(),
        ]);

        return $this->item($merchantId, $supplyItemId);
    }

    public function item(int $merchantId, int $supplyItemId): array
    {
        return $this->decodeRow($this->owned($merchantId, $supplyItemId));
    }

    /** @return list<array> */
    public function items(int $merchantId, bool $activeOnly = false, int $limit = 100): array
    {
        $query = Db::name('commerce_supply_items')->where('merchant_id', $merchantId);
        if ($activeOnly) {
            $query->where('status', 'active');
        }
        $rows = $query->order('id', 'desc')->limit(max(1, min(200, $limit)))->select()->toArray();

        return array_map(fn (array $row): array => $this->decodeRow($row), $rows);
    }

    /** @return list<array> */
    public function matchableItems(int $merchantId, int $limit = 100): array
    {
        $rows = Db::name('commerce_supply_items')
            ->where('merchant_id', $merchantId)
            ->where('status', 'active')
            ->whereIn('qualification_status', ['verified', 'not_required'])
            ->order('id', 'desc')
            ->limit(max(1, min(200, $limit)))
            ->select()
            ->toArray();

        return array_map(fn (array $row): array => $this->decodeRow($row), $rows);
    }

    private function owned(int $merchantId, int $supplyItemId): array
    {
        $row = Db::name('commerce_supply_items')
            ->where('id', $supplyItemId)
            ->where('merchant_id', $merchantId)
            ->find();
        if (!$row) {
            throw new DomainException('货源不存在或不属于当前商户。');
        }

        return $row;
    }

    private function decodeRow(array $row): array
    {
        foreach (['skus', 'facts', 'images', 'qualifications', 'fulfillment', 'provenance'] as $field) {
            $decoded = json_decode((string) $row[$field . '_json'], true);
            $row[$field] = is_array($decoded) ? $decoded : [];
            unset($row[$field . '_json']);
        }

        return $row;
    }

    private function validReferenceUrl(string $url): bool
    {
        if ($url === '' || str_starts_with($url, '//') || str_contains($url, "\0") || str_contains($url, '..')) {
            return false;
        }
        if (str_starts_with($url, '/')) {
            return true;
        }

        return filter_var($url, FILTER_VALIDATE_URL) !== false
            && strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https'
            && parse_url($url, PHP_URL_USER) === null
            && parse_url($url, PHP_URL_PASS) === null;
    }
}
