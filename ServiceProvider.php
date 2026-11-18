<?php

namespace App\Apps\CmsproCodexproxy;

use App\Apps\CmsproCodexproxy\Http\Middleware\CheckManagePermission;
use App\Apps\CmsproCodexproxy\Http\Middleware\ForceJsonResponse;
use App\Services\HookManager;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider as BaseServiceProvider;

class ServiceProvider extends BaseServiceProvider
{
    public function register(): void
    {
        // 先加载配置文件作为默认值（数据库配置在 boot 阶段覆盖）
        $this->mergeConfigFrom(
            base_path('app/Apps/CmsproCodexproxy/Config/codexproxy.php'),
            'apps.cmspro.codexproxy'
        );

        // 注册 Artisan 命令（供调度器执行或手动执行）
        $this->commands([
            \App\Apps\CmsproCodexproxy\Console\Commands\CodexproxyKeepalive::class,
            \App\Apps\CmsproCodexproxy\Console\Commands\CodexproxyProxyCheck::class,
        ]);
    }

    public function boot(): void
    {
        // 从数据库覆盖配置（优先级高于 .env）
        $this->overrideConfigFromDatabase();

        $this->registerRoutes();
        $this->loadViews();
        $this->registerHooks();
        $this->registerSchedule();
    }

    /**
     * 从数据库 settings 表覆盖运行时配置
     *
     * 数据库不可用或应用未安装时静默回退到配置文件默认值。
     */
    protected function overrideConfigFromDatabase(): void
    {
        try {
            // 仅当表存在时才读取，避免安装前报错
            if (!Schema::hasTable('app_cmspro_codexproxy_settings')) {
                return;
            }

            $settingService = new Services\SettingService();
            $dbSettings = $settingService->getAll();

            foreach ($dbSettings as $code => $value) {
                if ($value !== null && $value !== '') {
                    config(['apps.cmspro.codexproxy.' . $code => $value]);
                }
            }
        } catch (\Throwable $e) {
            // 数据库不可用时静默回退到配置文件
        }
    }

    protected function registerRoutes(): void
    {
        // 注册应用级中间件别名（F61 强制 JSON / F50 后端权限校验）
        $router = $this->app->make(Router::class);
        $router->aliasMiddleware('codexproxy.force_json', ForceJsonResponse::class);
        $router->aliasMiddleware('codexproxy.permission', CheckManagePermission::class);

        // 后台管理路由：
        // - codexproxy.force_json 必须先于权限校验执行，保证未登录/校验失败均返回 JSON 而非 302；
        // - 登录校验合并到 codexproxy.permission 内完成（未登录 401 JSON）。
        //   注意不可使用框架 auth:admin：Router 会按内置 middleware priority 把
        //   AuthenticatesRequests 重排到自定义中间件之前，导致未登录时 302 抢先于 force_json。
        Route::prefix('admin/cmspro/codexproxy')
            ->namespace('App\Apps\CmsproCodexproxy\Controllers\Admin')
            ->middleware(['web', 'codexproxy.force_json', 'codexproxy.permission'])
            ->group(base_path('app/Apps/CmsproCodexproxy/Routes/admin.php'));

        // 对外 OpenAI 兼容 API 路由（无 web 中间件，走自有鉴权）
        // 固定应用命名空间前缀 api/codex，避免与系统其他路由冲突；
        // 内部 proxy_prefix 仅作为版本号（默认 v1），可后台配置
        Route::prefix('api/codex')
            ->namespace('App\Apps\CmsproCodexproxy\Controllers\Proxy')
            ->group(base_path('app/Apps/CmsproCodexproxy/Routes/home-api.php'));
    }

    protected function loadViews(): void
    {
        $this->loadViewsFrom(
            base_path('app/Apps/CmsproCodexproxy/Views'),
            'cmspro.codexproxy'
        );
    }

    protected function registerHooks(): void
    {
        $manifest = json_decode(
            file_get_contents(base_path('app/Apps/CmsproCodexproxy/manifest.json')),
            true
        );

        if (isset($manifest['hooks'])) {
            $hooksClass = "App\\Apps\\CmsproCodexproxy\\{$manifest['hooks']}";
            if (class_exists($hooksClass)) {
                $instance = new $hooksClass;
                $instance->register(app(HookManager::class));
            }
        }
    }

    /**
     * 注册定时任务
     *
     * 目的：防止 refreshToken 因长期闲置失效。Codex 客户端采用惰性刷新，
     * 长期无人调用的账号永远不会触发刷新，故每 6 小时主动保活一次。
     *
     * 保活逻辑已抽为 Artisan 命令 codexproxy:keepalive，此处通过 Scheduler
     * 调度该命令；同时该命令也可被外部调度系统手动执行。
     */
    protected function registerSchedule(): void
    {
        $this->app->booted(function () {
            try {
                $schedule = $this->app->make(Schedule::class);

                $schedule->command('codexproxy:keepalive')
                    ->everySixHours()
                    ->name('codexproxy:keepalive')
                    ->withoutOverlapping(60);

                // 代理出口巡检：代理节点会静默断链（隧道能建、到上游 TLS 失败），
                // 若不巡检，故障出口会持续被调用，表现为"对话无输出却记为成功"。
                $schedule->command('codexproxy:proxy-check')
                    ->everyFiveMinutes()
                    ->name('codexproxy:proxy-check')
                    ->withoutOverlapping(120);
            } catch (\Throwable $e) {
                // 应用未安装或数据库不可用时静默处理
            }
        });
    }
}