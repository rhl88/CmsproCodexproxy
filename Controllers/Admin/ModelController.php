<?php

namespace App\Apps\CmsproCodexproxy\Controllers\Admin;

use App\Apps\CmsproCodexproxy\Models\Account;
use App\Apps\CmsproCodexproxy\Models\CodexModel;
use App\Apps\CmsproCodexproxy\Services\ModelService;
use App\Apps\CmsproCodexproxy\Services\ProxyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Collection;

/**
 * 模型管理控制器
 *
 * 职责：模型列表查询、编辑、启用切换、上游模型同步、对话测试。
 *
 * 说明：Codex（ChatGPT 登录通道）提供 /models 清单接口，故「同步」为从上游拉取
 * 当前可用模型：清单内写入/更新，清单外的本地行自动禁用。
 */
class ModelController extends Controller
{
    protected ModelService $modelService;

    protected ProxyService $proxyService;

    /**
     * 允许的能力标识（text=文本 / vision=图片 / tool=工具）
     */
    protected const ALLOWED_CAPABILITIES = ['text', 'vision', 'tool'];

    public function __construct()
    {
        $this->modelService = app(ModelService::class);
        $this->proxyService = app(ProxyService::class);
    }

    /**
     * 模型列表页
     */
    public function index()
    {
        return view('cmspro.codexproxy::Admin.models.index');
    }

    /**
     * 编辑模型表单页
     */
    public function edit(int $id)
    {
        $model = CodexModel::findOrFail($id);
        return view('cmspro.codexproxy::Admin.models.form', compact('model'));
    }

    /**
     * 模型列表数据（AJAX）
     */
    public function list(Request $request): JsonResponse
    {
        $page = (int) $request->get('page', 1);
        $perPage = (int) min($request->get('per_page', 20), 100);
        $keyword = trim((string) $request->get('keyword', ''));

        $query = CodexModel::query();
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->where('model_id', 'like', "%{$keyword}%")
                  ->orWhere('alias', 'like', "%{$keyword}%")
                  ->orWhere('display_name', 'like', "%{$keyword}%");
            });
        }

        $total = $query->count();
        $items = $query->orderBy('sort', 'asc')
            ->orderBy('id', 'asc')
            ->forPage($page, $perPage)
            ->get()
            ->map(function (CodexModel $model) {
                // 图片能力取自 capabilities 串中的 vision，供列表「图片输入」列渲染
                $model->setAttribute('supports_vision', $model->hasCapability('vision'));
                return $model;
            });

        $this->attachSupportedAccounts($items);

        return response()->json([
            'items'      => $items,
            'pagination' => [
                'page'        => $page,
                'per_page'    => $perPage,
                'total'       => $total,
                'total_pages' => (int) ceil($total / $perPage),
            ],
        ]);
    }

    /**
     * 为模型行附加「支持账号」名称列表
     *
     * models 表仅存 supported_account_ids（JSON 数组），此处一次性查出账号名称，
     * 避免逐行查询造成 N+1。名字已删除的账号会被跳过，仅保留有效名称。
     *
     * @param Collection<int, CodexModel> $items
     */
    protected function attachSupportedAccounts(Collection $items): void
    {
        $accountIds = [];
        foreach ($items as $model) {
            foreach ((array) ($model->supported_account_ids ?? []) as $id) {
                $accountIds[(int) $id] = true;
            }
        }

        $names = $accountIds === []
            ? []
            : Account::whereIn('id', array_keys($accountIds))->pluck('name', 'id')->all();

        foreach ($items as $model) {
            $supported = [];
            foreach ((array) ($model->supported_account_ids ?? []) as $id) {
                if (isset($names[(int) $id])) {
                    $supported[] = $names[(int) $id];
                }
            }
            $model->setAttribute('supported_account_names', $supported);
        }
    }

    /**
     * 从上游同步可用模型清单
     */
    public function refresh(): JsonResponse
    {
        $result = $this->modelService->refreshModels();
        return response()->json($result, $result['success'] ? 200 : 400);
    }

    /**
     * 切换模型启用状态
     */
    public function toggle(int $id): JsonResponse
    {
        $success = $this->modelService->toggleActive($id);
        if (!$success) {
            return response()->json(['success' => false, 'message' => '模型不存在'], 404);
        }
        return response()->json(['success' => true, 'message' => '状态已切换']);
    }

    /**
     * 更新模型信息
     *
     * alias 为对外暴露的别名，需保证全局唯一，否则映射会冲突；
     * 留空则对外回退使用真实 model_id。
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $model = CodexModel::findOrFail($id);

        $validated = $request->validate([
            'alias'        => 'nullable|string|max:100',
            'display_name' => 'nullable|string|max:100',
            'capabilities' => 'nullable|string|max:100',
            'status'       => 'nullable|integer|in:0,1',
            'sort'         => 'nullable|integer|min:0',
        ]);

        $alias = trim((string) ($validated['alias'] ?? ''));
        if ($alias !== '') {
            // 校验别名唯一性（排除自身）
            $exists = CodexModel::where('alias', $alias)
                ->where('id', '!=', $id)
                ->exists();
            if ($exists) {
                return response()->json(['success' => false, 'message' => '别名已存在，请使用其他名称（别名不可重复）'], 422);
            }
        }

        $updateData = [
            'alias'        => $alias,
            'display_name' => trim((string) ($validated['display_name'] ?? '')),
            'capabilities' => $this->normalizeCapabilities((string) ($validated['capabilities'] ?? '')),
        ];
        if (isset($validated['status'])) {
            $updateData['status'] = (int) $validated['status'];
        }
        if (isset($validated['sort'])) {
            $updateData['sort'] = (int) $validated['sort'];
        }

        $model->update($updateData);

        return response()->json(['success' => true, 'message' => '模型已更新']);
    }

    /**
     * 规整能力串：仅保留受支持的标识，去重后以逗号拼接
     */
    protected function normalizeCapabilities(string $raw): string
    {
        $list = array_filter(array_map('trim', explode(',', $raw)), function ($cap) {
            return in_array($cap, self::ALLOWED_CAPABILITIES, true);
        });
        return implode(',', array_values(array_unique($list)));
    }

    /**
     * 模型对话测试页
     */
    public function test(int $id)
    {
        $model = CodexModel::findOrFail($id);
        return view('cmspro.codexproxy::Admin.models.test', compact('model'));
    }

    /**
     * 模型对话测试（后台管理员自测工具）
     *
     * 复用生产链路（选号、令牌刷新、代理出口、故障转移、调用日志全走真实流程）：
     * 将客户端提交的 messages 组装为标准 OpenAI Chat Completions 请求体，
     * 经编排层 ProxyService::bufferedChatCompletions 转发（内部完成 Responses 协议转换），
     * 返回标准 OpenAI 响应；失败时返回带 error 与 choices 的 JSON，不抛出未捕获异常。
     */
    public function testChat(Request $request, int $id): JsonResponse
    {
        $model = CodexModel::findOrFail($id);
        $messages = $request->input('messages');

        if (!is_array($messages) || $messages === []) {
            return response()->json($this->errorPayload('messages 参数不能为空', 'invalid_request_error', 400), 400);
        }

        // 按别名 / 真实 ID 解析，确认模型存在后再经编排层转发
        $resolved = $this->modelService->resolveModelWithCapability($model->public_name);
        if (!$resolved['found']) {
            return response()->json($this->errorPayload('模型不存在或未启用', 'invalid_request_error', 404), 404);
        }

        $payload = [
            'model'    => $resolved['model_id'],
            'messages' => $messages,
            'stream'   => false,
        ];
        // 采样参数按需透传
        foreach (['temperature', 'max_tokens', 'top_p'] as $key) {
            if ($request->filled($key)) {
                $payload[$key] = $request->input($key);
            }
        }

        try {
            $result = $this->proxyService->bufferedChatCompletions($payload, (string) $request->ip());
        } catch (\Throwable $e) {
            return response()->json($this->errorPayload('测试请求失败：' . $e->getMessage(), 'proxy_error', 502), 502);
        }

        if (isset($result['error'])) {
            $httpCode = (int) ($result['error']['code'] ?? 502);
            if ($httpCode < 400 || $httpCode > 599) {
                $httpCode = 502;
            }
            return response()->json($result, $httpCode);
        }

        return response()->json($result);
    }

    /**
     * 构造 OpenAI 兼容错误响应（含 choices 兜底，避免前端解析异常）
     */
    protected function errorPayload(string $message, string $type, int $code): array
    {
        return [
            'error' => [
                'message' => $message,
                'type'    => $type,
                'param'   => null,
                'code'    => $code,
            ],
            'choices' => [],
        ];
    }
}