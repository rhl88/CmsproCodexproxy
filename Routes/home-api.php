<?php

use Illuminate\Support\Facades\Route;

// 对外 OpenAI 兼容 API（第三方客户端直接调用，无 web 中间件，走自有鉴权）
// 完整路径 = 固定前缀 api/codex + 版本号 proxy_prefix（默认 v1）
// 例：/api/codex/v1/chat/completions
$prefix = config('apps.cmspro.codexproxy.proxy_prefix', 'v1');

Route::prefix($prefix)->group(function () {
    Route::post('chat/completions', 'ProxyController@chatCompletions');
    Route::get('models', 'ProxyController@listModels');
    // 兼容根路径访问
    Route::get('/', 'ProxyController@listModels');
});

// 内部接口（仅供本机 CmsproLocalservice 的 Go AI 透传处理器调用）
// 完整路径 = api/codex/internal/*，不带版本前缀（Go 侧按 app 段映射固定调用此地址）
Route::post('internal/dispatch', 'InternalController@dispatch');
Route::post('internal/log-callback', 'InternalController@logCallback');
