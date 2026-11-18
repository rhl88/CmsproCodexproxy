<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('app_cmspro_codexproxy_logs')) {
            return;
        }

        Schema::create('app_cmspro_codexproxy_logs', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('主键ID');
            $table->unsignedBigInteger('account_id')->default(0)->comment('使用的账号ID');
            $table->string('model_id', 100)->default('')->comment('请求模型');
            $table->string('request_id', 100)->default('')->comment('请求追踪ID');
            $table->unsignedTinyInteger('stream')->default(1)->comment('是否流式：0=否 1=是');
            $table->unsignedTinyInteger('status')->default(1)->comment('结果：1=成功 0=失败');
            $table->string('error_kind', 50)->default('')->comment('错误类型：auth/quota/network/upstream/empty');
            $table->unsignedInteger('attempt')->default(1)->comment('实际尝试账号次数');
            $table->unsignedInteger('http_code')->default(0)->comment('上游HTTP状态码');
            $table->unsignedInteger('prompt_tokens')->default(0)->comment('输入token数');
            $table->unsignedInteger('completion_tokens')->default(0)->comment('输出token数');
            $table->unsignedInteger('duration_ms')->default(0)->comment('总耗时（毫秒）');
            $table->unsignedInteger('first_byte_ms')->default(0)->comment('首字节耗时（毫秒）');
            $table->string('error_msg', 1000)->default('')->comment('错误信息');
            $table->string('proxy_ip', 100)->default('')->comment('本次使用的代理出口');
            $table->string('client_ip', 64)->default('')->comment('客户端IP');
            $table->timestamp('create_time')->nullable()->useCurrent()->comment('创建时间');

            $table->index('account_id', 'idx_account_id');
            $table->index('create_time', 'idx_create_time');
            $table->index('status', 'idx_status');
        });

        $driver = Schema::getConnection()->getDriverName();
        if ($driver !== 'sqlite') {
            DB::statement("ALTER TABLE app_cmspro_codexproxy_logs COMMENT 'Codex 调用日志表'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('app_cmspro_codexproxy_logs');
    }
};