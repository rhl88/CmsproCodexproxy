<?php

namespace App\Apps\CmsproCodexproxy;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Codex 代理转发应用安装器
 *
 * 负责建表（Migrations）、写入默认配置（settings 表）。
 * 安装与升级均执行相同的幂等逻辑：仅补齐缺失项，保留用户已设值。
 */
class Install
{
    public function install(): void
    {
        $this->runMigrations();
        $this->seedDefaultConfigs();
    }

    public function uninstall(): void
    {
        $this->rollbackMigrations();
        Cache::flush();
    }

    public function upgrade(string $fromVersion, string $toVersion): void
    {
        $this->runMigrations();
        $this->seedDefaultConfigs();
    }

    /**
     * 执行迁移文件
     *
     * CMSPRO 框架的 migrations 表不感知应用级迁移，故此处自行登记，
     * 保证重复安装/升级时不会重复建表。
     */
    protected function runMigrations(): void
    {
        $migrationsPath = __DIR__ . '/Migrations';
        $migrationFiles = glob($migrationsPath . '/*.php');

        foreach ($migrationFiles as $file) {
            $migrationName = pathinfo($file, PATHINFO_FILENAME);

            if (DB::table('migrations')->where('migration', $migrationName)->exists()) {
                continue;
            }

            $migration = require $file;
            if (method_exists($migration, 'up')) {
                try {
                    $migration->up();
                    DB::table('migrations')->insert([
                        'migration' => $migrationName,
                        'batch' => DB::table('migrations')->max('batch') + 1,
                    ]);
                } catch (\Throwable $e) {
                    Log::error('Codexproxy 应用迁移执行失败', [
                        'app' => 'cmspro.codexproxy',
                        'file' => basename($file),
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }
    }

    /**
     * 回滚迁移文件（倒序执行 down，并清理迁移登记）
     */
    protected function rollbackMigrations(): void
    {
        $migrationsPath = __DIR__ . '/Migrations';
        $migrationFiles = glob($migrationsPath . '/*.php');

        foreach (array_reverse($migrationFiles) as $file) {
            $migrationName = pathinfo($file, PATHINFO_FILENAME);

            if (!DB::table('migrations')->where('migration', $migrationName)->exists()) {
                continue;
            }

            $migration = require $file;
            if (method_exists($migration, 'down')) {
                try {
                    $migration->down();
                    DB::table('migrations')->where('migration', $migrationName)->delete();
                } catch (\Throwable $e) {
                    Log::error('Codexproxy 应用迁移回滚失败', [
                        'app' => 'cmspro.codexproxy',
                        'file' => basename($file),
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }
    }

    /**
     * 写入默认配置项（仅在不存在时创建，保留用户已设值）
     *
     * 敏感字段（proxy_api_key）必须通过 SettingService::set() 写入以确保加密存储，
     * 直接 DB::table()->insert() 会绕过加密导致读取时解密失败。
     */
    protected function seedDefaultConfigs(): void
    {
        if (!DB::getSchemaBuilder()->hasTable('app_cmspro_codexproxy_settings')) {
            return;
        }

        $config = fn (string $key, mixed $default = null) => config('apps.cmspro.codexproxy.' . $key, $default);

        $defaults = [
            'proxy_prefix'        => ['value' => $config('proxy_prefix', 'v1'), 'description' => 'API 版本号（固定前缀，无需修改）'],
            'forward_channel'     => ['value' => $config('forward_channel', 'php'), 'description' => '转发通道（php=PHP 进程直转；go=本地服务 AI 透传扩展）'],
            'proxy_api_key'       => ['value' => $config('proxy_api_key', ''), 'description' => '代理 API 密钥（留空则不鉴权）'],
            'api_base'            => ['value' => $config('api_base', 'https://chatgpt.com/backend-api/codex'), 'description' => 'Codex Responses 接口基础地址'],
            'auth_base'           => ['value' => $config('auth_base', 'https://auth.openai.com'), 'description' => 'OAuth 令牌续期地址'],
            'client_id'           => ['value' => $config('client_id', 'app_EMoamEEZ73f0CkXaXp7hrann'), 'description' => 'Codex CLI OAuth Client ID（变更会导致刷新失败）'],
            'default_model'       => ['value' => $config('default_model', 'gpt-5.6-luna'), 'description' => '默认模型（客户端未指定时使用）'],
            'originator'          => ['value' => $config('originator', 'codex_cli_rs'), 'description' => '上游 Originator 请求头'],
            'user_agent'          => ['value' => $config('user_agent', 'codex_cli_rs/0.44.0 (Windows 10.0.19045; x86_64)'), 'description' => '上游 User-Agent 请求头'],
            'request_timeout'     => ['value' => $config('request_timeout', 180), 'description' => '请求总超时（秒，覆盖连接+传输）'],
            'read_timeout'        => ['value' => $config('read_timeout', 60), 'description' => '单次读取超时（秒，同时作为 SSE 流空闲超时）'],
            'connect_timeout'     => ['value' => $config('connect_timeout', 10), 'description' => '连接超时（秒）'],
            'header_timeout'      => ['value' => $config('header_timeout', 60), 'description' => '响应头超时（秒）'],
            'token_refresh_ahead' => ['value' => $config('token_refresh_ahead', 300), 'description' => 'token 提前刷新阈值（秒）'],
            'auto_recover_hours'  => ['value' => $config('auto_recover_hours', 24), 'description' => '额度耗尽后自动恢复小时数'],
            'max_account_retries' => ['value' => $config('max_account_retries', 3), 'description' => '账号切换最大重试次数'],
            'log_enabled'         => ['value' => $config('log_enabled', true) ? '1' : '0', 'description' => '启用调用日志'],
            'proxy_enabled'       => ['value' => $config('proxy_enabled', false) ? '1' : '0', 'description' => '启用代理 IP 池调度'],
            'proxy_health_check_enabled' => ['value' => $config('proxy_health_check_enabled', true) ? '1' : '0', 'description' => '启用代理可用性自动检测'],
            'proxy_fail_threshold'       => ['value' => $config('proxy_fail_threshold', 3), 'description' => '代理连续失败阈值（次），达阈值自动禁用，0=不自动禁用'],
            'proxy_check_timeout'        => ['value' => $config('proxy_check_timeout', 8), 'description' => '代理健康检查超时（秒）'],
            'proxy_check_target'         => ['value' => $config('proxy_check_target', ''), 'description' => '代理健康检查目标 URL（留空则用 Responses 地址）'],
            'debug_enabled'              => ['value' => $config('debug_enabled', false) ? '1' : '0', 'description' => '启用调试日志'],
            'heartbeat_interval'         => ['value' => $config('heartbeat_interval', 10), 'description' => '活跃心跳间隔（秒），0=禁用心跳'],
            'first_byte_heartbeat_interval' => ['value' => $config('first_byte_heartbeat_interval', 3), 'description' => '首字节心跳间隔（秒），需小于首字节超时，0=跟随心跳间隔'],
            'first_byte_timeout'         => ['value' => $config('first_byte_timeout', 30), 'description' => '首字节超时（秒），0=禁用'],
            'long_task_threshold'        => ['value' => $config('long_task_threshold', 60), 'description' => '长流预警阈值（秒），0=禁用预警'],
        ];

        $settingService = new Services\SettingService();

        foreach ($defaults as $code => $item) {
            // 仅在不存在时创建，保留用户已设值
            if (DB::table('app_cmspro_codexproxy_settings')->where('code', $code)->exists()) {
                continue;
            }
            // 通过 SettingService 写入，自动处理敏感字段加密
            $settingService->set($code, $item['value'], $item['description']);
        }
    }
}