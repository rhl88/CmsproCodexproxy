<?php

namespace App\Apps\CmsproCodexproxy\Controllers\Admin;

use App\Apps\CmsproCodexproxy\Services\SettingService;
use App\Models\AppModel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class SettingController extends Controller
{
    /**
     * 可保存配置键白名单（与 Config/codexproxy.php 键集合一致）
     *
     * 防止通过配置保存接口写入任意 code 值（S8 规范：禁止 $request->all() 直接接收）。
     */
    protected const ALLOWED_KEYS = [
        'proxy_prefix',
        'forward_channel',
        'proxy_api_key',
        'api_base',
        'auth_base',
        'client_id',
        'default_model',
        'originator',
        'user_agent',
        'request_timeout',
        'read_timeout',
        'connect_timeout',
        'header_timeout',
        'token_refresh_ahead',
        'auto_recover_hours',
        'max_account_retries',
        'log_enabled',
        'proxy_enabled',
        'proxy_health_check_enabled',
        'proxy_fail_threshold',
        'proxy_check_timeout',
        'proxy_check_target',
        'debug_enabled',
        'heartbeat_interval',
        'first_byte_heartbeat_interval',
        'first_byte_timeout',
        'long_task_threshold',
    ];

    protected SettingService $settingService;

    public function __construct()
    {
        $this->settingService = app(SettingService::class);
    }

    /**
     * 配置管理页
     */
    public function index()
    {
        $settings = $this->settingService->getAllWithMeta();
        $proxyPrefix = config('apps.cmspro.codexproxy.proxy_prefix', 'v1');

        // 本地服务应用（cmspro.localservice）状态：控制「转发通道」开关可用性与 Go 接入地址展示
        $localserviceInstalled = $this->isLocalserviceAvailable();
        $localserviceRunning = false;
        $goRelayUrl = null;
        if ($localserviceInstalled) {
            $manager = app(\App\Apps\CmsproLocalservice\Services\ServiceManager::class);
            $localserviceRunning = $manager->isRunning();
            // Go 通道仅暴露 Responses 端点（Codex 上游只有 Responses API，Go 侧仅原样转发）
            $goRelayUrl = $manager->relayBaseUrl() . '/open/llm/codex/' . $proxyPrefix . '/responses';
        }

        return view('cmspro.codexproxy::Admin.setting', compact(
            'settings', 'proxyPrefix', 'localserviceInstalled', 'localserviceRunning', 'goRelayUrl'
        ));
    }

    /**
     * 检查本地服务应用（cmspro.localservice）是否可用（Go 通道依赖）
     *
     * 先查类可加载，再查应用安装状态（与 Cline 同口径）。
     */
    protected function isLocalserviceAvailable(): bool
    {
        if (!class_exists(\App\Apps\CmsproLocalservice\Services\ServiceManager::class)) {
            return false;
        }

        return AppModel::where('app_id', 'cmspro.localservice')
            ->installed()
            ->exists();
    }

    /**
     * 保存配置
     */
    public function save(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'settings'             => 'required|array',
            'settings.*.code'      => 'required|string|max:150',
            'settings.*.value'     => 'nullable|string',
        ]);

        // 第一段：开启 Go 通道前校验本地服务应用可用，避免切换后透传端点不存在
        foreach ($validated['settings'] as $item) {
            if ($item['code'] === 'forward_channel'
                && in_array($item['value'] ?? '', ['1', 'go'], true)
                && !$this->isLocalserviceAvailable()) {
                return response()->json([
                    'code'    => 1,
                    'message' => '本地服务应用（cmspro.localservice）未安装或未启用，无法开启 Go 通道；请在「应用」中安装并启用后再操作',
                ], 400);
            }
        }

        foreach ($validated['settings'] as $item) {
            $code = $item['code'];

            // 白名单校验：拒绝未知配置键，防止写入任意 code（S8 规范）
            if (!in_array($code, self::ALLOWED_KEYS, true)) {
                return response()->json([
                    'code'    => 1,
                    'message' => "配置键 {$code} 不在允许列表中",
                ], 400);
            }

            $value = $item['value'] ?? '';

            // forward_channel 由 switch 开关提交（'1'/'0'），归一化为通道值 go/php
            if ($code === 'forward_channel') {
                $value = in_array($value, ['1', 'go'], true) ? 'go' : 'php';
            }

            $this->settingService->set($code, $value);

            // 同步更新运行时 config
            config(['apps.cmspro.codexproxy.' . $code => $value]);
        }

        return response()->json(['code' => 0, 'message' => '配置已保存']);
    }
}