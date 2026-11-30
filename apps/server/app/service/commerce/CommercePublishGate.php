<?php

declare(strict_types=1);

namespace app\service\commerce;

final class CommercePublishGate
{
    /** @return list<string> */
    public function errors(array $publication, array $confirmation): array
    {
        $errors = [];
        $merchantId = (int) ($publication['merchant_id'] ?? 0);
        $dossierVersion = (int) ($publication['dossier_version'] ?? 0);
        $payloadHash = trim((string) ($publication['normalized_payload_hash'] ?? ''));

        if ($merchantId <= 0) {
            $errors[] = 'missing:merchant_id';
        }
        if ((string) ($publication['dossier_status'] ?? '') !== 'confirmed') {
            $errors[] = 'dossier_not_confirmed';
        }
        if ((string) ($publication['status'] ?? '') !== 'ready_to_confirm') {
            $errors[] = 'preflight_not_ready';
        }
        if ($dossierVersion <= 0) {
            $errors[] = 'missing:dossier_version';
        }
        if ($payloadHash === '' || preg_match('/^[a-f0-9]{64}$/', $payloadHash) !== 1) {
            $errors[] = 'invalid:normalized_payload_hash';
        }
        if ((int) ($confirmation['merchant_id'] ?? 0) !== $merchantId) {
            $errors[] = 'confirmation_merchant_mismatch';
        }
        if ((int) ($confirmation['dossier_version'] ?? 0) !== $dossierVersion) {
            $errors[] = 'confirmation_version_mismatch';
        }
        if (!hash_equals($payloadHash, trim((string) ($confirmation['normalized_payload_hash'] ?? '')))) {
            $errors[] = 'confirmation_payload_mismatch';
        }
        if (trim((string) ($confirmation['confirmed_at'] ?? '')) === '') {
            $errors[] = 'missing:confirmed_at';
        }
        if (($confirmation['explicit_action'] ?? false) !== true) {
            $errors[] = 'explicit_confirmation_required';
        }
        if ((string) ($publication['automation_level'] ?? 'L2') !== 'L2') {
            $errors[] = 'unsupported_automation_level';
        }

        return array_values(array_unique($errors));
    }
}
