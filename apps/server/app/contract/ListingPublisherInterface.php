<?php

declare(strict_types=1);

namespace app\contract;

/**
 * Studio's in-process listing boundary for the next Douyin module.
 * Implementations must be idempotent, use an explicit shop connection and
 * confirmed dossier version, and reconcile an unknown result before retrying.
 * The platform adapter remains unregistered until the real application and
 * write permission are verified; local intent, confirmation and recovery are
 * already owned by Studio repositories.
 */
interface ListingPublisherInterface
{
    /**
     * @param array{shop_connection_id:string,dossier_id:string,dossier_version:int,publish_mode:string,client_request_id:string,normalized_payload_hash:string,title?:string,category_ref?:string,skus?:list<array<string,mixed>>,facts?:array<string,mixed>,images?:list<array<string,mixed>>,qualifications?:list<array<string,mixed>>,fulfillment?:array<string,mixed>,listing_copy?:array<string,mixed>} $listing
     * @return array{status:'passed'|'failed',errors:list<array{code:string,field?:string,message:string}>,normalized_payload_hash:string,message?:string}
     */
    public function preflight(int $merchantId, int $connectionId, array $listing): array;

    /**
     * @param array{shop_connection_id:string,dossier_id:string,dossier_version:int,publish_mode:string,client_request_id:string,normalized_payload_hash:string} $listing
     * @return array{external_listing_id?:string,status:string,request_id?:string}
     */
    public function publish(int $merchantId, int $connectionId, array $listing): array;

    /**
     * Reads the original request without creating or resubmitting a listing.
     * At least one platform or Studio request reference must be present.
     *
     * @param array{external_listing_id?:string,platform_request_id?:string,client_request_id:string,idempotency_key:string} $reference
     * @return array{status:'not_found'|'result_unknown'|'submitted'|'reviewing'|'listed'|'rejected'|'offline',external_listing_id?:string,request_id?:string,message?:string}
     */
    public function status(int $merchantId, int $connectionId, array $reference): array;
}
