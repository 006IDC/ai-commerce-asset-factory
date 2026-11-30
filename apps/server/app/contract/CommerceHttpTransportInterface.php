<?php

declare(strict_types=1);

namespace app\contract;

interface CommerceHttpTransportInterface
{
    /**
     * @param list<string> $headers
     * @return array{http_status:int,headers:array<string,string>,body:string,dispatch_attempted:bool,response_too_large:bool,duration_ms:int}
     */
    public function postJson(
        string $url,
        array $headers,
        string $body,
        int $connectTimeoutSeconds,
        int $totalTimeoutSeconds,
        int $maxResponseBytes,
    ): array;
}
