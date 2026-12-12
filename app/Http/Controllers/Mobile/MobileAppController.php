<?php

namespace App\Http\Controllers\Mobile;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Mobile\Concerns\RespondsWithMobileApi;
use App\Models\MobileAppConfig;
use App\Services\Mobile\MobileBookingService;
use App\Services\Mobile\MobileAppTelemetry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MobileAppController extends Controller
{
    use RespondsWithMobileApi;

    public function show(Request $request, MobileBookingService $bookings)
    {
        app(MobileAppTelemetry::class)->syncRuntime();
        $row = null;
        $companyId = (int) config('mobile.company_id');
        if ($companyId > 0 && Schema::hasTable('mobile_app_configs')) {
            $row = MobileAppConfig::where('company_id', $companyId)->first();
        }

        $features = array_merge((array) config('mobile.features', []), (array) optional($row)->features);
        $paymentMethods = $companyId > 0 ? $bookings->paymentMethods() : [];
        // Do not advertise modules that do not have a compatible mobile backend yet.
        $features['notifications'] = \App\Services\Mobile\MobileNotificationInbox::enabled();
        $features['push_notifications'] = $features['notifications'] && app(\App\Services\Mobile\MobilePushGateway::class)->configured();
        $features['promotions'] = false;
        $features['online_payments'] = !config('mobile_payments.preview_only') && count(array_diff($paymentMethods, ['counter'])) > 0;

        // One server-clock snapshot keeps the timestamp and calendar day consistent.
        $serverNow = now(config('app.timezone'));

        // Passenger builds distributed before platform reporting were Android-only.
        $query = $request->query();
        $platform = array_key_exists('platform', $query) ? $query['platform'] : 'android';
        return $this->success($this->releaseSettings($companyId, $row, $platform) + [
            'server_time' => $serverNow->toIso8601String(),
            'server_date' => $serverNow->toDateString(),
            'timezone' => config('app.timezone'),
            'maintenance_mode' => $row ? (bool) $row->maintenance_mode : (bool) config('mobile.maintenance_mode'),
            'maintenance_message' => optional($row)->maintenance_message ?: config('mobile.maintenance_message'),
            'support_phone' => optional($row)->support_phone ?: config('mobile.support_phone'),
            'support_whatsapp' => optional($row)->support_whatsapp ?: config('mobile.support_whatsapp'),
            'support_email' => optional($row)->support_email ?: config('mobile.support_email'),
            'social_links' => $this->socialLinks($companyId, $platform),
            'payment_environment' => config('mobile_payments.environment'),
            'payment_preview' => (bool) config('mobile_payments.preview_only'),
            'features' => $features,
        ], 'App configuration retrieved.')->header('Cache-Control', 'no-store, private');
    }

    private function socialLinks(int $companyId, $platform): array
    {
        if ($companyId <= 0 || !Schema::hasTable('mobile_app_social_links')) {
            return [];
        }

        $channels = ['facebook', 'instagram', 'youtube', 'tiktok'];
        if ($platform === 'android' || $platform === 'ios') {
            $channels[] = $platform === 'ios' ? 'app_store' : 'google_play';
        }
        $urls = DB::table('mobile_app_social_links')->where('company_id', $companyId)
            ->where('enabled', true)->whereIn('channel', $channels)->pluck('url', 'channel');
        $links = [];
        foreach ($channels as $channel) {
            $url = $urls->get($channel);
            if (is_string($url) && filter_var($url, FILTER_VALIDATE_URL)
                && parse_url($url, PHP_URL_SCHEME) === 'https' && parse_url($url, PHP_URL_HOST)
                && parse_url($url, PHP_URL_USER) === null && strpos($url, '\\') === false) {
                $links[] = ['channel' => $channel, 'url' => $url];
            }
        }
        return $links;
    }

    private function releaseSettings(int $companyId, ?MobileAppConfig $row, $platform): array
    {
        $settings = [
            'latest_version' => optional($row)->latest_version ?: config('mobile.latest_version'),
            'minimum_supported_version' => optional($row)->minimum_supported_version ?: config('mobile.minimum_supported_version'),
            'force_update' => $row ? (bool) $row->force_update : (bool) config('mobile.force_update'),
            'android_store_url' => optional($row)->android_store_url ?: config('mobile.android_store_url'),
            'ios_store_url' => optional($row)->ios_store_url ?: config('mobile.ios_store_url'),
        ];
        if (!in_array($platform, ['android', 'ios'], true)) {
            return $settings;
        }

        if ($companyId > 0 && Schema::hasTable('mobile_app_release_policies')) {
            $policies = DB::table('mobile_app_release_policies')->where('company_id', $companyId)
                ->whereIn('platform', ['android', 'ios'])->get();
            foreach ($policies as $policy) {
                $settings[$policy->platform . '_store_url'] = $policy->store_url;
            }
            $policy = $policies->firstWhere('platform', $platform);
            if ($policy) {
                $settings['latest_version'] = $policy->latest_version;
                $settings['minimum_supported_version'] = $policy->minimum_supported_version;
                $settings['force_update'] = (bool) $policy->force_update;
                return $settings;
            }
        }

        // Keep the existing Android environment minimum until its first portal policy is saved.
        $required = config('mobile.android_required_version');
        $url = $settings['android_store_url'];
        if ($platform === 'android' && is_string($required)
            && preg_match('/\A(?:0|[1-9][0-9]{0,8})(?:\.(?:0|[1-9][0-9]{0,8})){2}\z/', $required)
            && filter_var($url, FILTER_VALIDATE_URL)
            && strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https') {
            foreach (['minimum_supported_version', 'latest_version'] as $field) {
                if (version_compare($settings[$field], $required, '<')) {
                    $settings[$field] = $required;
                }
            }
        }
        return $settings;
    }
}
