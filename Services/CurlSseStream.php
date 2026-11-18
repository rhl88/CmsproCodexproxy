<?php

namespace App\Apps\CmsproCodexproxy\Services;

use Psr\Http\Message\StreamInterface;

/**
 * 基于 cURL 的流式响应流（支持 socks 代理 + 真正的流式读取）
 *
 * 背景：Guzzle 默认 handler 栈在 stream=true 时切换到 StreamHandler，
 * 而 StreamHandler 不支持 socks 代理（导致 Connection refused）；
 * CurlMultiHandler 支持 socks 代理，但同步 post() 会缓冲整个 SSE 流，
 * 破坏流式实时转发。
 *
 * 本类直接使用 cURL 扩展 + curl_multi 事件循环：
 * - CURLOPT_WRITEFUNCTION 实时将响应数据写入内部缓冲区
 * - read()/eof() 内部驱动 curl_multi 事件循环，数据到达即返回
 * - 支持 http/https/socks4/socks5/socks5h 代理（含认证）
 * - 空闲超过 idleReturnSeconds 时 read() 返回空串，让上层触发心跳/超时检测
 */
class CurlSseStream implements StreamInterface
{
    /** @var resource|\CurlMultiHandle */
    protected $mh;

    /** @var resource|\CurlHandle */
    protected $ch;

    /** @var string 已接收的响应体数据 */
    protected string $buffer = '';

    /** @var bool cURL 传输是否已完成 */
    protected bool $done = false;

    /** @var string|null cURL 错误信息 */
    protected ?string $error = null;

    /**
     * @var bool 传输是否以失败告终
     *
     * 不能直接用 `error !== null` 判断：curl_multi 场景下 curl_error()
     * 常返回空字符串（总超时到期、代理隧道中断均如此），真正的错误码只存在于
     * curl_multi_info_read() 的 result 字段。因此单独维护一个布尔标志，
     * 由 extractTransferError() 在读取结果码后设置。
     */
    protected bool $failed = false;

    /** @var int|null 本次传输的 cURL 错误码（CURLE_OK=成功） */
    protected ?int $curlErrno = null;

    /** @var int HTTP 状态码 */
    protected int $statusCode = 0;

    /** @var bool 是否已关闭 */
    protected bool $closed = false;

    /** @var float 最近一次收到数据的时间 */
    protected float $lastDataAt;

    /** @var float 空闲返回阈值（秒）：超过该时长无数据则 read() 返回空串 */
    protected float $idleReturnSeconds;

    /**
     * @param resource|\CurlHandle $ch cURL 句柄
     * @param resource|\CurlMultiHandle $mh cURL 多句柄
     * @param float $idleReturnSeconds 空闲返回阈值（秒）
     */
    public function __construct($ch, $mh, float $idleReturnSeconds = 1.0)
    {
        $this->ch = $ch;
        $this->mh = $mh;
        $this->idleReturnSeconds = $idleReturnSeconds;
        $this->lastDataAt = microtime(true);
    }

    /**
     * 驱动 curl_multi 事件循环（处理到达的数据）
     */
    protected function pump(): void
    {
        if ($this->done || $this->closed) {
            return;
        }

        do {
            $mrc = curl_multi_exec($this->mh, $active);
        } while ($mrc === CURLM_CALL_MULTI_PERFORM);

        if ($active) {
            // 等待事件（最多 0.1s），让数据有时间到达
            curl_multi_select($this->mh, 0.1);
            do {
                $mrc = curl_multi_exec($this->mh, $active);
            } while ($mrc === CURLM_CALL_MULTI_PERFORM);
        }

        if (!$active) {
            $this->done = true;
            // 必须在 remove_handle / close 之前读取传输结果码，否则句柄已销毁
            $this->error = $this->extractTransferError();
            $this->failed = $this->error !== null;
            curl_multi_remove_handle($this->mh, $this->ch);
            curl_multi_close($this->mh);
            curl_close($this->ch);
        }
    }

    /**
     * 提取本次传输的真实错误描述（无错误返回 null）
     *
     * 为什么不能只用 curl_error()：
     * curl_multi 事件循环下，传输因总超时（CURLE_OPERATION_TIMEOUTED）
     * 或代理隧道中断而结束时，curl_error($ch) 返回的是空字符串，
     * 导致上层"有错误就抛异常"的判据全部失效，故障连接被当成正常结束，
     * 最终表现为"客户端收到结构完整但内容为空的回复"。
     * curl_multi 下唯一可靠的错误来源是完成消息队列里的 result 码。
     *
     * @return string|null 错误描述；传输成功返回 null
     */
    protected function extractTransferError(): ?string
    {
        $errno = null;
        while ($info = curl_multi_info_read($this->mh)) {
            if (($info['msg'] ?? null) === CURLMSG_DONE) {
                $errno = (int) $info['result'];
                break;
            }
        }
        // 兜底：完成队列已空时回退到句柄错误码
        if ($errno === null) {
            $errno = curl_errno($this->ch);
        }
        $this->curlErrno = $errno;

        if ($errno === CURLE_OK) {
            return null;
        }

        $message = curl_strerror($errno);
        // curl_error() 在超时/隧道中断时通常为空，仅在有内容时补充细节
        $detail = curl_error($this->ch);
        if ($detail !== '') {
            $message .= '（' . $detail . '）';
        }

        return 'cURL 错误 ' . $errno . '：' . $message;
    }

    /**
     * 传输是否以失败告终（含超时、连接重置、隧道中断）
     */
    public function hasFailed(): bool
    {
        return $this->failed;
    }

    /**
     * 本次传输的 cURL 错误码（CURLE_OK=成功，未完成时返回 null）
     */
    public function getCurlErrno(): ?int
    {
        return $this->curlErrno;
    }

    /**
     * 传输是否因总超时（CURLOPT_TIMEOUT）到期而结束
     *
     * 用于区分"上游慢导致本地截断"与"链路故障"，两者处理策略不同：
     * 超时截断是上游性能问题，不应把出口判为故障代理。
     */
    public function isTimeout(): bool
    {
        return $this->curlErrno === CURLE_OPERATION_TIMEOUTED;
    }

    /**
     * 获取 cURL 多句柄（供外部添加请求句柄）
     *
     * @return resource|\CurlMultiHandle
     */
    public function getMultiHandle()
    {
        return $this->mh;
    }

    /**
     * 驱动事件循环直到收到响应头（连接建立成功）或传输结束
     *
     * 用于"连接建立"阶段：等待 HTTP 响应头到达即返回，
     * 使上层能在流数据到达前发送初始 SSE chunk。
     *
     * @param float $timeout 等待超时（秒）
     * @throws \RuntimeException 超时仍未收到响应头
     */
    public function waitForHeaders(float $timeout = 30.0): void
    {
        $start = microtime(true);
        while (!$this->done && $this->statusCode === 0) {
            $this->pump();
            if ($this->statusCode !== 0 || $this->done) {
                break;
            }
            if (microtime(true) - $start > $timeout) {
                $this->close();
                throw new \RuntimeException('等待响应头超时（' . (int) $timeout . 's）');
            }
            usleep(10000);
        }
    }

    /**
     * WRITEFUNCTION 回调：写入缓冲区
     *
     * cURL 回调签名：function($ch, $data)，第一个参数为 cURL 句柄。
     * 注意：方法名不能为 write()（与 StreamInterface::write 冲突），
     * 故命名为 onWrite。
     */
    public function onWrite($ch, string $data): int
    {
        $this->buffer .= $data;
        $this->lastDataAt = microtime(true);
        return strlen($data);
    }

    /**
     * HEADERFUNCTION 回调：解析响应头（提取 HTTP 状态码）
     *
     * cURL 回调签名：function($ch, $header)，第一个参数为 cURL 句柄。
     */
    public function onHeader($ch, string $header): int
    {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $header, $m)) {
            $this->statusCode = (int) $m[1];
        }
        return strlen($header);
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function isDone(): bool
    {
        return $this->done;
    }

    // ---- StreamInterface 实现 ----

    public function __toString(): string
    {
        return $this->getContents();
    }

    public function close(): void
    {
        if (!$this->closed) {
            $this->closed = true;
            if (!$this->done) {
                curl_multi_remove_handle($this->mh, $this->ch);
                curl_multi_close($this->mh);
                curl_close($this->ch);
            }
        }
    }

    public function detach()
    {
        return null;
    }

    public function getSize(): ?int
    {
        return null;
    }

    public function tell(): int
    {
        return strlen($this->buffer);
    }

    public function eof(): bool
    {
        $this->pump();
        // 先让缓冲区排空，再抛错：避免已到达的数据被错误丢弃
        if ($this->done && $this->buffer === '' && $this->failed) {
            throw new \RuntimeException('cURL 传输错误：' . ($this->error ?: '未知传输错误'));
        }
        return $this->done && $this->buffer === '';
    }

    /**
     * 传输已失败且缓冲区已空时立即抛出（供上层在空读时感知故障）
     *
     * 存在的意义：read() 在传输结束后只返回空串，上层若先命中"读超时 break"
     * 就会把故障当成正常结束，进而把零输出/截断的调用记为成功。
     *
     * @throws \RuntimeException 传输失败时
     */
    public function throwIfFailed(): void
    {
        if ($this->failed && $this->buffer === '') {
            throw new \RuntimeException('cURL 传输错误：' . ($this->error ?: '未知传输错误'));
        }
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function seek($offset, $whence = SEEK_SET): void
    {
        throw new \RuntimeException('CurlSseStream 不支持 seek 操作');
    }

    public function rewind(): void
    {
        throw new \RuntimeException('CurlSseStream 不支持 rewind 操作');
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write($string): int
    {
        throw new \RuntimeException('CurlSseStream 不支持写入操作');
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function read($length): string
    {
        $waitStart = microtime(true);
        while ($this->buffer === '' && !$this->done) {
            $this->pump();
            if ($this->buffer !== '') {
                break;
            }
            if ($this->done) {
                break;
            }
            // 超过 idleReturnSeconds 无数据：返回空串，让上层触发心跳/超时检测
            if (microtime(true) - $waitStart > $this->idleReturnSeconds) {
                return '';
            }
            usleep(10000);
        }

        if ($this->buffer === '') {
            return '';
        }

        $data = substr($this->buffer, 0, $length);
        $this->buffer = substr($this->buffer, $length);
        return $data;
    }

    public function getContents(): string
    {
        $contents = '';
        while (!$this->eof()) {
            $chunk = $this->read(8192);
            if ($chunk === '') {
                break;
            }
            $contents .= $chunk;
        }
        return $contents;
    }

    public function getMetadata($key = null)
    {
        return $key === null ? [] : null;
    }
}