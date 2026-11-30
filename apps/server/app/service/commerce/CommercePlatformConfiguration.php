<?php

declare(strict_types=1);

namespace app\service\commerce;

use app\service\SystemSettings;

final class CommercePlatformConfiguration
{
    public function __construct(
        private readonly CommerceAdapterRegistry $adapters,
        private readonly SystemSettings $settings,
    ) {
    }

    /** @return array<string,mixed> */
    public function status(): array
    {
        $applicationType = strtolower(trim((string) env('DOUYIN_APPLICATION_TYPE', '')));
        $appKeyConfigured = trim((string) env('DOUYIN_APP_KEY', '')) !== '';
        $secretConfigured = trim((string) env('DOUYIN_APP_SECRET', '')) !== '';
        $redirectUri = trim((string) env('DOUYIN_REDIRECT_URI', ''));
        $authorizationEntry = trim((string) env('DOUYIN_AUTHORIZATION_ENTRY_URL', ''));
        $redirectReady = $this->approvedHttpsUrl($redirectUri, false);
        $authorizationEntryReady = $this->approvedHttpsUrl($authorizationEntry, true);
        $toolApplication = in_array($applicationType, ['tool', 'software_service_provider'], true);
        $toolApplicationVerified = filter_var(
            env('DOUYIN_TOOL_APPLICATION_VERIFIED', false),
            FILTER_VALIDATE_BOOL
        );
        $platformWritesEnabled = filter_var(
            env('DOUYIN_PLATFORM_WRITES_ENABLED', false),
            FILTER_VALIDATE_BOOL
        );
        $adapterStatus = $this->adapters->status();

        $missing = [];
        if (!$toolApplication) {
            $missing[] = '工具型应用类型';
        }
        if (!$toolApplicationVerified) {
            $missing[] = '工具型应用资格核验';
        }
        if (!$appKeyConfigured) {
            $missing[] = '应用标识';
        }
        if (!$secretConfigured) {
            $missing[] = '应用密钥';
        }
        if (!$redirectReady) {
            $missing[] = 'HTTPS 授权回调地址';
        }
        if (!$authorizationEntryReady) {
            $missing[] = '官方授权入口';
        }

        $authorizationReady = $missing === [];
        $preflightReady = $authorizationReady && $adapterStatus['listing_publisher'];

        return [
            'application_type' => $toolApplication ? 'tool' : 'unverified',
            'tool_application_verified' => $toolApplication && $toolApplicationVerified,
            'app_key_configured' => $appKeyConfigured,
            'app_secret_configured' => $secretConfigured,
            'redirect_uri_configured' => $redirectReady,
            'authorization_entry_configured' => $authorizationEntryReady,
            'authorization_ready' => $authorizationReady,
            'shop_data_adapter_ready' => $adapterStatus['shop_data_reader'],
            'selection_provider_ready' => $adapterStatus['selection_provider'],
            'listing_adapter_ready' => $adapterStatus['listing_publisher'],
            'listing_copy_model_configured' => trim($this->settings->get('commerce_listing_copy_model')) !== '',
            'platform_writes_enabled' => $platformWritesEnabled,
            'preflight_ready' => $preflightReady,
            'publishing_ready' => $preflightReady && $platformWritesEnabled,
            'missing' => $missing,
        ];
    }

    private function approvedHttpsUrl(string $url, bool $officialHostOnly): bool
    {
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return false;
        }
        $host = strtolower(trim((string) ($parts['host'] ?? '')));
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return false;
        }

        return !$officialHostOnly || $host === 'jinritemai.com' || str_ends_with($host, '.jinritemai.com');
    }
}
