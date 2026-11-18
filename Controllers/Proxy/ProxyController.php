<?php

namespace App\Apps\CmsproCodexproxy\Controllers\Proxy;

use App\Apps\CmsproCodexproxy\Services\ModelService;
use App\Apps\CmsproCodexproxy\Services\ProxyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * OpenAI 兼容 API 控制器（对外）
 *
 * 端点：
 * - POST /api/codex/{version}/chat/completions  聊天补全（流式/非流式）
 * - GET  /api/codex/{version}/models            模型列表
 *
 * 说明：第三方客户端按 OpenAI 协议调用，本控制器负责鉴权、参数校验、
 * 模型解析与图片能力拦截，真实编排交由 ProxyService 完成。
 */
class ProxyController extends Controller
{
    protected ProxyService $proxyService;

    protected ModelService $modelService;

    public function __construct()
    {
        $this->proxyService = app(ProxyService::class);
        $this->modelService = app(ModelService::class);
    }

    /**
     * 处理 Chat Completions 请求
     *
     * 返回类型为流式响应或 JSON 响应，故声明为 mixed。
     */
    public function chatCompletions(Request $request): mixed
    {
        // 1. API 密钥鉴权
        $authResult = $this->authenticate($request);
        if ($authResult !== null) {
            return $authResult;
        }

        // 2. 解析请求参数
        $json = $request->json()->all();
        $messages = $json['messages'] ?? [];

        if (empty($messages)) {
            return $this->errorResponse('messages 参数不能为空', 'invalid_request_error', 400);
        }

        // 3. 填充默认模型
        if (empty($json['model'])) {
            $json['model'] = config('apps.cmspro.codexproxy.default_model', 'gpt-5.6-luna');
        }

        // 4. 模型标识解析（别名 → 真实 model_id，并读取能力声明）
        $resolved = $this->modelService->resolveModelWithCapability($json['model']);
        $json['model'] = $resolved['model_id'];

        // 5. 图片输入能力校验：请求含图片但模型不支持时提前拦截，避免无效透传
        if ($this->hasImageContent($messages) && $resolved['supports_image'] !== 1) {
            $modelLabel = $resolved['found'] ? $json['model'] : ($json['model'] . '（未入库）');
            return $this->errorResponse(
                "模型 {$modelLabel} 不支持图片输入，请选择支持图片的模型或在该模型后台设置中开启图片能力",
                'invalid_request_error',
                400
            );
        }

        // 6. 流式 / 非流式分发
        $clientIp = (string) $request->ip();
        if (!empty($json['stream'])) {
            return $this->proxyService->streamChatCompletions($json, $clientIp);
        }

        $result = $this->proxyService->bufferedChatCompletions($json, $clientIp);
        if (isset($result['error'])) {
            return response()->json($result, $this->normalizeHttpCode($result['error']['code'] ?? 502));
        }

        return response()->json($result);
    }

    /**
     * 获取可用模型列表（OpenAI 兼容格式）
     */
    public function listModels(Request $request): JsonResponse
    {
        $authResult = $this->authenticate($request);
        if ($authResult !== null) {
            return $authResult;
        }

        return response()->json([
            'object' => 'list',
            'data'   => $this->modelService->getModelListForOpenAi(),
        ]);
    }

    /**
     * API 密钥鉴权
     *
     * 配置为空时不鉴权（仅限内网调试），生产环境必须在后台配置密钥。
     */
    protected function authenticate(Request $request): ?JsonResponse
    {
        $proxyApiKey = (string) config('apps.cmspro.codexproxy.proxy_api_key', '');
        if ($proxyApiKey === '') {
            return null;
        }

        $bearerToken = $request->bearerToken();
        if (!$bearerToken || !hash_equals($proxyApiKey, $bearerToken)) {
            return $this->errorResponse('无效的 API 密钥', 'authentication_error', 401);
        }

        return null;
    }

    /**
     * 检测 messages 数组中是否包含图片输入
     *
     * OpenAI 多模态格式：content 为数组且包含 type=image_url 的项。
     * 兼容 content 为字符串的纯文本请求（不含图片）。
     */
    protected function hasImageContent(array $messages): bool
    {
        foreach ($messages as $message) {
            $content = $message['content'] ?? null;
            if (!is_array($content)) {
                continue;
            }
            foreach ($content as $item) {
                if (is_array($item) && ($item['type'] ?? null) === 'image_url') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * 统一错误响应结构
     *
     * 必须附带 choices 兜底：部分 OpenAI 客户端强制读取该字段，
     * 缺失时会在解析阶段抛出异常而丢失错误信息。
     */
    protected function errorResponse(string $message, string $type, int $httpCode): JsonResponse
    {
        return response()->json([
            'error' => [
                'message' => $message,
                'type'    => $type,
                'param'   => null,
                'code'    => $httpCode,
            ],
            'choices' => [],
        ], $httpCode);
    }

    /**
     * 归一化 HTTP 状态码
     *
     * 编排层返回的 code 可能非合法状态码，兜底到 502 防止响应异常。
     */
    protected function normalizeHttpCode(mixed $code): int
    {
        $code = (int) $code;

        return ($code >= 400 && $code <= 599) ? $code : 502;
    }
}