<?php

declare(strict_types=1);

namespace app\contract;

interface ShopDataReaderInterface
{
    /**
     * @param array{from:?string,to:?string} $window
     * @return array{records:list<array{source_record_id:string,collected_at:string,record:array,provenance:array}>,next_checkpoint:array,complete:bool}
     */
    public function readPage(
        int $merchantId,
        int $connectionId,
        string $dataset,
        array $window,
        array $checkpoint,
    ): array;
}
