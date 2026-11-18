<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 模型表新增「支持账号」字段
 *
 * 背景：上游 /models 清单按账号套餐裁剪（free 账号仅返回 3 个可见模型，
 * 付费账号才返回 6.1 Sol / 6 Astra / 6 Sol 等完整清单）。故模型可用性
 * 由「哪个账号支持」决定，需持久化「模型 → 支持该模型的账号 ID 列表」，
 * 用于：1) 后台展示每个模型由哪些账号支持；2) 选号时只挑选支持该模型的账号，
 * 避免请求打到不支持该模型的上游账号导致 400，实现多账号无感切换。
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->addColumn();
    }

    public function down(): void
    {
        if (!Schema::hasTable('app_cmspro_codexproxy_models')
            || !Schema::hasColumn('app_cmspro_codexproxy_models', 'supported_account_ids')) {
            return;
        }

        Schema::table('app_cmspro_codexproxy_models', function (Blueprint $table) {
            $table->dropColumn('supported_account_ids');
        });
    }

    /**
     * 新增 supported_account_ids 列（幂等，兼容已存在场景）
     *
     * 存 JSON 数组字符串（如 [1,3]）；未同步过支持关系的历史行保持 NULL，
     * 选号时对 NULL 不做限制，避免升级后模型短暂不可用。
     */
    protected function addColumn(): void
    {
        if (!Schema::hasTable('app_cmspro_codexproxy_models')
            || Schema::hasColumn('app_cmspro_codexproxy_models', 'supported_account_ids')) {
            return;
        }

        Schema::table('app_cmspro_codexproxy_models', function (Blueprint $table) {
            $table->text('supported_account_ids')->nullable()->after('capabilities')
                ->comment('支持该模型的账号ID列表（JSON 数组，如 [1,3]）');
        });
    }
};