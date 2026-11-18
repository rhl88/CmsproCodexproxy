<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('app_cmspro_codexproxy_accounts')) {
            return;
        }

        Schema::create('app_cmspro_codexproxy_accounts', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('主键ID');
            $table->string('name', 100)->comment('账号备注名');
            $table->string('email', 190)->default('')->comment('OpenAI 账号邮箱');
            $table->string('account_id', 100)->default('')->comment('ChatGPT 账号ID（chatgpt-account-id 请求头）');
            $table->text('access_token')->nullable()->comment('访问令牌（加密存储）');
            $table->text('refresh_token')->nullable()->comment('刷新令牌（加密存储，上游会轮换）');
            $table->text('id_token')->nullable()->comment('ID Token（加密存储）');
            $table->dateTime('token_expires_at')->nullable()->comment('访问令牌过期时间');
            $table->string('plan_type', 50)->default('')->comment('订阅类型：plus/pro/team 等');
            $table->unsignedTinyInteger('status')->default(1)->comment('状态：1=启用 2=额度耗尽 3=认证失败 0=禁用');
            $table->dateTime('exhausted_at')->nullable()->comment('额度耗尽时间（用于自动恢复）');
            $table->dateTime('auth_time')->nullable()->comment('最近一次授权/续期时间');
            $table->dateTime('auth_failed_at')->nullable()->comment('认证失败时间');
            $table->string('last_error', 500)->default('')->comment('最后一次错误信息');
            $table->dateTime('last_used_at')->nullable()->comment('最后使用时间');
            $table->string('last_proxy_ip', 100)->default('')->comment('最后使用的代理出口');
            $table->unsignedInteger('call_count')->default(0)->comment('累计调用次数（轮询依据）');
            $table->unsignedTinyInteger('priority')->default(0)->comment('优先级：值越大越优先，默认0');
            $table->string('remark', 500)->default('')->comment('备注');
            $table->timestamp('create_time')->nullable()->useCurrent()->comment('创建时间');
            $table->timestamp('update_time')->nullable()->useCurrentOnUpdate()->comment('更新时间');

            $table->index('status', 'idx_status');
            $table->index('exhausted_at', 'idx_exhausted_at');
            $table->index('token_expires_at', 'idx_token_expires_at');
            $table->index('auth_failed_at', 'idx_auth_failed_at');
        });

        // 添加表注释（MySQL）
        $driver = Schema::getConnection()->getDriverName();
        if ($driver !== 'sqlite') {
            DB::statement("ALTER TABLE app_cmspro_codexproxy_accounts COMMENT 'Codex 账号表'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('app_cmspro_codexproxy_accounts');
    }
};