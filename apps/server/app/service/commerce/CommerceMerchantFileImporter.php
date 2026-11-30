<?php

declare(strict_types=1);

namespace app\service\commerce;

use app\support\Web;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use think\facade\Db;

final class CommerceMerchantFileImporter
{
    private const DATASET = 'category_opportunities';
    private const MAX_BYTES = 2 * 1024 * 1024;
    private const MAX_ROWS = 200;
    private const HEADERS = [
        '记录编号', '商品名称', '类目标识', '类目可经营', '市场需求评分', '竞争空间评分', '店铺匹配度评分',
        '统计开始', '统计结束', '采集时间',
    ];

    public function __construct(
        private readonly CommerceConnectionRepository $connections,
        private readonly CommerceEvidenceRepository $evidence,
    ) {
    }

    /** @return array{connection:array,run:array,record_count:int,replayed:bool} */
    public function import(
        int $merchantId,
        int $merchantUserId,
        string $content,
        string $originalName,
        string $sourceLabel,
        string $methodology,
        bool $authorizationConfirmed,
    ): array {
        $sourceLabel = mb_strimwidth(trim($sourceLabel), 0, 160, '');
        $methodology = mb_strimwidth(trim($methodology), 0, 500, '');
        if (!$authorizationConfirmed) {
            throw new DomainException('请先确认你有权使用和处理这份数据。');
        }
        if ($merchantId <= 0 || $merchantUserId <= 0 || $sourceLabel === '' || $methodology === '') {
            throw new InvalidArgumentException('导入来源、统计口径和当前用户不能为空。');
        }
        $userExists = Db::name('merchant_users')
            ->where('id', $merchantUserId)
            ->where('merchant_id', $merchantId)
            ->where('status', 'active')
            ->count() === 1;
        if (!$userExists) {
            throw new DomainException('当前商家用户不可用。');
        }

        $rows = $this->parse($content);
        $contentHash = hash('sha256', $content);
        $safeName = mb_strimwidth(trim(basename(str_replace('\\', '/', $originalName))), 0, 190, '');
        $safeName = $safeName !== '' ? $safeName : 'selection-data.csv';
        $connection = $this->connections->merchantFileSource($merchantId);
        $connectionId = (int) $connection['id'];
        $idempotencyKey = 'merchant-file:' . CanonicalPayload::hash([
            'merchant_id' => $merchantId,
            'content_hash' => $contentHash,
            'source_label' => $sourceLabel,
            'methodology' => $methodology,
            'schema' => 'studio-selection-csv-v1',
        ]);
        $existing = Db::name('commerce_sync_runs')->where('idempotency_key', $idempotencyKey)->find();
        if ($existing) {
            if ((int) $existing['merchant_id'] !== $merchantId
                || (int) $existing['connection_id'] !== $connectionId
                || (string) $existing['dataset'] !== self::DATASET
                || (string) $existing['status'] !== 'completed') {
                throw new DomainException('相同文件导入标识对应了不同任务，已拒绝覆盖。');
            }

            return [
                'connection' => $connection,
                'run' => $existing,
                'record_count' => (int) $existing['record_count'],
                'replayed' => true,
            ];
        }

        return Db::transaction(function () use (
            $merchantId,
            $merchantUserId,
            $connection,
            $connectionId,
            $rows,
            $contentHash,
            $safeName,
            $sourceLabel,
            $methodology,
            $idempotencyKey,
        ): array {
            $now = Web::now();
            $windowFrom = min(array_column($rows, 'metric_from'));
            $windowTo = max(array_column($rows, 'metric_to'));
            $checkpoint = [
                'source_type' => 'merchant_file',
                'schema' => 'studio-selection-csv-v1',
                'content_hash' => $contentHash,
                'original_filename' => $safeName,
                'source_label' => $sourceLabel,
                'methodology' => $methodology,
                'authorization_confirmed' => true,
                'authorized_by_user_id' => $merchantUserId,
            ];
            $runId = (int) Db::name('commerce_sync_runs')->insertGetId([
                'merchant_id' => $merchantId,
                'connection_id' => $connectionId,
                'connection_epoch' => (int) $connection['connection_epoch'],
                'dataset' => self::DATASET,
                'window_from' => $windowFrom,
                'window_to' => $windowTo,
                'idempotency_key' => $idempotencyKey,
                'status' => 'running',
                'attempts' => 1,
                'record_count' => 0,
                'checkpoint_json' => CanonicalPayload::json($checkpoint),
                'error_code' => null,
                'error_message' => null,
                'available_at' => $now,
                'started_at' => $now,
                'heartbeat_at' => $now,
                'finished_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $snapshotIds = [];
            foreach ($rows as $row) {
                $path = 'merchant_file.' . substr($contentHash, 0, 16) . '.row_' . $row['line'] . '.';
                $evidence = [];
                foreach (['demand', 'competition_gap', 'store_fit'] as $field) {
                    $evidence[] = [
                        'field' => 'features.' . $field,
                        'source_path' => $path . $field,
                        'observed_at' => $row['collected_at'],
                    ];
                }
                $features = [];
                foreach (['demand', 'competition_gap', 'store_fit'] as $field) {
                    $features[$field] = [
                        'value' => $row[$field],
                        'evidence' => ['source_path' => $path . $field, 'content_hash' => $contentHash],
                    ];
                }
                $snapshot = $this->evidence->storeSnapshot(
                    $merchantId,
                    $connectionId,
                    $runId,
                    self::DATASET,
                    $row['record_id'],
                    $row['collected_at'],
                    [
                        'selection_candidate' => [
                            'source_type' => 'merchant_file',
                            'title' => $row['title'],
                            'category_ref' => $row['category_ref'],
                            'methodology' => $methodology,
                            'metrics' => [
                                'demand_score' => $row['demand'] * 100,
                                'competition_gap_score' => $row['competition_gap'] * 100,
                                'store_fit_score' => $row['store_fit'] * 100,
                            ],
                            'evidence' => $evidence,
                            'features' => $features,
                            'gates' => ['category_allowed' => $row['category_allowed'], 'data_authorized' => true],
                        ],
                    ],
                    [
                        'source_type' => 'merchant_file',
                        'source_label' => $sourceLabel,
                        'content_hash' => $contentHash,
                        'schema' => 'studio-selection-csv-v1',
                        'authorization_confirmed' => true,
                        'authorized_by_user_id' => $merchantUserId,
                        'source_path_prefix' => $path,
                    ]
                );
                $snapshotIds[] = (int) $snapshot['id'];
            }

            $finishedAt = Web::now();
            $checkpoint['snapshot_ids'] = $snapshotIds;
            Db::name('commerce_sync_runs')->where('id', $runId)->where('status', 'running')->update([
                'status' => 'completed',
                'record_count' => count($snapshotIds),
                'checkpoint_json' => CanonicalPayload::json($checkpoint),
                'heartbeat_at' => $finishedAt,
                'finished_at' => $finishedAt,
                'updated_at' => $finishedAt,
            ]);
            Db::name('commerce_shop_connections')
                ->where('id', $connectionId)
                ->where('merchant_id', $merchantId)
                ->where('platform', 'merchant_file')
                ->update(['last_synced_at' => $finishedAt, 'updated_at' => $finishedAt]);

            $run = Db::name('commerce_sync_runs')->where('id', $runId)->find();
            if (!$run) {
                throw new DomainException('授权文件导入结果没有完成持久化。');
            }

            return [
                'connection' => $connection,
                'run' => $run,
                'record_count' => count($snapshotIds),
                'replayed' => false,
            ];
        });
    }

    /** @return list<array> */
    public function imports(int $merchantId, int $limit = 10): array
    {
        $rows = Db::name('commerce_sync_runs')->alias('r')
            ->join('commerce_shop_connections c', 'c.id = r.connection_id')
            ->where('r.merchant_id', $merchantId)
            ->where('c.platform', 'merchant_file')
            ->where('r.dataset', self::DATASET)
            ->order('r.id', 'desc')
            ->limit(max(1, min(30, $limit)))
            ->field('r.*')
            ->select()
            ->toArray();
        foreach ($rows as &$row) {
            $checkpoint = json_decode((string) ($row['checkpoint_json'] ?? '{}'), true);
            $checkpoint = is_array($checkpoint) ? $checkpoint : [];
            $row['source_label'] = trim((string) ($checkpoint['source_label'] ?? '商家授权文件'));
            $row['original_filename'] = trim((string) ($checkpoint['original_filename'] ?? 'selection-data.csv'));
            unset($row['checkpoint_json'], $row['idempotency_key']);
        }
        unset($row);

        return $rows;
    }

    public function template(): string
    {
        return "\xEF\xBB\xBF" . implode(',', self::HEADERS) . "\r\n";
    }

    /** @return list<array{line:int,record_id:string,title:string,category_ref:string,category_allowed:bool,demand:float,competition_gap:float,store_fit:float,metric_from:string,metric_to:string,collected_at:string}> */
    private function parse(string $content): array
    {
        $size = strlen($content);
        if ($size <= 0 || $size > self::MAX_BYTES || str_contains($content, "\0")) {
            throw new InvalidArgumentException('CSV 文件不能为空、不能超过 2MB，且必须是文本文件。');
        }
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }
        if (!mb_check_encoding($content, 'UTF-8')) {
            throw new InvalidArgumentException('CSV 文件必须使用 UTF-8 编码。');
        }
        $stream = fopen('php://temp', 'r+');
        if (!is_resource($stream)) {
            throw new \RuntimeException('暂时无法读取上传文件。');
        }
        fwrite($stream, $content);
        rewind($stream);
        $header = fgetcsv($stream, null, ',', '"', '');
        if (!is_array($header)) {
            fclose($stream);
            throw new InvalidArgumentException('CSV 文件缺少表头。');
        }
        $header = array_map(static fn (mixed $value): string => trim((string) $value), $header);
        if ($header !== self::HEADERS) {
            fclose($stream);
            throw new InvalidArgumentException('CSV 表头或顺序与 Studio 模板不一致，请重新下载空白模板。');
        }

        $rows = [];
        $recordIds = [];
        $line = 1;
        while (($values = fgetcsv($stream, null, ',', '"', '')) !== false) {
            $line++;
            if (count($values) === 1 && trim((string) $values[0]) === '') {
                continue;
            }
            if (count($values) !== count(self::HEADERS)) {
                fclose($stream);
                throw new InvalidArgumentException("CSV 第 {$line} 行列数不正确。");
            }
            if (count($rows) >= self::MAX_ROWS) {
                fclose($stream);
                throw new InvalidArgumentException('单次最多导入 200 条候选记录。');
            }
            $recordId = mb_strimwidth(trim((string) $values[0]), 0, 190, '');
            $title = mb_strimwidth(trim((string) $values[1]), 0, 160, '');
            $categoryRef = mb_strimwidth(trim((string) $values[2]), 0, 190, '');
            if ($recordId === '' || $title === '' || $categoryRef === '') {
                fclose($stream);
                throw new InvalidArgumentException("CSV 第 {$line} 行缺少记录编号、商品名称或类目标识。");
            }
            if (isset($recordIds[$recordId])) {
                fclose($stream);
                throw new InvalidArgumentException("CSV 第 {$line} 行记录编号重复。");
            }
            $recordIds[$recordId] = true;
            $categoryAllowed = trim((string) $values[3]);
            if (!in_array($categoryAllowed, ['是', '否'], true)) {
                fclose($stream);
                throw new InvalidArgumentException("CSV 第 {$line} 行类目可经营只能填写“是”或“否”。");
            }
            $metricFrom = $this->date((string) $values[7], $line, '统计开始');
            $metricTo = $this->date((string) $values[8], $line, '统计结束');
            $collectedAt = $this->date((string) $values[9], $line, '采集时间');
            if (strtotime($metricFrom) > strtotime($metricTo) || strtotime($metricTo) > strtotime($collectedAt)) {
                fclose($stream);
                throw new InvalidArgumentException("CSV 第 {$line} 行时间顺序必须是统计开始 ≤ 统计结束 ≤ 采集时间。");
            }
            if (strtotime($collectedAt) > time() + 300) {
                fclose($stream);
                throw new InvalidArgumentException("CSV 第 {$line} 行采集时间不能晚于当前时间。");
            }
            $rows[] = [
                'line' => $line,
                'record_id' => $recordId,
                'title' => $title,
                'category_ref' => $categoryRef,
                'category_allowed' => $categoryAllowed === '是',
                'demand' => $this->score((string) $values[4], $line, '市场需求评分'),
                'competition_gap' => $this->score((string) $values[5], $line, '竞争空间评分'),
                'store_fit' => $this->score((string) $values[6], $line, '店铺匹配度评分'),
                'metric_from' => $metricFrom,
                'metric_to' => $metricTo,
                'collected_at' => $collectedAt,
            ];
        }
        fclose($stream);
        if ($rows === []) {
            throw new InvalidArgumentException('CSV 文件至少需要一条候选记录。');
        }

        return $rows;
    }

    private function score(string $value, int $line, string $field): float
    {
        $value = trim($value);
        if (!is_numeric($value) || (float) $value < 0 || (float) $value > 100) {
            throw new InvalidArgumentException("CSV 第 {$line} 行{$field}必须位于 0 到 100。");
        }

        return round((float) $value / 100, 6);
    }

    private function date(string $value, int $line, string $field): string
    {
        $value = trim($value);
        $timezone = new DateTimeZone('Asia/Shanghai');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, $timezone);
        $errors = DateTimeImmutable::getLastErrors();
        if (!$date || (is_array($errors) && ((int) $errors['warning_count'] > 0 || (int) $errors['error_count'] > 0))
            || $date->format('Y-m-d H:i:s') !== $value) {
            throw new InvalidArgumentException("CSV 第 {$line} 行{$field}不是有效时间。");
        }

        return $date->format('Y-m-d H:i:s');
    }
}
