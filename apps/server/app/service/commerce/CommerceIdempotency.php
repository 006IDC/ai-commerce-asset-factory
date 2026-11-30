<?php

declare(strict_types=1);

namespace app\service\commerce;

use InvalidArgumentException;

final class CommerceIdempotency
{
    public function syncKey(
        int $merchantId,
        int $connectionId,
        int $connectionEpoch,
        string $dataset,
        array $window,
        ?string $cursor,
    ): string
    {
        return $this->key('sync', [
            'merchant_id' => $this->positiveId($merchantId),
            'connection_id' => $this->positiveId($connectionId),
            'connection_epoch' => $this->positiveId($connectionEpoch),
            'dataset' => $this->required($dataset, 'dataset'),
            'window' => $window,
            'cursor' => $cursor ?? '',
        ]);
    }

    public function dossierKey(int $merchantId, string $candidateRef, string $supplyVersion, int $dossierVersion): string
    {
        return $this->key('dossier', [
            'merchant_id' => $this->positiveId($merchantId),
            'candidate_ref' => $this->required($candidateRef, 'candidate_ref'),
            'supply_version' => $this->required($supplyVersion, 'supply_version'),
            'dossier_version' => $this->positiveId($dossierVersion),
        ]);
    }

    public function selectionRunKey(
        int $merchantId,
        int $planId,
        int $planVersion,
        int $connectionEpoch,
        string $snapshotSetHash,
        array $scheduledWindow,
    ): string {
        $snapshotSetHash = strtolower($this->required($snapshotSetHash, 'snapshot_set_hash'));
        if (!preg_match('/^[a-f0-9]{64}$/', $snapshotSetHash)) {
            throw new InvalidArgumentException('snapshot_set_hash 必须是 SHA-256。');
        }

        return $this->key('selection', [
            'merchant_id' => $this->positiveId($merchantId),
            'plan_id' => $this->positiveId($planId),
            'plan_version' => $this->positiveId($planVersion),
            'connection_epoch' => $this->positiveId($connectionEpoch),
            'snapshot_set_hash' => $snapshotSetHash,
            'scheduled_window' => $scheduledWindow,
        ]);
    }

    public function preflightKey(int $connectionId, int $connectionEpoch, int $dossierVersion, array $payload): string
    {
        return $this->key('preflight', [
            'connection_id' => $this->positiveId($connectionId),
            'connection_epoch' => $this->positiveId($connectionEpoch),
            'dossier_version' => $this->positiveId($dossierVersion),
            'payload_hash' => CanonicalPayload::hash($payload),
        ]);
    }

    public function publishKey(
        int $merchantId,
        int $connectionId,
        int $connectionEpoch,
        int $dossierVersion,
        string $publishMode,
        string $clientRequestId,
    ): string {
        return $this->key('publish', [
            'merchant_id' => $this->positiveId($merchantId),
            'connection_id' => $this->positiveId($connectionId),
            'connection_epoch' => $this->positiveId($connectionEpoch),
            'dossier_version' => $this->positiveId($dossierVersion),
            'publish_mode' => $this->required($publishMode, 'publish_mode'),
            'client_request_id' => $this->required($clientRequestId, 'client_request_id'),
        ]);
    }

    private function key(string $scope, array $payload): string
    {
        return 'commerce:' . $scope . ':v1:' . CanonicalPayload::hash($payload);
    }

    private function positiveId(int $value): int
    {
        if ($value <= 0) {
            throw new InvalidArgumentException('电商幂等范围需要有效的正整数标识。');
        }

        return $value;
    }

    private function required(string $value, string $field): string
    {
        $value = trim($value);
        if ($value === '') {
            throw new InvalidArgumentException("{$field} 不能为空。");
        }

        return $value;
    }
}
