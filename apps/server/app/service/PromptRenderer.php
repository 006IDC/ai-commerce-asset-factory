<?php

declare(strict_types=1);

namespace app\service;

use RuntimeException;

/**
 * Deterministic prompt interpolation only. Business instructions belong to
 * complete templates, never to this renderer.
 */
final class PromptRenderer
{
    /**
     * @param array<string, scalar|null> $values Keys must use the `{name}` form.
     */
    public function render(string $template, array $values): string
    {
        $template = trim($template);
        if ($template === '') {
            throw new RuntimeException('提示词模板正文不能为空。');
        }

        $normalized = [];
        foreach ($values as $placeholder => $value) {
            $placeholder = (string) $placeholder;
            if (preg_match('/^\{[a-z][a-z0-9_]*\}$/i', $placeholder) !== 1) {
                throw new RuntimeException('提示词变量声明无效：' . $placeholder);
            }
            if (is_array($value) || is_object($value) || is_resource($value)) {
                throw new RuntimeException('提示词变量值必须是可直接渲染的标量：' . $placeholder);
            }
            $normalized[$placeholder] = $value === null ? '' : (string) $value;
        }

        preg_match_all('/\{[a-z][a-z0-9_]*\}/i', $template, $matches);
        $required = array_values(array_unique($matches[0] ?? []));
        $missing = array_values(array_diff($required, array_keys($normalized)));
        if ($missing !== []) {
            throw new RuntimeException('提示词模板缺少变量值：' . implode('、', $missing));
        }

        $rendered = trim(strtr($template, $normalized));
        if (preg_match_all('/\{[a-z][a-z0-9_]*\}/i', $rendered, $unresolved) > 0) {
            throw new RuntimeException('提示词模板存在未解析变量：' . implode('、', array_unique($unresolved[0])));
        }

        return $rendered;
    }
}
