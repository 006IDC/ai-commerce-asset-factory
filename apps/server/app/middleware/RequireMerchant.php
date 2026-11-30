<?php

declare(strict_types=1);

namespace app\middleware;

use app\support\AuthSession;
use app\support\Web;
use Closure;
use think\Request;
use think\Response;
use think\facade\Db;
use think\facade\Session;

final class RequireMerchant
{
    public function handle(Request $request, Closure $next): Response
    {
        $userId = (int) Session::get('merchant_user_id', 0);
        $merchantId = (int) Session::get('merchant_id', 0);
        if ($userId <= 0 || $merchantId <= 0) {
            return $this->reject($request, '请先登录商家工作台。');
        }

        $user = Db::name('merchant_users')->where('id', $userId)->where('merchant_id', $merchantId)->find();
        $merchant = Db::name('merchants')->where('id', $merchantId)->find();
        if (!$user || !$merchant || $user['status'] !== 'active' || $merchant['status'] !== 'active') {
            Session::clear();
            return $this->reject($request, '账号不可用，请联系管理员。');
        }
        if (!AuthSession::merchantIsCurrent($user)) {
            Session::clear();
            return $this->reject($request, '登录状态已失效，请使用当前密码重新登录。');
        }

        return $next($request);
    }

    private function reject(Request $request, string $message): Response
    {
        $loginUrl = '/login';
        $method = strtoupper($request->method());
        $returnCandidate = ($method === 'GET' || $method === 'HEAD')
            ? $request->url()
            : (string) $request->header('referer', '');
        if ($returnCandidate !== '') {
            $returnTo = $this->safeReturnTo($returnCandidate);
            $loginUrl .= '?return_to=' . rawurlencode($returnTo);
        }

        $accept = strtolower((string) $request->header('accept', ''));
        $requestedWith = strtolower((string) $request->header('x-requested-with', ''));
        if (str_contains($accept, 'application/json') || $requestedWith === 'xmlhttprequest') {
            return Response::create([
                'ok' => false,
                'message' => $message,
                'errorCode' => 'authentication_required',
                'loginUrl' => $loginUrl,
            ], 'json')->code(401)->header(['Cache-Control' => 'no-store']);
        }

        return Web::redirect($loginUrl, $message, 'error');
    }

    private function safeReturnTo(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        if (!str_starts_with($path, '/workspace')) {
            return '/workspace';
        }
        $query = (string) parse_url($url, PHP_URL_QUERY);

        return $path . ($query !== '' ? '?' . $query : '');
    }
}
