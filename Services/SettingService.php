<?php

namespace App\Apps\CmsproCodexproxy\Services;

use App\Apps\CmsproCodexproxy\Models\Setting;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

/**
 * 配置服务（基于 app_cmspro_codexproxy_settings 表）
 *
 * 敏感字段（账号令牌、proxy_api_key）自动加解密。
 */
class SettingService
{
    /**
     * 需要加密存储的配置项
     */
    protected const ENCRYPTED_CODES = ['proxy_api_key'];

    /**
     * 获取配置值（自动解密）
     */
    public function get(string $code, mixed $default = null): mixed
    {
        $setting = Setting::where('code', $code)->first();
        if (!$setting) {
            return $default;
        }

        $value = $setting->value;
        if (in_array($code, self::ENCRYPTED_CODES, true) && $value !== null && $value !== '') {
            try {
                $value = Crypt::decryptString($value);
            } catch (\Throwable $e) {
                Log::error('[Codexproxy] 配置解密失败', ['code' => $code, 'error' => $e->getMessage()]);
                return $default;
            }
        }

        return $value;
    }

    /**
     * 设置配置值（敏感字段自动加密）
     *
     * 注意：$description 为 null 时不覆盖已存在的 description，
     * 避免后台保存配置时把中文说明清空。
     */
    public function set(string $code, mixed $value, ?string $description = null): void
    {
        $isEncrypted = in_array($code, self::ENCRYPTED_CODES, true);
        $storeValue = $value;

        if ($isEncrypted && $value !== null && $value !== '') {
            try {
                $storeValue = Crypt::encryptString((string) $value);
            } catch (\Throwable $e) {
                Log::error('[Codexproxy] 配置加密失败', ['code' => $code, 'error' => $e->getMessage()]);
                return;
            }
        }

        $data = ['value' => $storeValue];
        // 仅当显式传入 description 时才更新，避免覆盖已有中文说明
        if ($description !== null) {
            $data['description'] = $description;
        }

        Setting::updateOrCreate(
            ['code' => $code],
            $data
        );
    }

    /**
     * 批量获取所有配置（自动解密，返回 code => value 映射）
     */
    public function getAll(): array
    {
        $settings = Setting::all();
        $result = [];

        foreach ($settings as $setting) {
            $value = $setting->value;
            if (in_array($setting->code, self::ENCRYPTED_CODES, true) && $value !== null && $value !== '') {
                try {
                    $value = Crypt::decryptString($value);
                } catch (\Throwable $e) {
                    Log::error('[Codexproxy] 配置解密失败', ['code' => $setting->code, 'error' => $e->getMessage()]);
                    continue;
                }
            }
            $result[$setting->code] = $value;
        }

        return $result;
    }

    /**
     * 各配置项的建议值（后台「配置键」旁展示，帮助用户合理设置）
     */
    protected const SUGGEST_VALUES = [
        'request_timeout'     => '180（长任务上限，过大易占用 worker）',
        'read_timeout'        => '60（上游空闲超时检测）',
        'connect_timeout'     => '10（跨境网络建议 10-20）',
        'header_timeout'      => '60（跨境代理握手较慢时可调大）',
        'heartbeat_interval'  => '10（0=禁用心跳）',
        'first_byte_timeout'  => '10（0=禁用）',
        'long_task_threshold' => '60（0=禁用预警）',
        'max_account_retries' => '3（不超过启用账号数）',
        'auto_recover_hours'  => '24（额度耗尽后自动恢复）',
        'client_id'           => '需与 Codex CLI 一致，变更会导致刷新失败',
        'proxy_fail_threshold'          => '3（连续失败 3 次自动禁用出口）',
        'proxy_check_timeout'           => '8（秒，跨境链路可放宽到 15）',
        'proxy_check_target'            => '留空则用上游 Responses 地址（推荐）',
        'first_byte_heartbeat_interval' => '3（必须小于首字节超时）',
    ];

    /**
     * 各配置项的补充说明（后台「配置键」旁展示，区别于建议值）
     */
    protected const NOTES = [
        'proxy_prefix'        => '对外 OpenAI 兼容端点的版本前缀，默认 v1，改动后客户端接入地址需同步修改',
        'forward_channel'     => 'PHP=本地进程直转（默认）；Go=本地服务 AI 透传扩展承接 SSE 流（需安装 cmspro.localservice，并在下方「Go 通道接入」复制新地址给客户端）',
        'api_base'            => 'Codex Responses 接口基础地址（ChatGPT 登录通道）',
        'auth_base'           => 'OAuth 令牌续期地址（auth.openai.com）',
        'proxy_api_key'       => '第三方客户端调用凭证，留空则不校验（不建议留空暴露公网）',
        'default_model'       => '客户端未指定模型时使用的模型标识',
        'originator'          => '上游 Originator 请求头，模拟 Codex CLI 降低风控概率',
        'user_agent'          => '上游 User-Agent，模拟 Codex CLI 官方客户端',
        'proxy_enabled'       => '关闭则直连本地 IP，不分配代理',
        'proxy_health_check_enabled' => '开启后代理连续失败达阈值自动禁用，巡检任务每 5 分钟复检并自动恢复已通链路',
        'proxy_fail_threshold' => '仅统计"链路类"失败（连接重置/隧道中断/零输出），上游慢导致的超时不计入',
        'heartbeat_interval'  => '向客户端发送保活 chunk（注释行 + 空 delta），仅注释行会被 SDK 丢弃',
        'first_byte_heartbeat_interval' => '收到首字节之前的心跳间隔，与心跳间隔取较小值；等于首字节超时时心跳发不出去',
        'max_account_retries' => '账号切换最大重试次数，已输出内容后不再切号',
        'debug_enabled'       => '记录上游 SSE 原始事件、usage、错误响应，仅排障时开启',
    ];

    /**
     * 获取所有配置（含元信息，用于后台展示）
     */
    public function getAllWithMeta(): array
    {
        return Setting::orderBy('id')->get()->map(function (Setting $setting) {
            $value = $setting->value;
            if (in_array($setting->code, self::ENCRYPTED_CODES, true) && $value !== null && $value !== '') {
                try {
                    $value = Crypt::decryptString($value);
                } catch (\Throwable $e) {
                    $value = '***解密失败***';
                }
            }
            return [
                'id'          => $setting->id,
                'code'        => $setting->code,
                'value'       => $value,
                'description' => $setting->description,
                'encrypted'   => in_array($setting->code, self::ENCRYPTED_CODES, true),
                'suggest'     => self::SUGGEST_VALUES[$setting->code] ?? null,
                'note'        => self::NOTES[$setting->code] ?? null,
            ];
        })->toArray();
    }
}