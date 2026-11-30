<?php

declare(strict_types=1);

namespace app\service\commerce;

use app\support\Web;
use think\facade\Db;
use Throwable;

/** Runs commerce lanes inside the existing Studio jobs:work process. */
final class CommerceWorkerCoordinator
{
    private const REQUIRED_MIGRATIONS = [
        '20260830_001_commerce_foundation',
        '20260830_002_commerce_listing_copy',
    ];

    public function __construct(
        private readonly CommerceAdapterRegistry $adapters,
        private readonly CommercePlatformConfiguration $configuration,
        private readonly CommerceSyncRepository $syncRuns,
        private readonly CommerceSelectionRunRepository $selectionRuns,
        private readonly CommerceSelectionPlanRepository $selectionPlans,
        private readonly CommerceEvidenceRepository $evidence,
        private readonly CommerceSelectionScorer $scorer,
        private readonly CommercePublicationRepository $publications,
        private readonly CommerceConnectionRepository $connections,
        private readonly CommerceStateMachine $states,
        private readonly CommerceAuditSanitizer $sanitizer,
    ) {
    }

    /** @return array{kind:string,id:int,status:string,message:string}|null */
    public function processNext(): ?array
    {
        if (!$this->schemaReady()) {
            return null;
        }
        $now = Web::now();
        $this->connections->expireDueConnections($now);
        $configuration = $this->configuration->status();

        $publisher = $this->adapters->listingPublisher();
        if ($publisher !== null && !empty($configuration['preflight_ready'])) {
            $claim = $this->publications->claimNextReconciliation($now);
            if ($claim !== null) {
                try {
                    $result = (new CommercePublicationReconciliationProcessor(
                        $this->publications,
                        $this->connections,
                        $this->states,
                        $publisher,
                        $this->sanitizer
                    ))->process($claim, $now);

                    return $this->result(
                        'publication_reconciliation',
                        (int) $claim['id'],
                        (string) $result['status'],
                        '平台上架状态已回读。'
                    );
                } catch (Throwable $exception) {
                    return $this->failure('publication_reconciliation', (int) $claim['id'], $exception);
                }
            }
        }

        if ($publisher !== null && !empty($configuration['publishing_ready'])) {
            $claim = $this->publications->claimNext($now);
            if ($claim !== null) {
                try {
                    $result = (new CommercePublicationProcessor(
                        $this->publications,
                        $this->connections,
                        $publisher,
                        $this->sanitizer
                    ))
                        ->process($claim, $now);

                    return $this->result('publication', (int) $claim['id'], (string) $result['status'], '上架结果已归约。');
                } catch (Throwable $exception) {
                    return $this->failure('publication', (int) $claim['id'], $exception);
                }
            }
        }

        $reader = $this->adapters->shopDataReader();
        if ($reader !== null && !empty($configuration['authorization_ready'])) {
            $claim = $this->syncRuns->claimNext($now);
            if ($claim !== null) {
                try {
                    $result = (new CommerceSyncProcessor(
                        $this->syncRuns,
                        $this->evidence,
                        $this->connections,
                        $reader,
                        $this->sanitizer
                    ))
                        ->process($claim, 20);

                    return $this->result('sync', (int) $claim['id'], (string) $result['status'], '授权数据已保存检查点。');
                } catch (Throwable $exception) {
                    return $this->failure('sync', (int) $claim['id'], $exception);
                }
            }
        }

        $claim = $this->selectionRuns->claimNext($now);
        if ($claim === null) {
            return null;
        }
        try {
            $result = (new CommerceSelectionProcessor(
                $this->selectionRuns,
                $this->selectionPlans,
                $this->evidence,
                $this->scorer,
                $this->adapters->selectionProvider(),
                $this->sanitizer,
            ))->process($claim, 20);

            return $this->result('selection', (int) $claim['id'], (string) $result['status'], '选品证据已归档。');
        } catch (Throwable $exception) {
            return $this->failure('selection', (int) $claim['id'], $exception);
        }
    }

    /** @return array<string,int> */
    public function maintain(): array
    {
        if (!$this->schemaReady()) {
            return [
                'connections_expired' => 0,
                'sync_recovered' => 0,
                'sync_invalidated' => 0,
                'selection_recovered' => 0,
                'selection_invalidated' => 0,
                'publication_unknown' => 0,
                'publication_reconciliation_recovered' => 0,
                'publication_invalidated' => 0,
            ];
        }
        $now = Web::now();
        $staleBefore = date('Y-m-d H:i:s', time() - 300);

        return [
            'connections_expired' => $this->connections->expireDueConnections($now),
            'sync_recovered' => $this->syncRuns->recoverStale($staleBefore, $now),
            'sync_invalidated' => $this->syncRuns->failObsoleteEpochs($now),
            'selection_recovered' => $this->selectionRuns->recoverStale($staleBefore, $now),
            'selection_invalidated' => $this->selectionRuns->failObsolete($now),
            'publication_unknown' => $this->publications->recoverStale($staleBefore, $now),
            'publication_reconciliation_recovered' => $this->publications->recoverStaleReconciliations(
                $staleBefore,
                $now
            ),
            'publication_invalidated' => $this->publications->invalidateObsoleteEpochs($now),
        ];
    }

    /** @return array{kind:string,id:int,status:string,message:string} */
    private function result(string $kind, int $id, string $status, string $message): array
    {
        return compact('kind', 'id', 'status', 'message');
    }

    /** @return array{kind:string,id:int,status:string,message:string} */
    private function failure(string $kind, int $id, Throwable $exception): array
    {
        $safe = $this->sanitizer->sanitize(['message' => $exception->getMessage()]);
        $message = trim((string) ($safe['message'] ?? '')) ?: '经营任务处理失败，请查看安全日志。';

        return $this->result($kind, $id, 'failed', $message);
    }

    private function schemaReady(): bool
    {
        try {
            return (int) Db::name('schema_migrations')
                ->whereIn('version', self::REQUIRED_MIGRATIONS)
                ->count() === count(self::REQUIRED_MIGRATIONS);
        } catch (Throwable) {
            return false;
        }
    }
}
