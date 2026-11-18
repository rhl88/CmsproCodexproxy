<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('app_cmspro_codexproxy_proxy_ips')) {
            return;
        }

        Schema::create('app_cmspro_codexproxy_proxy_ips', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('主键ID');
            $table->string('name', 100)->comment('代理名称');
            $table->string('proxy_url', 255)->comment('代理地址（socks5:// 或 http://）');
            $table->unsignedTinyInteger('status')->default(1)->comment('状态：1=启用 0=禁用');
            $table->unsignedTinyInteger('health_status')->default(1)->comment('健康状态：1=正常 2=异常');
            $table->unsignedInteger('fail_count')->default(0)->comment('连续失败次数');
            $table->dateTime('last_check_at')->nullable()->comment('最后检查时间');
            $table->string('last_error', 500)->default('')->comment('最后错误信息');
            $table->string('remark', 500)->default('')->comment('备注');
            $table->timestamp('create_time')->nullable()->useCurrent()->comment('创建时间');
            $table->timestamp('update_time')->nullable()->useCurrentOnUpdate()->comment('更新时间');

            $table->index('status', 'idx_status');
            $table->index('health_status', 'idx_health_status');
        });

        $driver = Schema::getConnection()->getDriverName();
        if ($driver !== 'sqlite') {
            DB::statement("ALTER TABLE app_cmspro_codexproxy_proxy_ips COMMENT 'Codex 代理IP池表'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('app_cmspro_codexproxy_proxy_ips');
    }
};