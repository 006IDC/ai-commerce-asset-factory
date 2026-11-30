<?php
use app\ExceptionHandle;
use app\Request;
use app\contract\CommerceListingCopyTransportInterface;
use app\service\commerce\Sub2ApiCommerceListingCopyTransport;

// 容器Provider定义文件
return [
    'think\Request'          => Request::class,
    'think\exception\Handle' => ExceptionHandle::class,
    CommerceListingCopyTransportInterface::class => Sub2ApiCommerceListingCopyTransport::class,
];
