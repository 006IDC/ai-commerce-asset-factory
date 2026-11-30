<?php

declare(strict_types=1);

namespace app\service\commerce;

final class DouyinResponseClassifier
{
    /**
     * @return array{ok:bool,error_code:?string,retryable:bool,result_unknown:bool,user_message:string,platform_code:?int,platform_sub_code:string}
     */
    public function classify(
        int $httpStatus,
        ?array $body,
        bool $writeRequest,
        bool $dispatchAttempted = true,
        bool $responseTooLarge = false,
    ): array {
        if ($responseTooLarge) {
            return $this->failure(
                $writeRequest && $dispatchAttempted ? 'result_unknown' : 'upstream_unavailable',
                !$writeRequest,
                $writeRequest && $dispatchAttempted,
                '平台响应超过安全上限，已停止处理。',
                $body
            );
        }
        if ($httpStatus === 0) {
            return $this->failure(
                $writeRequest && $dispatchAttempted ? 'result_unknown' : 'upstream_unavailable',
                !$writeRequest || !$dispatchAttempted,
                $writeRequest && $dispatchAttempted,
                $writeRequest && $dispatchAttempted
                    ? '平台请求结果暂时无法确认，请先查询原请求状态。'
                    : '暂时无法连接平台，请稍后重试。',
                $body
            );
        }
        if ($httpStatus === 401) {
            return $this->failure('authorization_expired', false, false, '店铺授权已失效，请重新连接店铺。', $body);
        }
        if ($httpStatus === 403) {
            return $this->failure('permission_denied', false, false, '当前应用或店铺没有执行此操作的权限。', $body);
        }
        if ($httpStatus === 429) {
            return $this->failure('rate_limited', !$writeRequest, false, '平台请求过于频繁，请稍后再试。', $body);
        }
        if ($httpStatus < 200 || $httpStatus >= 300) {
            $unknown = $writeRequest && $httpStatus >= 500;
            return $this->failure(
                $unknown ? 'result_unknown' : ($httpStatus >= 500 ? 'upstream_unavailable' : 'validation_failed'),
                !$writeRequest && $httpStatus >= 500,
                $unknown,
                $unknown ? '平台写入结果暂时无法确认，请先查询原请求状态。' : '平台暂时无法完成请求。',
                $body
            );
        }
        if ($body === null) {
            return $this->failure(
                $writeRequest ? 'result_unknown' : 'upstream_unavailable',
                !$writeRequest,
                $writeRequest,
                $writeRequest ? '平台写入结果无法识别，请先查询原请求状态。' : '平台返回了无法识别的结果。',
                null
            );
        }

        $platformCode = is_numeric($body['code'] ?? null) ? (int) $body['code'] : null;
        if ($platformCode === 10000) {
            return [
                'ok' => true,
                'error_code' => null,
                'retryable' => false,
                'result_unknown' => false,
                'user_message' => '平台请求成功。',
                'platform_code' => 10000,
                'platform_sub_code' => $this->subCode($body),
            ];
        }

        $combinedError = strtolower(implode(' ', [
            (string) ($body['msg'] ?? ''),
            (string) ($body['sub_code'] ?? ''),
            (string) ($body['sub_msg'] ?? ''),
        ]));
        if ($platformCode === 60000) {
            return $this->failure('rate_limited', !$writeRequest, false, '平台请求过于频繁，请稍后再试。', $body);
        }
        if (str_contains($combinedError, 'token') || str_contains($combinedError, '授权失效')) {
            return $this->failure('authorization_expired', false, false, '店铺授权已失效，请重新连接店铺。', $body);
        }
        if (str_contains($combinedError, 'permission') || str_contains($combinedError, '权限') || str_contains($combinedError, '鉴权')) {
            return $this->failure('permission_denied', false, false, '当前应用或店铺没有执行此操作的权限。', $body);
        }
        if ($platformCode === 20000) {
            return $this->failure(
                $writeRequest ? 'result_unknown' : 'upstream_unavailable',
                !$writeRequest,
                $writeRequest,
                $writeRequest ? '平台写入结果暂时无法确认，请先查询原请求状态。' : '平台服务暂时不可用，请稍后重试。',
                $body
            );
        }
        if (in_array($platformCode, [40002, 40004], true)) {
            return $this->failure('validation_failed', false, false, '提交内容未通过平台校验，请按提示修改。', $body);
        }

        return $this->failure('business_rejected', false, false, '平台未接受本次操作，请检查商品状态和业务条件。', $body);
    }

    /** @return array{ok:false,error_code:string,retryable:bool,result_unknown:bool,user_message:string,platform_code:?int,platform_sub_code:string} */
    private function failure(
        string $errorCode,
        bool $retryable,
        bool $resultUnknown,
        string $userMessage,
        ?array $body,
    ): array {
        return [
            'ok' => false,
            'error_code' => $errorCode,
            'retryable' => $retryable,
            'result_unknown' => $resultUnknown,
            'user_message' => $userMessage,
            'platform_code' => is_numeric($body['code'] ?? null) ? (int) $body['code'] : null,
            'platform_sub_code' => $this->subCode($body),
        ];
    }

    private function subCode(?array $body): string
    {
        $subCode = trim((string) ($body['sub_code'] ?? ''));

        return strlen($subCode) <= 160 ? $subCode : substr($subCode, 0, 160);
    }
}
