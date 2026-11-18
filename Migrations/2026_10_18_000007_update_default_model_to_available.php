<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 修正历史默认模型
 *
 * 原默认模型 gpt-5-codex 不在 ChatGPT 账号通道支持集内（上游返回 400 not supported），
 * 导致账号测试与转发链路失败，此处将其覆盖为上游清单中的可用模型 gpt-5.6-luna。
 * 仅覆盖旧默认值，用户自行改动过的配置不受影响。
 */
return new class extends Migration
{
    /**
     * 旧默认模型标识
     */
    protected const OLD_MODEL = 'gpt-5-codex';

    /**
     * 新默认模型标识
     */
    protected const NEW_MODEL = 'gpt-5.6-luna';

    public function up(): void
    {
        $this->updateDefaultModel(self::OLD_MODEL, self::NEW_MODEL);
    }

    public function down(): void
    {
        $this->updateDefaultModel(self::NEW_MODEL, self::OLD_MODEL);
    }

    /**
     * 覆盖配置表中 default_model 的指定取值
     */
    protected function updateDefaultModel(string $from, string $to): void
    {
        if (!Schema::hasTable('app_cmspro_codexproxy_settings')) {
            return;
        }

        DB::table('app_cmspro_codexproxy_settings')
            ->where('code', 'default_model')
            ->where('value', $from)
            ->update([
                'value'       => $to,
                'update_time' => now()->format('Y-m-d H:i:s'),
            ]);
    }
};