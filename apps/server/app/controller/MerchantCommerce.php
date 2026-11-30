<?php

declare(strict_types=1);

namespace app\controller;

use app\service\commerce\CommerceConnectionRepository;
use app\service\commerce\CommerceAdapterRegistry;
use app\service\commerce\CommerceAuditSanitizer;
use app\service\commerce\CommerceDossierRepository;
use app\service\commerce\CommerceEvidenceRepository;
use app\service\commerce\CommerceListingCopyService;
use app\service\commerce\CommerceMerchantFileImporter;
use app\service\commerce\CommercePlatformConfiguration;
use app\service\commerce\CommercePublicationPreflightProcessor;
use app\service\commerce\CommercePublicationRepository;
use app\service\commerce\CommerceSelectionPlanRepository;
use app\service\commerce\CommerceSelectionRunRepository;
use app\service\commerce\CommerceSupplyRepository;
use app\service\commerce\CommerceWorkspaceReadModel;
use app\support\Audit;
use app\support\Web;
use DomainException;
use InvalidArgumentException;
use think\Response;
use think\facade\Db;

final class MerchantCommerce extends MerchantController
{
    public function dashboard(CommerceWorkspaceReadModel $readModel): Response
    {
        [$merchant, $user] = $this->identity();
        $commerce = $readModel->dashboard((int) $merchant['id']);

        return $this->render('merchant/commerce_dashboard', compact('merchant', 'user', 'commerce') + [
            'pageTitle' => '经营总览',
        ]);
    }

    public function connections(
        CommerceConnectionRepository $connections,
        CommerceMerchantFileImporter $fileImporter,
        CommercePlatformConfiguration $configuration,
    ): Response {
        [$merchant, $user] = $this->identity();
        $merchantId = (int) $merchant['id'];

        return $this->render('merchant/commerce_connections', compact('merchant', 'user') + [
            'pageTitle' => '店铺连接',
            'connections' => $connections->connections($merchantId),
            'fileImports' => $fileImporter->imports($merchantId),
            'configuration' => $configuration->status(),
        ]);
    }

    public function downloadSelectionTemplate(CommerceMerchantFileImporter $fileImporter): Response
    {
        $this->identity();

        return Response::create($fileImporter->template(), 'html', 200)->header([
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="studio-selection-data-template.csv"',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function importSelectionData(CommerceMerchantFileImporter $fileImporter): Response
    {
        [$merchant, $user] = $this->identity();
        try {
            $uploaded = $this->request->file();
            $file = is_array($uploaded) ? ($uploaded['selection_file'] ?? null) : null;
            if (!$file || !is_object($file)) {
                throw new InvalidArgumentException('请选择要导入的 CSV 文件。');
            }
            $size = (int) $file->getSize();
            if ($size <= 0 || $size > 2 * 1024 * 1024) {
                throw new InvalidArgumentException('CSV 文件不能为空且不能超过 2MB。');
            }
            $content = file_get_contents((string) $file->getPathname());
            if (!is_string($content)) {
                throw new InvalidArgumentException('上传文件无法读取。');
            }
            $result = $fileImporter->import(
                (int) $merchant['id'],
                (int) $user['id'],
                $content,
                method_exists($file, 'getOriginalName') ? (string) $file->getOriginalName() : 'selection-data.csv',
                trim((string) $this->request->post('source_label', '')),
                trim((string) $this->request->post('methodology', '')),
                $this->request->post('authorization_confirmed', '') === '1'
            );
            $this->audit(
                (int) $user['id'],
                'commerce.merchant_file.imported',
                'commerce_sync_run',
                (int) $result['run']['id'],
                [
                    'source_type' => 'merchant_file',
                    'record_count' => (int) $result['record_count'],
                    'replayed' => (bool) $result['replayed'],
                ]
            );

            return Web::redirect(
                '/workspace/commerce/connections',
                $result['replayed']
                    ? '这份授权数据已经导入过，本次没有重复写入。'
                    : '授权数据已导入，可以在选品计划中使用。'
            );
        } catch (\Throwable $exception) {
            return Web::redirect(
                '/workspace/commerce/connections',
                merchant_operation_error($exception->getMessage(), '授权文件没有导入，请核对模板、数据来源和统计时间。'),
                'error'
            );
        }
    }

    public function plans(
        CommerceSelectionPlanRepository $plans,
        CommerceSelectionRunRepository $runs,
        CommerceConnectionRepository $connections,
    ): Response {
        [$merchant, $user] = $this->identity();
        $merchantId = (int) $merchant['id'];

        return $this->render('merchant/commerce_plans', compact('merchant', 'user') + [
            'pageTitle' => '选品计划',
            'plans' => $plans->plans($merchantId),
            'runs' => $runs->runs($merchantId, 30),
            'connections' => array_values(array_filter(
                $connections->connections($merchantId),
                static fn (array $connection): bool => (string) $connection['status'] === 'active'
            )),
            'clientRequestId' => bin2hex(random_bytes(16)),
        ]);
    }

    public function createPlan(CommerceSelectionPlanRepository $plans): Response
    {
        [$merchant, $user] = $this->identity();
        $merchantId = (int) $merchant['id'];
        $userId = (int) $user['id'];
        try {
            $sourcePlanId = max(0, (int) $this->request->post('source_plan_id', 0));
            $sourcePlan = $sourcePlanId > 0 ? $plans->plan($merchantId, $sourcePlanId) : null;
            $clientRequestId = trim((string) $this->request->post('client_request_id', ''));
            if ($clientRequestId === '') {
                throw new InvalidArgumentException('本次保存标识缺失，请刷新页面后重试。');
            }
            $planRef = $sourcePlan
                ? (string) $sourcePlan['plan_ref']
                : 'merchant-plan-' . substr(hash('sha256', $merchantId . "\0" . $clientRequestId), 0, 32);
            $version = $sourcePlan ? (int) $sourcePlan['version'] + 1 : 1;
            $featureNames = $this->listInput($this->request->post('feature_names/a', []));
            $featureWeights = (array) $this->request->post('feature_weights/a', []);
            $weights = [];
            foreach ($featureNames as $index => $feature) {
                $weight = $featureWeights[$index] ?? null;
                if (!is_numeric($weight)) {
                    throw new InvalidArgumentException('每个评分维度都必须填写有效权重。');
                }
                $weights[$feature] = (float) $weight;
            }
            $plan = $plans->createVersion(
                $merchantId,
                $userId,
                max(0, (int) $this->request->post('connection_id', 0)),
                $planRef,
                $version,
                trim((string) $this->request->post('name', '')),
                $this->listInput($this->request->post('category_refs/a', [])),
                $this->listInput($this->request->post('data_sources/a', [])),
                [
                    'version' => 'plan-' . $planRef . '-v' . $version,
                    'weights' => $weights,
                    'required_gates' => $this->listInput($this->request->post('required_gates/a', [])),
                    'minimum_score' => (float) $this->request->post('minimum_score', 0),
                ],
                max(1, (int) $this->request->post('daily_candidate_limit', 10))
            );
            $this->audit($userId, 'commerce.selection_plan.created', 'commerce_selection_plan', (int) $plan['id'], [
                'version' => (int) $plan['version'],
                'connection_id' => (int) $plan['connection_id'],
            ]);

            return Web::redirect('/workspace/commerce/plans', '选品计划版本已保存，请核对后再启用。');
        } catch (\Throwable $exception) {
            return Web::redirect(
                '/workspace/commerce/plans',
                merchant_operation_error($exception->getMessage(), '选品计划没有保存，请检查必填信息后重试。'),
                'error'
            );
        }
    }

    public function activatePlan(int $id, CommerceSelectionPlanRepository $plans): Response
    {
        return $this->changePlanStatus($id, $plans, true);
    }

    public function pausePlan(int $id, CommerceSelectionPlanRepository $plans): Response
    {
        return $this->changePlanStatus($id, $plans, false);
    }

    public function queueSelection(int $id, CommerceSelectionPlanRepository $plans, CommerceSelectionRunRepository $runs): Response
    {
        [$merchant, $user] = $this->identity();
        $merchantId = (int) $merchant['id'];
        try {
            $plan = $plans->plan($merchantId, $id);
            if ((string) $plan['status'] !== 'active') {
                throw new DomainException('请先启用选品计划。');
            }
            $snapshots = Db::name('commerce_data_snapshots')->alias('s')
                ->join('commerce_sync_runs r', 'r.id = s.sync_run_id')
                ->where('s.merchant_id', $merchantId)
                ->where('s.connection_id', (int) $plan['connection_id'])
                ->where('r.connection_epoch', (int) $plan['connection_epoch'])
                ->where('r.status', 'completed')
                ->whereIn('s.dataset', $plan['data_sources'])
                ->order('s.collected_at', 'desc')
                ->order('s.id', 'desc')
                ->limit(500)
                ->column('s.id');
            if ($snapshots === []) {
                throw new DomainException('当前计划还没有可用的数据快照，请先完成合法数据同步。');
            }
            $run = $runs->queue(
                $merchantId,
                $id,
                array_map('intval', $snapshots),
                [
                    'from' => trim((string) $this->request->post('window_from', '')),
                    'to' => trim((string) $this->request->post('window_to', '')),
                    'timezone' => 'Asia/Shanghai',
                ]
            );
            $this->audit((int) $user['id'], 'commerce.selection_run.queued', 'commerce_selection_run', (int) $run['id'], [
                'plan_id' => $id,
                'snapshot_count' => count($snapshots),
            ]);

            return Web::redirect('/workspace/commerce/plans', '选品运行已排队，结果会进入候选机会。');
        } catch (\Throwable $exception) {
            return Web::redirect(
                '/workspace/commerce/plans',
                merchant_operation_error($exception->getMessage(), '选品运行没有创建，请检查计划和数据状态。'),
                'error'
            );
        }
    }

    public function candidates(CommerceEvidenceRepository $evidence, CommerceSupplyRepository $supplies): Response
    {
        [$merchant, $user] = $this->identity();
        $merchantId = (int) $merchant['id'];
        $status = trim((string) $this->request->get('status', ''));
        $status = in_array($status, ['needs_supply', 'supply_matched', 'rejected'], true) ? $status : '';

        return $this->render('merchant/commerce_candidates', compact('merchant', 'user', 'status') + [
            'pageTitle' => '候选机会',
            'candidates' => $evidence->candidates($merchantId, $status !== '' ? $status : null),
            'supplies' => $supplies->matchableItems($merchantId),
        ]);
    }

    public function supplies(CommerceSupplyRepository $supplies): Response
    {
        [$merchant, $user] = $this->identity();

        return $this->render('merchant/commerce_supplies', compact('merchant', 'user') + [
            'pageTitle' => '合法货源',
            'supplies' => $supplies->items((int) $merchant['id']),
            'clientRequestId' => bin2hex(random_bytes(16)),
        ]);
    }

    public function registerSupply(CommerceSupplyRepository $supplies): Response
    {
        [$merchant, $user] = $this->identity();
        $merchantId = (int) $merchant['id'];
        try {
            $price = $this->request->post('price', null);
            $inventory = $this->request->post('inventory', null);
            if (!is_numeric($price) || !is_numeric($inventory)
                || (float) $price < 0
                || (float) $inventory < 0
                || (float) (int) $inventory !== (float) $inventory) {
                throw new InvalidArgumentException('价格必须是非负数字，库存必须是非负整数。');
            }
            $referenceUrl = trim((string) $this->request->post('reference_url', ''));
            if (!$this->validReferenceUrl($referenceUrl)) {
                throw new InvalidArgumentException('参考图必须是当前站内路径或 HTTPS 地址。');
            }
            $clientRequestId = trim((string) $this->request->post('client_request_id', ''));
            if ($clientRequestId === '') {
                throw new InvalidArgumentException('本次保存标识缺失，请刷新页面后重试。');
            }
            $observedAt = Web::now();
            $sourcePathPrefix = 'merchant_confirmed_form.' . substr(hash('sha256', $clientRequestId), 0, 16) . '.';
            $provenanceFields = [
                'title', 'category_ref', 'qualification_status',
                'skus.0.sku_ref', 'skus.0.price', 'skus.0.inventory',
                'facts.material', 'images.0.asset_ref', 'images.0.file_url', 'images.0.usage_authorized',
                'fulfillment.freight_template_ref', 'fulfillment.ship_from', 'fulfillment.after_sales',
            ];
            $supply = $supplies->register($merchantId, [
                'supply_ref' => 'merchant-supply-' . substr(hash('sha256', $merchantId . "\0" . $clientRequestId), 0, 32),
                'supply_version' => trim((string) $this->request->post('supply_version', 'v1')),
                'source_type' => 'merchant_input',
                'title' => trim((string) $this->request->post('title', '')),
                'category_ref' => trim((string) $this->request->post('category_ref', '')),
                'skus' => [[
                    'sku_ref' => trim((string) $this->request->post('sku_ref', '')),
                    'price' => (float) $price,
                    'inventory' => (int) $inventory,
                ]],
                'facts' => ['material' => trim((string) $this->request->post('material', ''))],
                'images' => [[
                    'asset_ref' => $referenceUrl,
                    'file_url' => $referenceUrl,
                    'usage_authorized' => $this->request->post('usage_authorized', '') === '1',
                ]],
                'qualification_status' => trim((string) $this->request->post('qualification_status', '')),
                'qualifications' => [],
                'fulfillment' => [
                    'freight_template_ref' => trim((string) $this->request->post('freight_template_ref', '')),
                    'ship_from' => trim((string) $this->request->post('ship_from', '')),
                    'after_sales' => trim((string) $this->request->post('after_sales', '')),
                ],
                'provenance' => array_map(
                    static fn (string $field): array => [
                        'field' => $field,
                        'source_path' => $sourcePathPrefix . $field,
                        'observed_at' => $observedAt,
                    ],
                    $provenanceFields
                ),
            ]);
            $this->audit((int) $user['id'], 'commerce.supply.registered', 'commerce_supply_item', (int) $supply['id'], [
                'source_type' => 'merchant_input',
                'version' => (string) $supply['supply_version'],
            ]);

            return Web::redirect('/workspace/commerce/supplies', '货源版本已保存。只有完成匹配和商品资料确认后，才能进入生成与上架。');
        } catch (\Throwable $exception) {
            return Web::redirect(
                '/workspace/commerce/supplies',
                merchant_operation_error($exception->getMessage(), '货源资料没有保存，请检查事实、库存、资质和履约信息。'),
                'error'
            );
        }
    }

    public function matchSupply(int $id, CommerceEvidenceRepository $evidence): Response
    {
        [$merchant, $user] = $this->identity();
        try {
            $candidate = $evidence->matchSupply(
                (int) $merchant['id'],
                $id,
                max(0, (int) $this->request->post('supply_item_id', 0))
            );
            $this->audit((int) $user['id'], 'commerce.candidate.supply_matched', 'commerce_selection_candidate', $id, [
                'status' => (string) $candidate['status'],
            ]);

            return Web::redirect('/workspace/commerce/candidates', '已核对货源版本已匹配，可以建立商品资料。');
        } catch (\Throwable $exception) {
            return Web::redirect(
                '/workspace/commerce/candidates',
                merchant_operation_error($exception->getMessage(), '货源匹配没有完成，请核对类目和货源状态。'),
                'error'
            );
        }
    }

    public function dossiers(
        CommerceDossierRepository $dossiers,
        CommerceSupplyRepository $supplies,
        CommerceListingCopyService $listingCopy,
    ): Response
    {
        [$merchant, $user] = $this->identity();
        $merchantId = (int) $merchant['id'];

        return $this->render('merchant/commerce_dossiers', compact('merchant', 'user') + [
            'pageTitle' => '商品资料',
            'dossiers' => $dossiers->dossiers($merchantId),
            'supplies' => $supplies->matchableItems($merchantId),
            'copyConfiguration' => $listingCopy->configuration(),
            'matchedCandidates' => Db::name('commerce_selection_candidates')->alias('c')
                ->join('commerce_supply_items s', 's.id = c.matched_supply_item_id')
                ->where('c.merchant_id', $merchantId)
                ->where('c.status', 'supply_matched')
                ->where('s.status', 'active')
                ->whereIn('s.qualification_status', ['verified', 'not_required'])
                ->field('c.*')
                ->order('c.id', 'desc')
                ->select()
                ->toArray(),
        ]);
    }

    public function createDossier(CommerceDossierRepository $dossiers): Response
    {
        [$merchant, $user] = $this->identity();
        $merchantId = (int) $merchant['id'];
        $candidateId = max(0, (int) $this->request->post('candidate_id', 0));
        try {
            $candidate = Db::name('commerce_selection_candidates')
                ->where('id', $candidateId)
                ->where('merchant_id', $merchantId)
                ->where('status', 'supply_matched')
                ->find();
            $supplyItemId = (int) ($candidate['matched_supply_item_id'] ?? 0);
            if ($supplyItemId <= 0) {
                throw new DomainException('候选还没有锁定可用货源版本。');
            }
            $version = (int) Db::name('commerce_product_dossiers')
                ->where('merchant_id', $merchantId)
                ->where('candidate_id', $candidateId)
                ->max('version') + 1;
            $dossier = $dossiers->createVersion($merchantId, $candidateId, $supplyItemId, max(1, $version), []);
            $this->audit((int) $user['id'], 'commerce.dossier.created', 'commerce_product_dossier', (int) $dossier['id'], [
                'candidate_id' => $candidateId,
                'version' => (int) $dossier['version'],
            ]);

            return Web::redirect('/workspace/commerce/dossiers', '商品资料版本已建立，请逐项核对后提交确认。');
        } catch (\Throwable $exception) {
            return Web::redirect(
                '/workspace/commerce/dossiers',
                merchant_operation_error($exception->getMessage(), '商品资料没有建立，请先完成合法货源匹配。'),
                'error'
            );
        }
    }

    public function requestDossierConfirmation(int $id, CommerceDossierRepository $dossiers): Response
    {
        return $this->changeDossier($id, $dossiers, false);
    }

    public function confirmDossier(int $id, CommerceDossierRepository $dossiers): Response
    {
        return $this->changeDossier($id, $dossiers, true);
    }

    public function generateDossierCopy(int $id, CommerceListingCopyService $listingCopy): Response
    {
        [$merchant, $user] = $this->identity();
        try {
            $listingCopy->generate((int) $merchant['id'], $id, (int) $user['id']);
            $this->audit((int) $user['id'], 'commerce.dossier.copy_generated', 'commerce_product_dossier', $id, [
                'source' => 'sub2api',
            ]);

            return Web::redirect('/workspace/commerce/dossiers', 'AI 上架文案草稿已生成，请逐项核对后保存。');
        } catch (\Throwable $exception) {
            return Web::redirect(
                '/workspace/commerce/dossiers',
                merchant_operation_error($exception->getMessage(), 'AI 上架文案没有生成，可以稍后重试或手动填写。'),
                'error'
            );
        }
    }

    public function saveDossierCopy(int $id, CommerceListingCopyService $listingCopy): Response
    {
        [$merchant, $user] = $this->identity();
        try {
            $listingCopy->saveManual((int) $merchant['id'], $id, (int) $user['id'], [
                'title' => trim((string) $this->request->post('title', '')),
                'short_title' => trim((string) $this->request->post('short_title', '')),
                'merchant_recommendation' => trim((string) $this->request->post('merchant_recommendation', '')),
                'selling_points' => $this->listInput($this->request->post('selling_points', '')),
                'product_introduction' => trim((string) $this->request->post('product_introduction', '')),
                'detail_description' => trim((string) $this->request->post('detail_description', '')),
                'specification_draft' => trim((string) $this->request->post('specification_draft', '')),
            ]);
            $this->audit((int) $user['id'], 'commerce.dossier.copy_saved', 'commerce_product_dossier', $id, [
                'source' => 'merchant',
            ]);

            return Web::redirect('/workspace/commerce/dossiers', '上架文案草稿已保存，请核对商品事实后提交最终确认。');
        } catch (\Throwable $exception) {
            return Web::redirect(
                '/workspace/commerce/dossiers',
                merchant_operation_error($exception->getMessage(), '上架文案没有保存，请检查必填内容和数字参数。'),
                'error'
            );
        }
    }

    public function listings(
        CommercePublicationRepository $publications,
        CommerceDossierRepository $dossiers,
        CommerceConnectionRepository $connections,
        CommercePlatformConfiguration $configuration,
    ): Response {
        [$merchant, $user] = $this->identity();
        $merchantId = (int) $merchant['id'];
        $status = trim((string) $this->request->get('status', ''));
        $allowedStatuses = [
            'draft', 'preflight_failed', 'ready_to_confirm', 'submitting', 'result_unknown',
            'submitted', 'reviewing', 'listed', 'rejected', 'offline',
        ];
        $status = in_array($status, $allowedStatuses, true) ? $status : '';

        return $this->render('merchant/commerce_listings', compact('merchant', 'user', 'status') + [
            'pageTitle' => '上架工作台',
            'publications' => $publications->publications($merchantId, $status !== '' ? $status : null),
            'dossiers' => array_values(array_filter(
                $dossiers->dossiers($merchantId),
                static fn (array $dossier): bool => (string) $dossier['status'] === 'confirmed'
                    && (string) ($dossier['copy_status'] ?? '') === 'confirmed'
            )),
            'connections' => array_values(array_filter(
                $connections->connections($merchantId),
                static fn (array $connection): bool => (string) $connection['status'] === 'active'
                    && (string) $connection['platform'] === 'douyin'
            )),
            'configuration' => $configuration->status(),
            'clientRequestId' => bin2hex(random_bytes(16)),
        ]);
    }

    public function createListing(CommercePublicationRepository $publications, CommerceDossierRepository $dossiers): Response
    {
        [$merchant, $user] = $this->identity();
        $merchantId = (int) $merchant['id'];
        try {
            $dossier = $dossiers->dossier($merchantId, max(0, (int) $this->request->post('dossier_id', 0)));
            if ((string) $dossier['status'] !== 'confirmed') {
                throw new DomainException('请先确认当前商品资料版本。');
            }
            if ((string) ($dossier['copy_status'] ?? '') !== 'confirmed') {
                throw new DomainException('请先确认当前版本的完整上架文案。');
            }
            $publication = $publications->createDraft(
                $merchantId,
                max(0, (int) $this->request->post('connection_id', 0)),
                (int) $dossier['id'],
                'draft',
                trim((string) $this->request->post('client_request_id', '')),
                [
                    'title' => (string) $dossier['title'],
                    'category_ref' => (string) $dossier['category_ref'],
                    'skus' => $dossier['skus'],
                    'facts' => $dossier['facts'],
                    'images' => $dossier['images'],
                    'qualifications' => $dossier['qualifications'],
                    'fulfillment' => $dossier['fulfillment'],
                    'listing_copy' => $dossier['copy_payload'],
                    'listing_copy_provenance' => $dossier['copy_provenance'],
                ]
            );
            $this->audit((int) $user['id'], 'commerce.listing.created', 'commerce_listing_publication', (int) $publication['id'], [
                'dossier_id' => (int) $dossier['id'],
                'publish_mode' => 'draft',
            ]);

            return Web::redirect('/workspace/commerce/listings', '上架草稿已建立。完成平台动态预检后，才会开放逐商品确认。');
        } catch (\Throwable $exception) {
            return Web::redirect(
                '/workspace/commerce/listings',
                merchant_operation_error($exception->getMessage(), '上架草稿没有建立，请检查店铺连接和商品资料。'),
                'error'
            );
        }
    }

    public function preflightListing(
        int $id,
        CommercePublicationRepository $publications,
        CommerceConnectionRepository $connections,
        CommerceAdapterRegistry $adapters,
        CommercePlatformConfiguration $configuration,
        CommerceAuditSanitizer $sanitizer,
    ): Response {
        [$merchant, $user] = $this->identity();
        $status = $configuration->status();
        $publisher = $adapters->listingPublisher();
        if (empty($status['preflight_ready']) || $publisher === null) {
            return Web::redirect(
                '/workspace/commerce/listings',
                '平台预检暂不可用，请联系管理员确认开通状态。',
                'error'
            );
        }
        try {
            $publication = (new CommercePublicationPreflightProcessor(
                $publications,
                $connections,
                $publisher,
                $sanitizer
            ))->process((int) $merchant['id'], $id);
            $this->audit((int) $user['id'], 'commerce.listing.preflighted', 'commerce_listing_publication', $id, [
                'status' => (string) $publication['status'],
                'passed' => (string) $publication['status'] === 'ready_to_confirm',
            ]);
            if ((string) $publication['status'] === 'ready_to_confirm') {
                return Web::redirect('/workspace/commerce/listings', '平台动态预检已通过，可以核对并确认这一件商品。');
            }

            return Web::redirect(
                '/workspace/commerce/listings',
                merchant_operation_error($publication['last_error_message'] ?? '', '平台预检未通过，请核对商品资料后重试。'),
                'error'
            );
        } catch (\Throwable $exception) {
            return Web::redirect(
                '/workspace/commerce/listings',
                merchant_operation_error($exception->getMessage(), '平台动态预检没有完成，请稍后重试。'),
                'error'
            );
        }
    }

    public function confirmListing(
        int $id,
        CommercePublicationRepository $publications,
        CommercePlatformConfiguration $configuration,
    ): Response {
        [$merchant, $user] = $this->identity();
        $status = $configuration->status();
        if (!$status['publishing_ready']) {
            return Web::redirect(
                '/workspace/commerce/listings',
                '暂不能提交商品上架，请联系管理员确认开通状态。',
                'error'
            );
        }
        try {
            if ($this->request->post('explicit_action', '') !== '1') {
                throw new DomainException('请先勾选确认，表示你已核对本次提交内容。');
            }
            $publication = $publications->confirmAndQueue(
                (int) $merchant['id'],
                $id,
                (int) $user['id'],
                Web::now(),
                true
            );
            $this->audit((int) $user['id'], 'commerce.listing.confirmed', 'commerce_listing_publication', $id, [
                'status' => (string) $publication['status'],
                'automation_level' => 'L2',
            ]);

            return Web::redirect('/workspace/commerce/listings', '已确认本次上架内容，正在等待平台提交与结果回读。');
        } catch (\Throwable $exception) {
            return Web::redirect(
                '/workspace/commerce/listings',
                merchant_operation_error($exception->getMessage(), '本次上架确认没有完成，请重新核对预检和资料版本。'),
                'error'
            );
        }
    }

    private function changePlanStatus(int $id, CommerceSelectionPlanRepository $plans, bool $active): Response
    {
        [$merchant, $user] = $this->identity();
        try {
            $plan = $active
                ? $plans->activate((int) $merchant['id'], $id)
                : $plans->pause((int) $merchant['id'], $id);
            $this->audit(
                (int) $user['id'],
                $active ? 'commerce.selection_plan.activated' : 'commerce.selection_plan.paused',
                'commerce_selection_plan',
                $id,
                ['status' => (string) $plan['status']]
            );

            return Web::redirect('/workspace/commerce/plans', $active ? '选品计划已启用。' : '选品计划已暂停。');
        } catch (\Throwable $exception) {
            return Web::redirect(
                '/workspace/commerce/plans',
                merchant_operation_error($exception->getMessage(), '计划状态没有改变，请刷新后重试。'),
                'error'
            );
        }
    }

    private function changeDossier(int $id, CommerceDossierRepository $dossiers, bool $confirm): Response
    {
        [$merchant, $user] = $this->identity();
        try {
            $dossier = $confirm
                ? $dossiers->confirm((int) $merchant['id'], $id, (int) $user['id'], Web::now())
                : $dossiers->requestConfirmation((int) $merchant['id'], $id);
            $this->audit(
                (int) $user['id'],
                $confirm ? 'commerce.dossier.confirmed' : 'commerce.dossier.review_requested',
                'commerce_product_dossier',
                $id,
                ['status' => (string) $dossier['status'], 'version' => (int) $dossier['version']]
            );

            return Web::redirect(
                '/workspace/commerce/dossiers',
                $confirm ? '商品资料已确认，可以进入套图和上架准备。' : '商品资料已进入最终确认，请逐项核对后确认。'
            );
        } catch (\Throwable $exception) {
            return Web::redirect(
                '/workspace/commerce/dossiers',
                merchant_operation_error($exception->getMessage(), '商品资料状态没有改变，请检查缺失事实和字段来源。'),
                'error'
            );
        }
    }

    /** @return list<string> */
    private function listInput(mixed $value): array
    {
        $values = is_array($value) ? $value : preg_split('/[\r\n,，]+/u', (string) $value);
        $normalized = [];
        foreach ((array) $values as $item) {
            if (is_array($item) || is_object($item)) {
                continue;
            }
            $item = trim((string) $item);
            if ($item !== '') {
                $normalized[] = $item;
            }
        }

        return array_values(array_unique($normalized));
    }

    private function validReferenceUrl(string $url): bool
    {
        if ($url === '' || str_starts_with($url, '//') || str_contains($url, "\0") || str_contains($url, '..')) {
            return false;
        }
        if (str_starts_with($url, '/')) {
            return true;
        }

        return filter_var($url, FILTER_VALIDATE_URL) !== false
            && strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https'
            && parse_url($url, PHP_URL_USER) === null
            && parse_url($url, PHP_URL_PASS) === null;
    }

    private function audit(int $userId, string $action, string $objectType, int $objectId, array $details): void
    {
        Audit::log('merchant_user', $userId, $action, $objectType, $objectId, $this->request->ip(), $details);
    }
}
