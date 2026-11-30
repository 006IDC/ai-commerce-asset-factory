<?php

declare(strict_types=1);

namespace app\contract;

/**
 * Studio's in-process selection boundary for the next Douyin module.
 * External implementations remain unregistered until the real application,
 * permission set and licensed data source are verified. Local repositories
 * already persist tenant-scoped evidence and must remain the only write owner.
 */
interface SelectionProviderInterface
{
    /**
     * @param array{categories:list<string>,data_sources:list<string>,snapshot_ids:list<int>,scheduled_window:array{from:string,to:string,timezone:string},cursor:?string,page_size:int} $criteria
     * @return array{items:list<array{snapshot_id:int,title:string,category_ref:string,source:array{type:string,dataset:string,record_id:string},collected_at:string,metric_window:array{from:string,to:string,timezone:string},methodology:string,metrics:array<string,mixed>,evidence:list<array<string,mixed>>,supply_status:string,features:array<string,array{value:float,evidence:mixed}>,gates:array<string,bool>}>,next_cursor:?string}
     */
    public function search(int $merchantId, int $connectionId, array $criteria): array;

    /** @return array{snapshot_id:int,title:string,category_ref:string,source:array<string,string>,collected_at:string,methodology:string,metrics:array<string,mixed>,evidence:list<array<string,mixed>>,supply_status:string,features:array<string,array{value:float,evidence:mixed}>,gates:array<string,bool>} */
    public function detail(int $merchantId, int $connectionId, string $externalProductId): array;
}
