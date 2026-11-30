<?php

declare(strict_types=1);

namespace app\service;

/**
 * Audience-safe copy mapping.
 *
 * Raw provider, transport and execution diagnostics stay in administrator
 * records. Merchant surfaces receive only the outcome, point handling and a
 * useful next action.
 */
final class VisibleCopy
{
    public static function merchantOperationError(mixed $value, string $fallback = '操作未完成，请稍后重试。'): string
    {
        $message = trim(strip_tags((string) $value));
        $fallback = trim($fallback) !== '' ? trim($fallback) : '操作未完成，请稍后重试。';
        if ($message === '') {
            return $fallback;
        }

        $technicalPatterns = [
            '/\b(?:api|http|json|sql|curl|exception|error|failed|timeout|token|gateway|upstream|channel|worker|request[_ -]?id|prompt[_ -]?id|schema|database|table|column|class|stack trace|smtp|phpmailer)\b/i',
            '/(?:sub2api|comfyui|thinkphp|pdoexception|runtimeexception)/i',
            '#(?:/Users/|/home/|/var/|/tmp/|/etc/|[A-Za-z]:\\\\)#',
            '/[A-Za-z0-9_]+\\\\[A-Za-z0-9_\\\\]+/',
            '/\b[a-z][a-z0-9]*_[a-z0-9_]+\b/i',
            '/\b(?:select|insert|update|delete)\s+.+\s+(?:from|into|where)\b/i',
            '/(?:上游|模型渠道|网关|执行节点|工作流|存储路径|根目录|缓存|幂等|快照|数据库|配置键|服务类|内部错误|未知异常)/u',
        ];
        foreach ($technicalPatterns as $pattern) {
            if (preg_match($pattern, $message) === 1) {
                return $fallback;
            }
        }
        if (preg_match('/[\x{4e00}-\x{9fff}]/u', $message) !== 1 || mb_strlen($message) > 180) {
            return $fallback;
        }

        return str_replace(
            ['点额度', '额度不足', '预扣额度', '未消耗额度', '退回额度', '扣除额度', '可用额度'],
            ['点数', '点数不足', '预扣点数', '未消耗点数', '退回点数', '扣除点数', '可用点数'],
            $message
        );
    }

    public static function merchantProgress(mixed $value): string
    {
        $message = trim((string) $value);
        if ($message === '') {
            return '';
        }

        return str_replace(
            [
                '等待 Worker 处理',
                'Worker 已恢复任务',
                'Worker 心跳中断',
                '等待管理员配置可用模型渠道',
            ],
            [
                '等待后台处理',
                '后台已恢复任务',
                '后台处理暂时中断',
                '当前生成能力暂不可用',
            ],
            $message
        );
    }

    public static function merchantGenerationError(mixed $value): string
    {
        $message = trim((string) $value);
        if ($message === '') {
            return '';
        }

        $lower = mb_strtolower($message);
        if (str_contains($lower, '余额不足或无可用资源包')
            || str_contains($lower, 'insufficient balance')
            || str_contains($lower, 'insufficient quota')
            || str_contains($lower, 'quota exceeded')) {
            return '当前模型暂时没有可用资源，本次处理未完成。任务资料已保留；如已预扣点数会自动退回，请稍后在原任务手动重试。';
        }
        if (str_contains($lower, '额度不足') || str_contains($lower, '点数不足')) {
            return '可用点数不足，任务尚未开始。请补充点数或开通合适的套餐后重新提交。';
        }
        if (str_contains($lower, '安全策略') || str_contains($lower, '图片被上游拦截')
            || str_contains($lower, 'safety policy') || str_contains($lower, 'content policy')
            || str_contains($lower, 'policy violation') || str_contains($lower, 'moderation blocked')) {
            return '参考图或描述触发了生成服务的安全限制，本次未产出可用图片且不会扣费。请保留原商品档案，调整可能引发误判的描述或参考图后，直接在原任务重试，无需重新建档。';
        }
        if (str_contains($lower, '质量检查两次都')
            || str_contains($lower, '发布前质量检查暂不可用')) {
            return '本次生成未获得可用结果。任务参数已保留；本次不扣费，请稍后在原任务手动重试。';
        }
        if (str_contains($lower, '原图') || str_contains($lower, '未修改') || str_contains($lower, 'unchanged reference')) {
            return '结果与参考图没有形成有效变化，本次未产出可用图片。请补充更明确的修改要求后重试。';
        }
        if (str_contains($message, 'HTTP 405') || str_contains($lower, 'method not allowed')
            || ((str_contains($lower, 'images/edits') || str_contains($lower, 'image edit'))
                && (str_contains($message, '404') || str_contains($lower, 'not supported')))) {
            return '当前模型暂不支持这类参考图编辑，本次未产出可用结果。请选择支持参考图的模型后重新提交。';
        }
        if (str_contains($message, 'HTTP 429') || str_contains($lower, 'status code 429')
            || str_contains($lower, 'too many requests') || str_contains($lower, 'rate limit')
            || str_contains($lower, 'concurrency limit') || str_contains($message, '请求过多')) {
            return '当前使用人数较多，本次处理未完成。这不是内容违规，任务资料已保留；如已预扣点数会自动退回，请稍后在原任务手动重试。';
        }
        if (str_contains($message, 'HTTP 504') || str_contains($message, 'HTTP 524')
            || str_contains($lower, 'timed out') || str_contains($lower, 'cURL error 28')
            || str_contains($message, '当前连接不稳定')) {
            return '本次生成处理超时，没有产出可用结果。已预扣点数会自动退回，请稍后手动重试。';
        }
        if (str_contains($message, 'HTTP 502') || str_contains($message, 'HTTP 503')
            || str_contains($lower, 'bad gateway') || str_contains($lower, 'service unavailable')
            || str_contains($lower, 'connection refused') || str_contains($lower, 'could not resolve host')
            || str_contains($lower, 'invalid token') || str_contains($lower, 'status code: 401')
            || str_contains($message, 'No available channel for model')
            || str_contains($lower, 'no available account')
            || str_contains($lower, 'service temporarily unavailable')
            || str_contains($lower, 'not supported when using codex')) {
            return '当前模型服务暂时不可用，本次处理未完成。这不是内容违规，任务资料已保留；如已预扣点数会自动退回，请稍后在原任务手动重试。';
        }
        if (str_contains($lower, '内容安全服务暂时不可用')
            || str_contains($lower, '内容安全模型返回格式无法识别')
            || str_contains($lower, '内容安全模型未配置')
            || str_contains($lower, '内容安全检查失败')
            || str_contains($lower, '图片安全检查失败')
            || str_contains($lower, '图片安全检查子进程异常')
            || str_contains($lower, '审核服务暂时不可用')) {
            return '当前内容审核服务暂时不可用，本次处理未完成。这不是内容违规，任务资料已保留；如已预扣点数会自动退回，请稍后在原任务手动重试。';
        }
        if (str_contains($lower, '内容安全检测未通过')
            || str_contains($lower, '内容安全审核未通过')
            || str_contains($lower, '命中平台违禁词')
            || str_contains($lower, 'content safety violation')) {
            return '本次内容未通过安全检查，任务没有进入生成。请调整文字或参考图后重新提交。';
        }

        return '本次生成未获得可用结果。任务参数已保留；如已预扣点数会自动退回，请稍后手动重试。';
    }
}
