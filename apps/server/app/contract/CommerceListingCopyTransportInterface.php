<?php

declare(strict_types=1);

namespace app\contract;

/**
 * Studio process-internal boundary for one complete listing-copy request.
 * Implementations may call the existing Sub2API gateway, but must not create
 * another service, worker family or platform write path.
 */
interface CommerceListingCopyTransportInterface
{
    public function configured(): bool;

    public function model(): string;

    /** @return array{content:string,model:string,request_id:string} */
    public function generate(string $prompt, int $merchantId, string $callKey): array;
}
