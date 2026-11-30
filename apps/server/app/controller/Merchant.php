<?php

declare(strict_types=1);

namespace app\controller;

use app\service\PlanService;
use app\support\Audit;
use app\support\Web;
use think\Response;
use think\facade\Db;
use think\facade\Session;

final class Merchant extends MerchantController
{
    public function dashboard(): Response
    {
        return Web::redirect('/workspace/generate');
    }

    public function retiredFeature(): Response
    {
        return Web::redirect('/workspace/generate', '该功能已并入精简后的商品套图和生成记录。历史图片仍可在生成记录中查看和下载。');
    }

    public function usage(PlanService $plans): Response
    {
        [$merchant, $user] = $this->identity();
        $ledger = Db::name('credit_ledger')->where('merchant_id', $merchant['id'])->order('id', 'desc')->limit(100)->select()->toArray();
        $usedCredits = abs((int) Db::name('credit_ledger')->where('merchant_id', $merchant['id'])
            ->whereIn('type', ['consume', 'recognition_consume', 'content_violation_penalty'])->sum('amount'));

        $subscription = $plans->currentSubscription((int) $merchant['id']);
        return $this->render('merchant/usage', compact('merchant', 'user', 'ledger', 'usedCredits', 'subscription') + ['pageTitle' => '点数余额与用量']);
    }

    public function plans(PlanService $plans): Response
    {
        [$merchant, $user] = $this->identity();
        $catalog = $plans->catalogForMerchant((int) $merchant['id']);
        $availablePlans = $catalog['plans'];
        $subscription = $catalog['subscription'];
        $generationUsageToday = $subscription ? $plans->generationUsageToday((int) $merchant['id']) : 0;

        return $this->render('merchant/plans', compact('merchant', 'user', 'availablePlans', 'subscription', 'generationUsageToday') + ['pageTitle' => '套餐购买']);
    }

    public function purchasePlan(int $id, PlanService $plans): Response
    {
        [$merchant, $user] = $this->identity();
        try {
            $purchase = $plans->purchase($id, (int) $merchant['id'], (int) $user['id']);
        } catch (\Throwable $exception) {
            return Web::redirect('/workspace/plans', merchant_operation_error($exception->getMessage(), '套餐购买没有完成，请确认点数和套餐状态后重试。'), 'error');
        }
        Audit::log('merchant_user', (int) $user['id'], 'plan.purchase', 'merchant_subscription', (int) $purchase['id'], $this->request->ip(), [
            'plan_name' => $purchase['planName'],
            'price_credits' => $purchase['priceCredits'],
            'expires_at' => $purchase['expiresAt'],
            'purchase_mode' => $purchase['purchaseMode'],
            'upgrade_credit' => $purchase['upgradeCredit'],
        ]);

        $message = $purchase['purchaseMode'] === 'upgrade' ? '套餐升级成功' : '套餐购买成功';
        return Web::redirect('/workspace/plans', $message . '，有效期至 ' . $purchase['expiresAt'] . '。');
    }

    public function account(PlanService $plans): Response
    {
        [$merchant, $user] = $this->identity();
        if ($this->request->get('reset_email') === '1') {
            Session::delete('pending_account_email');
        }
        $members = Db::name('merchant_users')->where('merchant_id', $merchant['id'])->order('id', 'asc')->select()->toArray();
        $subscription = $plans->currentSubscription((int) $merchant['id']);

        return $this->render('merchant/account', compact('merchant', 'user', 'members', 'subscription') + [
            'pageTitle' => '账户设置',
            'pendingAccountEmail' => (string) Session::get('pending_account_email', ''),
        ]);
    }
}
