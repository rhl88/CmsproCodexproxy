<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('app_cmspro_codexproxy_models')) {
            return;
        }

        Schema::create('app_cmspro_codexproxy_models', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('主键ID');
            $table->string('model_id', 100)->comment('真实模型标识（上游 model 字段，如 gpt-5-codex）');
            $table->string('alias', 100)->default('')->comment('对外别名（客户端可用的 model 名，留空则以 model_id 对外）');
            $table->string('display_name', 100)->default('')->comment('展示名称');
            $table->string('capabilities', 255)->default('')->comment('能力标签：text,vision,tool 逗号分隔');
            $table->unsignedTinyInteger('status')->default(1)->comment('状态：1=启用 0=禁用');
            $table->unsignedInteger('sort')->default(0)->comment('排序：值越小越靠前');
            $table->timestamp('create_time')->nullable()->useCurrent()->comment('创建时间');
            $table->timestamp('update_time')->nullable()->useCurrentOnUpdate()->comment('更新时间');

            $table->unique('model_id', 'uk_model_id');
            $table->index(['status', 'sort'], 'idx_status_sort');
        });

        $driver = Schema::getConnection()->getDriverName();
        if ($driver !== 'sqlite') {
            DB::statement("ALTER TABLE app_cmspro_codexproxy_models COMMENT 'Codex 模型表'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('app_cmspro_codexproxy_models');
    }
};