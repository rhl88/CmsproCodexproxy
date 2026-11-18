<?php

namespace App\Apps\CmsproCodexproxy\Tests;

use App\Apps\CmsproCodexproxy\Models\Account;
use App\Apps\CmsproCodexproxy\ServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Codex 代理应用测试基类
 *
 * 说明：
 * - 测试库中不存在应用开关表（apps），框架不会自动注册应用 Provider，需在 setUp 中手动注册；
 * - 不直接执行应用迁移：迁移中部分普通索引名被多张表复用（如 idx_status），
 *   而 SQLite 的索引名是「库级唯一」，直接跑迁移会报 index already exists，
 *   故此处手写等价表结构（保留全部唯一约束，普通索引加表名前缀以规避冲突）；
 * - 不继承 RefreshDatabase：RefreshDatabase 只加载框架 database/migrations，
 *   且二次刷新不再执行，多测试类场景下会拿不到应用表，故建表放在 setUp 内完成。
 */
abstract class CodexproxyTestCase extends TestCase
{
    /** 应用全部业务表（清理顺序：先子表后主表） */
    protected const APP_TABLES = [
        'app_cmspro_codexproxy_logs',
        'app_cmspro_codexproxy_account_quota',
        'app_cmspro_codexproxy_proxy_ips',
        'app_cmspro_codexproxy_models',
        'app_cmspro_codexproxy_accounts',
        'app_cmspro_codexproxy_settings',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->createAppTables();
        // 必须在注册 ServiceProvider 之前清空数据，避免 ServiceProvider 读取脏 settings 覆盖 config
        $this->truncateAppData();
        $this->app->register(ServiceProvider::class);
    }

    /**
     * 创建应用业务表（幂等）
     */
    protected function createAppTables(): void
    {
        $this->createAccountsTable();
        $this->createSettingsTable();
        $this->createAccountQuotaTable();
        $this->createModelsTable();
        $this->createLogsTable();
        $this->createProxyIpsTable();
    }

    protected function createAccountsTable(): void
    {
        if (Schema::hasTable('app_cmspro_codexproxy_accounts')) {
            return;
        }
        Schema::create('app_cmspro_codexproxy_accounts', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('name', 100);
            $table->string('email', 190)->default('');
            $table->string('account_id', 100)->default('');
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->text('id_token')->nullable();
            $table->dateTime('token_expires_at')->nullable();
            $table->string('plan_type', 50)->default('');
            $table->unsignedTinyInteger('status')->default(1);
            $table->dateTime('exhausted_at')->nullable();
            $table->dateTime('auth_time')->nullable();
            $table->dateTime('auth_failed_at')->nullable();
            $table->string('last_error', 500)->default('');
            $table->dateTime('last_used_at')->nullable();
            $table->string('last_proxy_ip', 100)->default('');
            $table->unsignedInteger('call_count')->default(0);
            $table->text('usage_snapshot')->nullable();
            $table->dateTime('usage_updated_at')->nullable();
            $table->unsignedTinyInteger('priority')->default(0);
            $table->string('remark', 500)->default('');
            $table->timestamp('create_time')->nullable();
            $table->timestamp('update_time')->nullable();

            $table->index('status', 'idx_accounts_status');
            $table->index('exhausted_at', 'idx_accounts_exhausted_at');
            $table->index('token_expires_at', 'idx_accounts_token_expires_at');
            $table->index('auth_failed_at', 'idx_accounts_auth_failed_at');
        });
    }

    protected function createSettingsTable(): void
    {
        if (Schema::hasTable('app_cmspro_codexproxy_settings')) {
            return;
        }
        Schema::create('app_cmspro_codexproxy_settings', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('code', 150);
            $table->text('value')->nullable();
            $table->string('description', 255)->nullable();
            $table->timestamp('create_time')->nullable();
            $table->timestamp('update_time')->nullable();

            $table->unique('code', 'uk_code');
        });
    }

    protected function createAccountQuotaTable(): void
    {
        if (Schema::hasTable('app_cmspro_codexproxy_account_quota')) {
            return;
        }
        Schema::create('app_cmspro_codexproxy_account_quota', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('account_id');
            $table->string('model_id', 100);
            $table->dateTime('exhausted_at');
            $table->timestamp('create_time')->nullable();
            $table->timestamp('update_time')->nullable();

            $table->unique(['account_id', 'model_id'], 'uk_account_model');
            $table->index('exhausted_at', 'idx_quota_exhausted_at');
        });
    }

    protected function createModelsTable(): void
    {
        if (Schema::hasTable('app_cmspro_codexproxy_models')) {
            return;
        }
        Schema::create('app_cmspro_codexproxy_models', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('model_id', 100);
            $table->string('alias', 100)->default('');
            $table->string('display_name', 100)->default('');
            $table->string('capabilities', 255)->default('');
            $table->text('supported_account_ids')->nullable();
            $table->unsignedTinyInteger('status')->default(1);
            $table->unsignedInteger('sort')->default(0);
            $table->timestamp('create_time')->nullable();
            $table->timestamp('update_time')->nullable();

            $table->unique('model_id', 'uk_model_id');
            $table->index(['status', 'sort'], 'idx_models_status_sort');
        });
    }

    protected function createLogsTable(): void
    {
        if (Schema::hasTable('app_cmspro_codexproxy_logs')) {
            return;
        }
        Schema::create('app_cmspro_codexproxy_logs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('account_id')->default(0);
            $table->string('model_id', 100)->default('');
            $table->string('request_id', 100)->default('');
            $table->unsignedTinyInteger('stream')->default(1);
            $table->unsignedTinyInteger('status')->default(1);
            $table->string('error_kind', 50)->default('');
            $table->unsignedInteger('attempt')->default(1);
            $table->unsignedInteger('http_code')->default(0);
            $table->unsignedInteger('prompt_tokens')->default(0);
            $table->unsignedInteger('completion_tokens')->default(0);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->unsignedInteger('first_byte_ms')->default(0);
            $table->string('error_msg', 1000)->default('');
            $table->string('proxy_ip', 100)->default('');
            $table->string('client_ip', 64)->default('');
            $table->timestamp('create_time')->nullable();

            $table->index('account_id', 'idx_logs_account_id');
            $table->index('create_time', 'idx_logs_create_time');
            $table->index('status', 'idx_logs_status');
        });
    }

    protected function createProxyIpsTable(): void
    {
        if (Schema::hasTable('app_cmspro_codexproxy_proxy_ips')) {
            return;
        }
        Schema::create('app_cmspro_codexproxy_proxy_ips', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('name', 100);
            $table->string('proxy_url', 255);
            $table->unsignedTinyInteger('status')->default(1);
            $table->unsignedTinyInteger('health_status')->default(1);
            $table->unsignedInteger('fail_count')->default(0);
            $table->dateTime('last_check_at')->nullable();
            $table->string('last_error', 500)->default('');
            $table->string('remark', 500)->default('');
            $table->timestamp('create_time')->nullable();
            $table->timestamp('update_time')->nullable();

            $table->index('status', 'idx_proxy_ips_status');
            $table->index('health_status', 'idx_proxy_ips_health_status');
        });
    }

    /**
     * 清空应用业务数据（内存库进程内共享，需逐用例手动清理）
     */
    protected function truncateAppData(): void
    {
        foreach (self::APP_TABLES as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->delete();
            }
        }
    }

    /**
     * 创建一个可用账号（默认令牌有效期为 2 小时后）
     */
    protected function createActiveAccount(array $attributes = []): Account
    {
        $defaults = [
            'name'             => '测试账号',
            'email'            => 'tester@example.com',
            'account_id'       => 'acc_test_0001',
            'access_token'     => 'test-access-token',
            'refresh_token'    => 'test-refresh-token',
            'token_expires_at' => now()->addHours(2)->format('Y-m-d H:i:s'),
            'plan_type'        => 'plus',
            'status'           => Account::STATUS_ACTIVE,
            'call_count'       => 0,
            'priority'         => 0,
        ];

        return Account::create(array_merge($defaults, $attributes));
    }
}