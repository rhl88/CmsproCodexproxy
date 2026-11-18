<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 账号表新增「用量快照」字段
 *
 * 背景：ChatGPT 账号用量面板数据（wham/usage）按套餐下发不同结构——
 * free 按月、Plus/Pro 为 5 小时滚动 + 每周总额、Enterprise 按 Credit 计费。
 * 后台需要在账号列表按订阅类型展示当前用量（主/次级窗口、重置时刻、Credit 余额、
 * 可手动重置次数），故把上游用量归一化后整体存入快照字段，并记录拉取时间，
 * 避免每次打开列表都请求上游（仅点击「刷新用量」时实时拉取）。
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->addColumns();
    }

    public function down(): void
    {
        if (!Schema::hasTable('app_cmspro_codexproxy_accounts')) {
            return;
        }

        $this->dropColumnIfExists('usage_updated_at');
        $this->dropColumnIfExists('usage_snapshot');
    }

    /**
     * 新增用量快照列（幂等，兼容已存在场景）
     *
     * usage_snapshot 存归一化 JSON（plan_type / allowed / primary_window /
     * secondary_window / credits / reset_credits 等）；未拉取过的账号保持 NULL。
     */
    protected function addColumns(): void
    {
        if (!Schema::hasTable('app_cmspro_codexproxy_accounts')) {
            return;
        }

        $hasSnapshot = Schema::hasColumn('app_cmspro_codexproxy_accounts', 'usage_snapshot');
        $hasUpdatedAt = Schema::hasColumn('app_cmspro_codexproxy_accounts', 'usage_updated_at');
        if ($hasSnapshot && $hasUpdatedAt) {
            return;
        }

        Schema::table('app_cmspro_codexproxy_accounts', function (Blueprint $table) use ($hasSnapshot, $hasUpdatedAt) {
            if (!$hasSnapshot) {
                $table->text('usage_snapshot')->nullable()->after('call_count')
                    ->comment('账号用量快照（归一化 JSON，来自上游 wham/usage）');
            }
            if (!$hasUpdatedAt) {
                $table->dateTime('usage_updated_at')->nullable()->after('usage_snapshot')
                    ->comment('用量快照最后拉取时间');
            }
        });
    }

    /**
     * 删除指定列（存在时才删，避免重复执行报错）
     */
    protected function dropColumnIfExists(string $column): void
    {
        if (!Schema::hasColumn('app_cmspro_codexproxy_accounts', $column)) {
            return;
        }

        Schema::table('app_cmspro_codexproxy_accounts', function (Blueprint $table) use ($column) {
            $table->dropColumn($column);
        });
    }
};