<?php

declare(strict_types=1);

namespace app\controller;

use app\service\GenerationJobView;
use app\service\NewApiClient;
use think\Response;
use think\facade\Db;

/** Read-only creation home. Task and asset ownership stays with existing services. */
final class MerchantWorkspace extends MerchantController
{
    public function index(GenerationJobView $jobView, NewApiClient $newApi): Response
    {
        [$merchant, $user] = $this->identity();
        $merchantId = (int) $merchant['id'];
        $recentJobs = $jobView->enrich(Db::name('generation_jobs')->alias('j')
            ->leftJoin('skus s', 's.id=j.sku_id')
            ->leftJoin('free_generation_jobs f', 'f.job_id=j.id')
            ->field('j.*,s.name as sku_name,f.prompt as free_prompt')
            ->where('j.merchant_id', $merchantId)->whereNull('j.merchant_hidden_at')
            ->order('j.id', 'desc')->limit(6)->select()->toArray());
        $counts = ['processing' => 0, 'attention' => 0];
        foreach (Db::name('generation_jobs')->where('merchant_id', $merchantId)->whereNull('merchant_hidden_at')
            ->field('status,COUNT(*) AS total')->group('status')->select()->toArray() as $row) {
            if (in_array((string) $row['status'], ['queued', 'pending_gateway', 'running'], true)) {
                $counts['processing'] += (int) $row['total'];
            } elseif (in_array((string) $row['status'], ['failed', 'partial', 'result_missing'], true)) {
                $counts['attention'] += (int) $row['total'];
            }
        }
        $counts['products'] = Db::name('skus')->where('merchant_id', $merchantId)->where('status', 'active')->count();
        // Configuration is not a live health check or proof of model availability.
        $imageServiceConfigured = (bool) ($newApi->configuration()['configured'] ?? false);
        return $this->render('merchant/creation_home', compact('merchant', 'user', 'recentJobs', 'counts', 'imageServiceConfigured') + [
            'pageTitle' => '创作工作台',
        ]);
    }
}
