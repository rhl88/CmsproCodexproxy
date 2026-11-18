<?php

namespace App\Apps\CmsproCodexproxy\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * 强制 JSON 响应中间件（F61 / 常见问题第1章）
 *
 * 将请求 Accept 头强制设为 application/json，保证：
 * - validate() 校验失败恒返回 422 JSON，禁止 302 重定向；
 * - 未登录访问恒返回 401 JSON 而非跳转登录页。
 */
class ForceJsonResponse
{
    public function handle(Request $request, Closure $next)
    {
        $request->headers->set('Accept', 'application/json');

        return $next($request);
    }
}
