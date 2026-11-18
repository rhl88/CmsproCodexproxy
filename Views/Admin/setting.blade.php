<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Codex 代理配置管理</title>
    <link rel="stylesheet" href="{{ asset('CmsProUi/component/pear/css/pear.css') }}">
    <link rel="stylesheet" href="{{ asset('CmsProUi/font-awesome/4.7.0/css/font-awesome.min.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/admin.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/variables.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/reset.css') }}">
    <style>
        html, body {
            height: 100%;
            margin: 0;
            padding: 0;
            overflow: hidden;
        }
        *, *::before, *::after {
            box-sizing: border-box;
        }
        .layui-form {
            height: 100%;
        }
        .layui-input-block {
            margin-left: 290px;
        }
        /* 内容区：总高度减去底部按钮栏高度，内容超出时自身滚动 */
        .layui-form > .layui-row {
            height: calc(100vh - 52px);
            overflow-y: auto;
            padding: 15px;
            margin: 0;
        }
        /* 底部按钮栏：固定 52px 高度，始终贴底不参与滚动 */
        .bottom {
            height: 52px;
            background: #fff;
            border-top: 1px solid #e6e6e6;
            text-align: right;
        }
        .bottom .button-container {
            display: inline-block;
            line-height: 52px;
            padding-right: 15px;
        }
        .bottom .button-container button {
            margin-left: 10px;
        }
        /* 表单标签单行显示，防止长标签换行 */
        .layui-form-label { white-space: nowrap; }
        .page-title {
            font-size: 16px;
            font-weight: 600;
            margin-bottom: 15px;
            color: #333;
            padding-bottom: 10px;
            border-bottom: 1px solid #f0f0f0;
        }
        .page-title i { margin-right: 8px; color: #1e9fff; }
        .config-card { margin-bottom: 15px; }
        .config-card .layui-card-header {
            font-weight: 600;
            background: #fafafa;
        }
        .hint-text {
            color: #999;
            font-size: 12px;
            margin-top: 5px;
            line-height: 1.4;
        }
        .code-text {
            font-family: Consolas, monospace;
            color: #1e9fff;
            font-size: 12px;
            margin-left: 8px;
            background: #f0f8ff;
            padding: 1px 6px;
            border-radius: 2px;
        }
        /* 建议值提示样式 */
        .suggest-text {
            color: #16b777;
            font-size: 12px;
            margin-left: 8px;
            background: #f0fff4;
            padding: 1px 6px;
            border-radius: 2px;
        }
        /* 注意事项中的代码块样式 */
        .code-block {
            font-family: Consolas, monospace;
            font-size: 12px;
            color: #333;
            background: #f6f8fa;
            border: 1px solid #e1e4e8;
            border-radius: 4px;
            padding: 10px 12px;
            margin: 8px 0;
            overflow-x: auto;
            line-height: 1.6;
            white-space: pre;
        }
        /* 注意事项折叠面板内容样式 */
        .layui-colla-content p {
            margin: 6px 0;
            line-height: 1.7;
            color: #555;
        }
        .layui-colla-content ol {
            margin: 6px 0 6px 20px;
            line-height: 1.8;
            color: #555;
        }
        .layui-colla-content code {
            font-family: Consolas, monospace;
            color: #c7254e;
            background: #f9f2f4;
            padding: 1px 4px;
            border-radius: 2px;
        }
        /* 论坛链接样式 */
        .forum-link {
            margin-top: 15px;
            padding: 10px 14px;
            background: #f0f8ff;
            border: 1px solid #d6e9f8;
            border-radius: 4px;
            color: #555;
            font-size: 13px;
            line-height: 1.6;
        }
        .forum-link a {
            color: #1e9fff;
            text-decoration: none;
        }
        .forum-link a:hover {
            text-decoration: underline;
        }
        .forum-link i {
            color: #1e9fff;
            margin-right: 4px;
        }
    </style>
</head>
<body>
<form class="layui-form" lay-filter="settingForm">
    <div class="layui-row">
        <div class="layui-col-md12">
            <div class="page-title"><i class="fa fa-cog"></i> 配置管理</div>

            {{-- Tab 切换：配置管理 / 注意事项 --}}
            <div class="layui-tab layui-tab-brief" lay-filter="settingTab">
                <ul class="layui-tab-title">
                    <li class="layui-this">配置管理</li>
                    <li>注意事项</li>
                </ul>
                <div class="layui-tab-content">
                    {{-- Tab 1：配置管理 --}}
                    <div class="layui-tab-item layui-show">
                        <div class="layui-card config-card">
                            <div class="layui-card-header"><i class="fa fa-sliders"></i> 配置项</div>
                            <div class="layui-card-body">
                                @foreach($settings as $setting)
                                @php
                                    $isEncrypted = !empty($setting['encrypted']);
                                    $isBool = !$isEncrypted && \Illuminate\Support\Str::endsWith($setting['code'], ['_enabled', '_active', '_status']);
                                    $value = $setting['value'] ?? '';
                                    // 「转发通道」开关：本地服务应用未安装时禁用（Go 通道依赖），值归一化 go/php
                                    $isForwardChannel = $setting['code'] === 'forward_channel';
                                    $forwardLocked = $isForwardChannel && !($localserviceInstalled ?? false);
                                @endphp
                                <div class="layui-form-item">
                                    <label class="layui-form-label">{{ $setting['description'] ?? $setting['code'] }}</label>
                                    <div class="layui-input-block">
                                        @if($isForwardChannel)
                                        <input type="checkbox" name="{{ $setting['code'] }}" data-code="{{ $setting['code'] }}" value="1" lay-skin="switch" lay-text="Go|PHP" lay-filter="boolSwitch" {{ $value === 'go' ? 'checked' : '' }} @if($forwardLocked) disabled @endif>
                                        @elseif($isEncrypted)
                                        <input type="text" name="{{ $setting['code'] }}" data-code="{{ $setting['code'] }}" value="{{ $setting['value'] ?? '' }}" placeholder="请输入{{ $setting['description'] ?? $setting['code'] }}" autocomplete="off" class="layui-input">
                                        @elseif($isBool)
                                        <input type="checkbox" name="{{ $setting['code'] }}" data-code="{{ $setting['code'] }}" value="1" lay-skin="switch" lay-text="开启|关闭" lay-filter="boolSwitch" {{ ($value === '1' || $value === 1 || $value === true) ? 'checked' : '' }}>
                                        @else
                                        <input type="text" name="{{ $setting['code'] }}" data-code="{{ $setting['code'] }}" value="{{ $setting['value'] ?? '' }}" placeholder="请输入{{ $setting['description'] ?? $setting['code'] }}" autocomplete="off" class="layui-input">
                                        @endif
                                        <div class="hint-text">
                                            配置键：<span class="code-text">{{ $setting['code'] }}</span>
                                            @if(!empty($setting['note']))
                                            <span class="code-text" style="background:#fff5e6;color:#e68a00;">{{ $setting['note'] }}</span>
                                            @endif
                                            @if(!empty($setting['suggest']))
                                            <span class="suggest-text">建议值：{{ $setting['suggest'] }}</span>
                                            @endif
                                        </div>
                                        @if($forwardLocked)
                                        <div class="hint-text" style="color:#ff5722;">本地服务应用（cmspro.localservice）未安装或未启用，无法开启 Go 通道；请先在「应用」中安装并启用后再操作。</div>
                                        @endif
                                    </div>
                                </div>
                                @endforeach
                            </div>
                        </div>

                        <div class="layui-card config-card">
                            <div class="layui-card-header"><i class="fa fa-info-circle"></i> 代理端点信息</div>
                            <div class="layui-card-body">
                                <div class="layui-form-item">
                                    <label class="layui-form-label">路由前缀</label>
                                    <div class="layui-input-block">
                                        <input type="text" class="layui-input" value="{{ $proxyPrefix ?? 'v1' }}" readonly style="background:#f2f2f2;">
                                        <div class="hint-text">Chat Completions: /api/codex/{{ $proxyPrefix ?? 'v1' }}/chat/completions &nbsp;&nbsp; Models: /api/codex/{{ $proxyPrefix ?? 'v1' }}/models</div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="layui-card config-card">
                            <div class="layui-card-header"><i class="fa fa-exchange"></i> Go 通道接入（本地服务 AI 透传扩展）</div>
                            <div class="layui-card-body">
                                @if(!($localserviceInstalled ?? false))
                                <div class="hint-text" style="margin-top:0;margin-bottom:8px;">
                                    Go 通道依赖「本地服务」应用（cmspro.localservice），当前未安装。请先前往应用市场安装并启用，再在上方开启「转发通道」开关。
                                </div>
                                <a href="{{ route('admin.app.market') }}" target="_blank" class="layui-btn layui-btn-normal layui-btn-sm">
                                    <i class="fa fa-cloud-download"></i> 前往应用市场安装
                                </a>
                                @else
                                <div class="hint-text" style="margin-top:0;margin-bottom:8px;">
                                    服务运行状态：
                                    @if($localserviceRunning ?? false)
                                    <span style="color:#16b777;font-weight:600;">在线</span>
                                    @else
                                    <span style="color:#ff5722;font-weight:600;">离线</span>（请到「本地服务」应用内启动服务）
                                    @endif
                                    &nbsp;|&nbsp; SSE 流由 Go 服务承接（goroutine 不占 php-cgi worker），鉴权密钥与 PHP 通道相同
                                </div>
                                <div class="layui-form-item">
                                    <label class="layui-form-label">Go 接入地址</label>
                                    <div class="layui-input-block">
                                        <div style="display:flex;">
                                            <input type="text" id="go-relay-url" class="layui-input" readonly value="{{ $goRelayUrl }}" style="background:#f2f2f2;">
                                            <button type="button" id="copyGoUrlBtn" class="layui-btn layui-btn-normal layui-btn-sm" style="margin-left:8px;white-space:nowrap;flex-shrink:0;">
                                                <i class="fa fa-clipboard"></i> 一键复制
                                            </button>
                                        </div>
                                        <div class="hint-text">
                                            Codex 上游只有 Responses API，Go 侧仅原样转发不做协议转换，故 Go 通道仅暴露 <b>Responses</b> 端点：
                                            将 Codex CLI 等原生 Responses 客户端的地址替换为该端点即可走 Go 通道；Models 端点：{{ str_replace('/responses', '/models', $goRelayUrl) }}
                                            <br>Chat Completions 第三方客户端不支持 Go 通道，请继续使用 PHP 通道（保留 Responses↔Chat 转换）。
                                        </div>
                                    </div>
                                </div>
                                @endif
                            </div>
                        </div>
                    </div>

                    {{-- Tab 2：注意事项 --}}
                    <div class="layui-tab-item">
                        <div class="layui-card config-card">
                            <div class="layui-card-header"><i class="fa fa-exclamation-triangle"></i> 常见问题与注意事项</div>
                            <div class="layui-card-body">
                                <div class="layui-collapse" lay-accordion>
                                    <div class="layui-colla-item">
                                        <h2 class="layui-colla-title">1. 长任务报错「error decoding response body」</h2>
                                        <div class="layui-colla-content">
                                            <p><b>现象：</b>短对话正常，长任务（创建文档、工具调用）中途停止，客户端报 <code>Stream error: SSE stream error: Transport error: error decoding response body (origin: downstream)</code>。</p>
                                            <p><b>根因：</b>PHP-FPM 的 <code>request_terminate_timeout</code> 默认 100 秒，长任务超过该时间被强制终止（SIGTERM），Nginx 读到连接重置。</p>
                                            <p><b>解决：</b>将 PHP-FPM 配置 <code>request_terminate_timeout</code> 改为 <code>0</code>（不限制），并重启 PHP-FPM。</p>
                                            <pre class="code-block"># /www/server/php/83/etc/php-fpm.conf
request_terminate_timeout = 0
# 重启
/etc/init.d/php-fpm-83 restart</pre>
                                            <p class="hint-text">注意：代码里的 <code>set_time_limit(0)</code> 只影响 PHP 的 <code>max_execution_time</code>，管不到 PHP-FPM 的 <code>request_terminate_timeout</code>。</p>
                                        </div>
                                    </div>
                                    <div class="layui-colla-item">
                                        <h2 class="layui-colla-title">2. 客户端报「error decoding response body」但 curl 正常</h2>
                                        <div class="layui-colla-content">
                                            <p><b>现象：</b>curl 能收到完整 SSE 流，但第三方客户端报解码失败。</p>
                                            <p><b>根因：</b>上游 Codex 返回的是 Responses 协议事件，需由代理层转换为标准 OpenAI Chat Completions chunk；若转换不完整，客户端严格按规范解析会失败。</p>
                                            <p><b>解决：</b>代理层已将上游 Responses 事件统一转换为标准 <code>chat.completion.chunk</code>，仅保留标准字段。若仍出现，请确认已部署最新代码并清理缓存。</p>
                                        </div>
                                    </div>
                                    <div class="layui-colla-item">
                                        <h2 class="layui-colla-title">3. 测试接口报「The GET method is not supported」</h2>
                                        <div class="layui-colla-content">
                                            <p><b>现象：</b>用 GET 访问 <code>/api/codex/v1/chat/completions</code> 报 404 / MethodNotAllowed。</p>
                                            <p><b>原因：</b><code>chat/completions</code> 只支持 POST。</p>
                                            <p><b>解决：</b>用 POST 测试：</p>
                                            <pre class="code-block">curl -N -X POST -H "Authorization: Bearer &lt;proxy_api_key&gt;" \
  -H "Content-Type: application/json" \
  -d '{"model":"gpt-5.6-luna","messages":[{"role":"user","content":"你好"}],"stream":true}' \
  http://www.cmspro.cn/api/codex/v1/chat/completions</pre>
                                        </div>
                                    </div>
                                    <div class="layui-colla-item">
                                        <h2 class="layui-colla-title">4. Nginx 需关闭 gzip 与 FastCGI 缓冲</h2>
                                        <div class="layui-colla-content">
                                            <p><b>原因：</b>SSE 流式响应若被 gzip 压缩或 FastCGI 缓冲，客户端会收到不完整/压缩数据导致解码失败。</p>
                                            <p><b>解决：</b>在 Nginx 为代理端点关闭 gzip 与缓冲：</p>
                                            <pre class="code-block">location ~ ^/api/codex/ {
    gzip off;
    fastcgi_buffering off;
    fastcgi_cache off;
    add_header X-Accel-Buffering no;
    fastcgi_read_timeout 120s;
    fastcgi_send_timeout 120s;
    fastcgi_connect_timeout 15s;
    fastcgi_pass unix:/tmp/php-cgi-83.sock;
    fastcgi_index index.php;
    include fastcgi.conf;
    fastcgi_param SCRIPT_FILENAME $document_root/index.php;
}</pre>
                                            <p class="hint-text">注意：用了 <code>fastcgi_pass</code> 就必须用 <code>fastcgi_buffering off</code>，<code>proxy_buffering off</code> 对 fastcgi 无效。</p>
                                        </div>
                                    </div>
                                    <div class="layui-colla-item">
                                        <h2 class="layui-colla-title">5. 排查 SSE 流式问题的分层方法</h2>
                                        <div class="layui-colla-content">
                                            <ol>
                                                <li>先 curl POST 测试，确认请求是否到达应用层（返回业务 JSON 而非 HTML 错误页）。</li>
                                                <li>检查响应是否为标准 OpenAI 格式（chunk 结构是否为 <code>chat.completion.chunk</code>）。</li>
                                                <li>检查 Nginx 错误日志：<code>recv() failed ... while reading upstream</code> 说明 PHP-FPM 进程被杀。</li>
                                                <li>检查 PHP-FPM 日志：<code>execution timed out ... terminating</code> 确认是 <code>request_terminate_timeout</code>。</li>
                                            </ol>
                                        </div>
                                    </div>
                                    <div class="layui-colla-item">
                                        <h2 class="layui-colla-title">6. 频繁报「SSE 流读取中断：Unable to read from stream」</h2>
                                        <div class="layui-colla-content">
                                            <p><b>现象：</b>调用日志中大量 <code>failed</code> 记录，错误信息为 <code>SSE 流读取中断：Unable to read from stream</code>，耗时普遍在 120~300 秒。</p>
                                            <p><b>根因：</b>该错误来自 Guzzle 底层 <code>fread()</code> 失败，即上游 Codex 服务器主动断开 TCP 连接（RESET）。<b>与本地 <code>request_timeout</code> 无关</b>——本地超时到期会报 <code>cURL error 28</code>，而非此错误。常见诱因：</p>
                                            <ol>
                                                <li><b>上游订阅通道限流或长任务限制：</b>Codex 订阅账号在高峰或长任务下可能被服务端主动断连，属上游行为，本地无法消除，只能重试或切换账号。</li>
                                                <li><b>PHP-FPM <code>request_terminate_timeout</code>：</b>若被设为有限值（如 100/300 秒），长任务超时进程被 SIGTERM 杀掉，cURL 句柄随进程销毁导致 <code>fread</code> 失败。应设为 <code>0</code>（见注意事项 1）。</li>
                                                <li><b>Nginx <code>fastcgi_read_timeout</code>：</b>等待 PHP 输出的超时（默认 300s），若 PHP 长时间无输出会被 Nginx 断开。心跳机制（<code>heartbeat_interval</code>）可重置该计时器。</li>
                                            </ol>
                                            <p><b>排查建议：</b></p>
                                            <ol>
                                                <li>先看错误耗时：若集中在 120~180s，多为 PHP-FPM <code>request_terminate_timeout</code> 或上游硬限制；若接近 300s，多为 Nginx <code>fastcgi_read_timeout</code>。</li>
                                                <li>检查 PHP-FPM 日志确认是否 <code>execution timed out</code>；检查 Nginx 错误日志确认是否 <code>recv() failed</code>。</li>
                                                <li>确认 <code>request_timeout</code> 保持 180 即可，<b>不要盲目调大</b>——它只决定本地总超时，无法消除上游断连，反而会让 PHP-FPM worker 被慢速流占用更久。</li>
                                            </ol>
                                        </div>
                                    </div>
                                </div>
                                {{-- 论坛常见问题链接 --}}
                                <div class="forum-link">
                                    <i class="fa fa-comments"></i> 更多常见问题请查看论坛帖子：
                                    <a href="https://bbs.cmspro.cn/t/68" target="_blank" rel="noopener">https://bbs.cmspro.cn/t/68</a>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    {{-- 固定底部按钮栏 --}}
    <div class="bottom">
        <div class="button-container">
            <button type="submit" class="layui-btn layui-btn-normal layui-btn-sm" lay-submit lay-filter="save">
                <i class="layui-icon layui-icon-ok"></i> 保存配置
            </button>
        </div>
    </div>
</form>

<script src="{{ asset('CmsProUi/component/layui/layui.js') }}"></script>
<script src="{{ asset('CmsProUi/component/pear/pear.js') }}"></script>
<script>
layui.use(['form', 'layer', 'jquery', 'element'], function () {
    var form = layui.form, layer = layui.layer, $ = layui.jquery, element = layui.element;

    $.ajaxSetup({
        headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
        statusCode: {
            401: function () {
                layer.msg('登录已过期，请重新登录', { icon: 2, time: 1500 }, function () {
                    window.location.href = '/admin/login?redirect=' + encodeURIComponent(window.location.pathname + window.location.search);
                });
            }
        }
    });

    form.render();
    // 渲染 Tab 与折叠面板
    element.render('tab');
    element.render('collapse');

    // 一键复制 Go 透传端点地址（按钮仅在本地服务已安装时渲染）
    $('#copyGoUrlBtn').on('click', function () {
        var url = $('#go-relay-url').val();
        if (!url) return;
        var textarea = document.createElement('textarea');
        textarea.value = url;
        document.body.appendChild(textarea);
        textarea.select();
        document.execCommand('copy');
        document.body.removeChild(textarea);
        layer.msg('已复制到剪贴板', { icon: 1, time: 1500 });
    });

    // 提交保存
    form.on('submit(save)', function (data) {
        var settings = [];
        // 收集所有带 data-code 的表单元素
        $('[data-code]').each(function () {
            var el = $(this);
            var code = el.attr('data-code');
            var type = el.attr('type');
            var value;
            if (type === 'checkbox') {
                // switch 开关：选中为 1，未选中为 0
                value = el.is(':checked') ? '1' : '0';
            } else {
                value = el.val();
            }
            settings.push({ code: code, value: value });
        });

        var loadIndex = layer.load(1, { shade: [0.1, '#000'] });
        $.ajax({
            url: '/admin/cmspro/codexproxy/setting',
            type: 'POST',
            dataType: 'json',
            contentType: 'application/json',
            data: JSON.stringify({ settings: settings }),
            success: function (res) {
                layer.close(loadIndex);
                if (res.code === 0) {
                    layer.msg('配置已保存', { icon: 1, time: 1500 });
                } else {
                    layer.msg(res.message || '保存失败', { icon: 2, time: 1500 });
                }
            },
            error: function () {
                layer.close(loadIndex);
                layer.msg('请求失败', { icon: 2, time: 1500 });
            }
        });
        return false;
    });
});
</script>
</body>
</html>