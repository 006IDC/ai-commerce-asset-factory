<?php

declare(strict_types=1);

namespace app\service\commerce;

use app\contract\ListingPublisherInterface;
use app\contract\SelectionProviderInterface;
use app\contract\ShopDataReaderInterface;
use LogicException;
use think\App;

/**
 * Explicit allowlist for in-process Studio commerce adapters. No adapter name
 * is accepted from a request or environment variable.
 */
final class CommerceAdapterRegistry
{
    private const SHOP_DATA_READER = 'app\\service\\commerce\\DouyinShopDataReader';
    private const LISTING_PUBLISHER = 'app\\service\\commerce\\DouyinListingPublisher';

    public function __construct(private readonly App $app)
    {
    }

    public function shopDataReader(): ?ShopDataReaderInterface
    {
        return $this->resolve(self::SHOP_DATA_READER, ShopDataReaderInterface::class);
    }

    public function selectionProvider(): SelectionProviderInterface
    {
        return $this->app->make(CommerceSnapshotSelectionProvider::class);
    }

    public function listingPublisher(): ?ListingPublisherInterface
    {
        return $this->resolve(self::LISTING_PUBLISHER, ListingPublisherInterface::class);
    }

    /** @return array{shop_data_reader:bool,selection_provider:bool,listing_publisher:bool} */
    public function status(): array
    {
        return [
            'shop_data_reader' => $this->valid(self::SHOP_DATA_READER, ShopDataReaderInterface::class),
            'selection_provider' => true,
            'listing_publisher' => $this->valid(self::LISTING_PUBLISHER, ListingPublisherInterface::class),
        ];
    }

    private function resolve(string $class, string $contract): ?object
    {
        if (!class_exists($class)) {
            return null;
        }
        $adapter = $this->app->make($class);
        if (!$adapter instanceof $contract) {
            throw new LogicException("经营适配器 {$class} 未实现已批准的 Studio 进程内合同。");
        }

        return $adapter;
    }

    private function valid(string $class, string $contract): bool
    {
        return class_exists($class) && is_subclass_of($class, $contract);
    }
}
