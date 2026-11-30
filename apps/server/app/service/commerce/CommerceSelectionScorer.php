<?php

declare(strict_types=1);

namespace app\service\commerce;

use InvalidArgumentException;

final class CommerceSelectionScorer
{
    public function validatePolicy(array $policy): void
    {
        if (trim((string) ($policy['version'] ?? '')) === '' || !is_array($policy['weights'] ?? null)) {
            throw new InvalidArgumentException('选品评分策略必须包含版本和权重。');
        }
        $weightTotal = 0.0;
        foreach ($policy['weights'] as $feature => $weight) {
            if (trim((string) $feature) === '' || !is_numeric($weight) || (float) $weight < 0) {
                throw new InvalidArgumentException('选品评分权重必须是非负数。');
            }
            $weightTotal += (float) $weight;
        }
        if ($weightTotal <= 0) {
            throw new InvalidArgumentException('选品评分权重总和必须大于零。');
        }
        foreach ((array) ($policy['required_gates'] ?? []) as $gate) {
            if (trim((string) $gate) === '') {
                throw new InvalidArgumentException('选品硬门名称不能为空。');
            }
        }
        $minimum = $policy['minimum_score'] ?? 0;
        if (!is_numeric($minimum) || (float) $minimum < 0 || (float) $minimum > 100) {
            throw new InvalidArgumentException('选品最低分必须位于 0 到 100。');
        }
    }

    /**
     * @param array<string,array{value:mixed,evidence:mixed}> $features
     * @param array<string,bool> $gates
     * @return array{policy_version:string,eligible:bool,total_score:float,minimum_score:float,gate_failures:list<string>,components:array<string,array{value:float,weight:float,contribution:float,evidence:mixed}>}
     */
    public function score(array $features, array $gates, array $policy): array
    {
        $this->validatePolicy($policy);
        $gateFailures = [];
        foreach ((array) ($policy['required_gates'] ?? []) as $gate) {
            $gate = trim((string) $gate);
            if (($gates[$gate] ?? false) !== true) {
                $gateFailures[] = $gate;
            }
        }

        $components = [];
        $weighted = 0.0;
        $weightTotal = 0.0;
        foreach ($policy['weights'] as $name => $weight) {
            $name = trim((string) $name);
            $feature = $features[$name] ?? null;
            if (!is_array($feature)
                || !is_numeric($feature['value'] ?? null)
                || (float) $feature['value'] < 0
                || (float) $feature['value'] > 1
                || !isset($feature['evidence'])
                || $feature['evidence'] === []
                || $feature['evidence'] === '') {
                throw new InvalidArgumentException("选品特征 {$name} 缺少 0–1 数值或来源证据。");
            }
            $value = (float) $feature['value'];
            $weight = (float) $weight;
            $contribution = $value * $weight;
            $weighted += $contribution;
            $weightTotal += $weight;
            $components[$name] = [
                'value' => $value,
                'weight' => $weight,
                'contribution' => $contribution,
                'evidence' => $feature['evidence'],
            ];
        }
        $score = round(($weighted / $weightTotal) * 100, 2);
        $minimum = round((float) ($policy['minimum_score'] ?? 0), 2);

        return [
            'policy_version' => trim((string) $policy['version']),
            'eligible' => $gateFailures === [] && $score >= $minimum,
            'total_score' => $score,
            'minimum_score' => $minimum,
            'gate_failures' => $gateFailures,
            'components' => $components,
        ];
    }
}
