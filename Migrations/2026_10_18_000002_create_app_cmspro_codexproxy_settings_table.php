<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('app_cmspro_codexproxy_settings')) {
            return;
        }

        Schema::create('app_cmspro_codexproxy_settings', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('主键ID');
            $table->string('code', 150)->comment('配置项标识');
            $table->text('value')->nullable()->comment('配置值');
            $table->string('description', 255)->nullable()->comment('配置描述');
            $table->timestamp('create_time')->nullable()->useCurrent()->comment('创建时间');
            $table->timestamp('update_time')->nullable()->useCurrentOnUpdate()->comment('更新时间');

            $table->unique('code', 'uk_code');
        });

        $driver = Schema::getConnection()->getDriverName();
        if ($driver !== 'sqlite') {
            DB::statement("ALTER TABLE app_cmspro_codexproxy_settings COMMENT 'Codex 代理配置表'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('app_cmspro_codexproxy_settings');
    }
};