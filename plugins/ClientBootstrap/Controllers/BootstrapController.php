<?php

namespace Plugin\ClientBootstrap\Controllers;

use App\Http\Controllers\PluginController;
use Illuminate\Http\JsonResponse;

class BootstrapController extends PluginController
{
    public function show(): JsonResponse
    {
        if (!$this->isPluginEnabled()) {
            abort(404);
        }

        $provider = trim((string) $this->getConfig('provider', 'mihomo')) ?: 'mihomo';
        $panelUrls = trim((string) $this->getConfig('panel_urls', ''));
        if ($panelUrls === '') {
            $panelUrls = trim((string) admin_setting('app_url', '')) ?: config('app.url', '');
        }

        $panels = [];
        foreach (preg_split('/\s+/', $panelUrls, -1, PREG_SPLIT_NO_EMPTY) as $url) {
            if ($address = $this->address($url, ['https', 'http'])) {
                $panels[$address] = ['url' => $address, 'description' => 'Yboard'];
            }
        }
        if ($panels === []) {
            abort(503, 'No client panel address is configured.');
        }

        $updateUrl = trim((string) $this->getConfig('update_url', '')) ?: array_key_first($panels);
        $update = $this->address($updateUrl, ['https', 'http']);
        if ($update === null) {
            abort(503, 'The client update address is invalid.');
        }

        $config = [
            'panelType' => 'xboard',
            'panels' => (object) [$provider => array_values($panels)],
            'update' => [['url' => $update, 'description' => 'Yboard Updates']],
        ];

        $supportApi = $this->address((string) $this->getConfig('support_api_url', ''), ['https', 'http']);
        $supportWs = $this->address((string) $this->getConfig('support_ws_url', ''), ['wss', 'ws']);
        if ($supportApi !== null && $supportWs !== null) {
            $config['onlineSupport'] = [[
                'url' => $supportApi,
                'description' => 'Yboard Support',
                'apiBaseUrl' => $supportApi,
                'wsBaseUrl' => $supportWs,
            ]];
        }

        return response()->json($config, 200, ['Cache-Control' => 'public, max-age=60']);
    }

    private function address(string $value, array $schemes): ?string
    {
        $value = rtrim(trim($value), '/');
        if (!filter_var($value, FILTER_VALIDATE_URL)) {
            return null;
        }

        $parts = parse_url($value);
        if (!in_array($parts['scheme'] ?? '', $schemes, true)
            || array_intersect_key($parts, array_flip(['user', 'pass', 'query', 'fragment'])) !== []) {
            return null;
        }

        return $value;
    }
}
