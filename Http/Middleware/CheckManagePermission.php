<?php

namespace App\Apps\CmsproCodexproxy\Http\Middleware;

use App\Http\Responses\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 应用后台权限校验中间件（F50 / 开发文档第十五章）
 *
 * 框架 CheckPermission 仅对 api/admin/ 前缀路由生效，应用后台路由
 * （admin/cmspro/codexproxy/*）无法复用，故按同一机制自行实现：
 * - 超管放行；
 * - 配置管理（setting）要求 cmspro.codexproxy.setting；
 * - 其余后台功能要求 cmspro.codexproxy.manage；
 * - 权限码未注册到 admin_permissions 表时放行（与框架机制一致）。
 */
class CheckManagePermission
{
    /** 配置管理权限码 */
    private const CODE_SETTING = 'cmspro.codexproxy.setting';

    /** 通用管理权限码 */
    private const CODE_MANAGE = 'cmspro.codexproxy.manage';

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user('admin');

        if (! $user) {
            return response()->json(ApiResponse::error(40003, '登录已过期，请重新登录'), 401);
        }

        if ($user->isSuperAdmin()) {
            return $next($request);
        }

        $code = $this->requiredCode($request);

        // 权限码不存在于 admin_permissions 表则放行（与框架 CheckPermission 机制一致）
        if (! $this->permissionExists($code)) {
            return $next($request);
        }

        $permissions = cache()->remember(
            "user:{$user->id}:permissions",
            config('cmspro.cache.permission_ttl', 3600),
            fn () => $user->getAllPermissions()
        );

        if (! in_array($code, $permissions)) {
            return response()->json(ApiResponse::error(40101, '无访问权限'), 403);
        }

        return $next($request);
    }

    /**
     * 根据路由 URI 模板推导所需权限码
     */
    private function requiredCode(Request $request): string
    {
        $route = $request->route();
        $uri = $route ? $route->uri() : $request->path();

        return str_starts_with($uri, 'admin/cmspro/codexproxy/setting')
            ? self::CODE_SETTING
            : self::CODE_MANAGE;
    }

    /**
     * 检查权限码是否存在于 admin_permissions 表
     */
    private function permissionExists(string $code): bool
    {
        return cache()->remember(
            "permission:exists:{$code}",
            config('cmspro.cache.permission_ttl', 3600),
            fn () => DB::table('admin_permissions')->where('code', $code)->exists()
        );
    }
}
