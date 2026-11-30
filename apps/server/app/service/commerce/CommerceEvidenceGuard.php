<?php

declare(strict_types=1);

namespace app\service\commerce;

use DateTimeImmutable;
use Throwable;

final class CommerceEvidenceGuard
{
    /** @return list<string> */
    public function candidateErrors(array $candidate): array
    {
        $errors = [];
        foreach ([
            'source.type',
            'source.dataset',
            'source.record_id',
            'collected_at',
            'metric_window.from',
            'metric_window.to',
            'metric_window.timezone',
            'methodology',
            'title',
            'category_ref',
        ] as $path) {
            if (!$this->hasValue($candidate, $path)) {
                $errors[] = 'missing:' . $path;
            }
        }
        if (!is_array($candidate['metrics'] ?? null)) {
            $errors[] = 'invalid:metrics';
        }
        if (!is_array($candidate['evidence'] ?? null) || ($candidate['evidence'] ?? []) === []) {
            $errors[] = 'missing:evidence';
        } else {
            foreach ($candidate['evidence'] as $index => $evidence) {
                if (!is_array($evidence)) {
                    $errors[] = "invalid:evidence.{$index}";
                    continue;
                }
                foreach (['field', 'source_path', 'observed_at'] as $field) {
                    if (!$this->hasValue($evidence, $field)) {
                        $errors[] = "missing:evidence.{$index}.{$field}";
                    }
                }
            }
        }
        if (!in_array((string) ($candidate['supply_status'] ?? ''), ['needs_supply', 'supply_matched', 'rejected'], true)) {
            $errors[] = 'invalid:supply_status';
        }
        if (!$this->validDateTime((string) ($candidate['collected_at'] ?? ''))) {
            $errors[] = 'invalid:collected_at';
        }
        $windowFrom = (string) ($candidate['metric_window']['from'] ?? '');
        $windowTo = (string) ($candidate['metric_window']['to'] ?? '');
        if (!$this->validDateTime($windowFrom) || !$this->validDateTime($windowTo)) {
            $errors[] = 'invalid:metric_window';
        } elseif (strtotime($windowFrom) > strtotime($windowTo)) {
            $errors[] = 'invalid:metric_window_order';
        }

        return array_values(array_unique($errors));
    }

    /** @param list<string> $requiredFactPaths
     *  @return list<string>
     */
    public function dossierPublicationErrors(array $dossier, array $requiredFactPaths): array
    {
        $errors = [];
        foreach (['supply_ref', 'supply_version', 'title', 'category_ref', 'version'] as $path) {
            if (!$this->hasValue($dossier, $path)) {
                $errors[] = 'missing:' . $path;
            }
        }
        if (!is_array($dossier['skus'] ?? null) || ($dossier['skus'] ?? []) === []) {
            $errors[] = 'missing:skus';
        }
        if ((int) ($dossier['version'] ?? 0) <= 0) {
            $errors[] = 'invalid:version';
        }
        foreach ((array) ($dossier['skus'] ?? []) as $index => $sku) {
            if (!is_array($sku)) {
                $errors[] = "invalid:skus.{$index}";
                continue;
            }
            foreach (['sku_ref', 'price', 'inventory'] as $field) {
                if (!$this->hasValue($sku, $field)) {
                    $errors[] = "missing:skus.{$index}.{$field}";
                }
            }
            if (isset($sku['price']) && (!is_numeric($sku['price']) || (float) $sku['price'] < 0)) {
                $errors[] = "invalid:skus.{$index}.price";
            }
            if (isset($sku['inventory']) && (!is_numeric($sku['inventory'])
                || (int) $sku['inventory'] < 0
                || (float) (int) $sku['inventory'] !== (float) $sku['inventory'])) {
                $errors[] = "invalid:skus.{$index}.inventory";
            }
        }
        foreach ((array) ($dossier['images'] ?? []) as $index => $image) {
            if (!is_array($image) || !$this->hasValue($image, 'asset_ref')) {
                $errors[] = "missing:images.{$index}.asset_ref";
            }
            if (!is_array($image) || ($image['usage_authorized'] ?? false) !== true) {
                $errors[] = "unverified:images.{$index}.usage_authorized";
            }
        }
        if (($dossier['images'] ?? []) === []) {
            $errors[] = 'missing:images';
        }
        if (!in_array((string) ($dossier['qualification_status'] ?? ''), ['verified', 'not_required'], true)) {
            $errors[] = 'unverified:qualification_status';
        }
        foreach (['fulfillment.freight_template_ref', 'fulfillment.ship_from', 'fulfillment.after_sales'] as $path) {
            if (!$this->hasValue($dossier, $path)) {
                $errors[] = 'missing:' . $path;
            }
        }
        if ((array) ($dossier['pending_confirmation'] ?? []) !== []) {
            $errors[] = 'pending_confirmation';
        }
        $provenance = is_array($dossier['provenance'] ?? null) ? $dossier['provenance'] : [];
        $provenanceFields = [];
        foreach ($provenance as $index => $entry) {
            if (!is_array($entry)) {
                $errors[] = "invalid:provenance.{$index}";
                continue;
            }
            foreach (['field', 'source_path', 'observed_at'] as $field) {
                if (!$this->hasValue($entry, $field)) {
                    $errors[] = "missing:provenance.{$index}.{$field}";
                }
            }
            $provenanceFields[] = trim((string) ($entry['field'] ?? ''));
        }
        $hardFactPaths = array_values(array_unique(array_merge(
            $requiredFactPaths,
            ['title', 'category_ref', 'qualification_status'],
            $this->leafPaths((array) ($dossier['skus'] ?? []), 'skus'),
            $this->leafPaths((array) ($dossier['facts'] ?? []), 'facts'),
            $this->leafPaths((array) ($dossier['images'] ?? []), 'images'),
            $this->leafPaths((array) ($dossier['qualifications'] ?? []), 'qualifications'),
            $this->leafPaths((array) ($dossier['fulfillment'] ?? []), 'fulfillment'),
        )));
        foreach ($hardFactPaths as $path) {
            if (!$this->hasValue($dossier, $path)) {
                $errors[] = 'missing_required_fact:' . $path;
            } elseif (!in_array($path, $provenanceFields, true)) {
                $errors[] = 'unproven_required_fact:' . $path;
            }
        }
        if ($provenance === []) {
            $errors[] = 'missing:provenance';
        }

        return array_values(array_unique($errors));
    }

    /** @return list<string> */
    private function leafPaths(array $value, string $prefix): array
    {
        $paths = [];
        foreach ($value as $key => $child) {
            $path = $prefix . '.' . $key;
            if (is_array($child)) {
                array_push($paths, ...$this->leafPaths($child, $path));
                continue;
            }
            $paths[] = $path;
        }

        return $paths;
    }

    private function hasValue(array $payload, string $path): bool
    {
        $value = $payload;
        foreach (explode('.', $path) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return false;
            }
            $value = $value[$segment];
        }

        if ($value === null || $value === '') {
            return false;
        }

        return !is_string($value) || trim($value) !== '';
    }

    private function validDateTime(string $value): bool
    {
        $value = trim($value);
        if ($value === '') {
            return false;
        }
        try {
            new DateTimeImmutable($value);
            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
