<?php

namespace App\Apps\CmsproCodexproxy\Services;

use App\Apps\CmsproCodexproxy\Models\Account;
use App\Apps\CmsproCodexproxy\Models\ProxyIp;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * 代理出口池调度服务
 *
 * 管理"出口"（代理 IP / 本地直连）的分配/释放/占用状态，实现"有多少出口就并发多少"。
 *
 * 核心语义（均匀随机分配）：
 * - 资源单位是"出口"（代理节点 / 本地直连），每个出口同时只允许 1 个账号占用，
 *   即 1 个并发会话槽；总并发上限 = 启用代理 IP 数 + 1（本地直连）。
 * - 账号绑定出口后【长期占用】直到账号额度耗尽/登录失效/禁用，才释放回池。
 * - 账号未绑定时，从所有【空闲】出口中随机分配一个，使账号均匀分布；
 *   本地直连也作为独立出口参与，不会闲置。
 * - 账号重新申请时优先复用其上次使用的出口（last_proxy_ip，若空闲）。
 * - 所有出口均被占用时返回 null（并发已满，429 语义）。
 *
 * 存储：Cache 运行态（redis），占用状态不落库。
 *
 * 与 CmsproClineproxy 的差异：本应用 ProxyIp 无 host/port/protocol 等字段，
 * 出口唯一标识采用 ProxyIp 的 id（字符串）；自动禁用标记采用 health_status=HEALTH_FAILED
 * （蓝本用 auto_disabled 字段）。出口 key 用 id 而非 proxy_url，是因为账号表
 * last_proxy_ip 字段长度仅 100，而 proxy_url 可达 255，用 id 可避免截断。
 */
class ProxyIpPoolService
{
    // Cache 键前缀
    protected const KEY_POOL = 'codexproxy:ip_pool:';
    protected const KEY_ACCOUNT = 'codexproxy:ip_account:';
    // 在途请求计数键前缀：记录每个已绑定账号当前正在执行的请求数，
    // 供复用分支按"在途最少"均匀分散并发，避免并发瞬间全部命中同一账号。
    protected const KEY_INFLIGHT = 'codexproxy:ip_inflight:';
    // 在途计数 TTL（秒）：正常情况下 +1/-1 配对，TTL 仅用于避免请求异常退出
    // 导致计数残留（崩溃后 10 分钟自动清零）。
    protected const INFLIGHT_TTL = 600;
    // 原子锁（防并发把同一出口分配给两个账号）
    protected const KEY_LOCK = 'codexproxy:ip_pool:lock';
    protected const LOCK_TTL = 10;
    // 绑定槽 TTL（秒）：闲置 60 分钟自动释放（对应上游会话槽滚动窗口）
    protected const SLOT_TTL = 3600;

    // 直连本地 IP 的特殊槽标识
    public const LOCAL_SLOT = '__local__';

    /**
     * 为账号分配一个空闲出口并长期绑定
     *
     * @param Account $account 账号
     * @return array|string|null 代理配置数组（走代理）| LOCAL_SLOT（本地直连） |
     *                           null（所有出口均被占用，429 语义）
     */
    public function allocate(Account $account): array|string|null
    {
        $lock = Cache::lock(self::KEY_LOCK, self::LOCK_TTL);
        try {
            $lock->block(5);
        } catch (\Throwable $e) {
            Log::warning('[Codexproxy] 获取出口池锁失败，降级无锁分配', ['error' => $e->getMessage()]);
            return $this->allocateUnlocked($account);
        }

        try {
            return $this->allocateUnlocked($account);
        } finally {
            $lock->release();
        }
    }

    /**
     * 按出口调度的一体化账号分配（原子）
     *
     * 语义（账号级长期绑定 + "没有出口的账号不参与"）：
     * - 分配时优先把【空闲出口】配给【未占用出口的账号】，把全部出口铺满；
     *   没有空闲出口时，在【已占用出口的账号】中按负载分摊复用；
     * - 无候选账号、或既无空闲出口也无已占用账号可复用时返回 null（并发已满）。
     *
     * 为什么一体化原子：选号与分配出口若分两步、用两把锁，并发请求会在选号阶段
     * 看到相同的占用状态，全部选中同一个未绑定账号，导致其他出口永远闲置。
     *
     * @param array $candidateAccountIds 候选启用账号 ID（已排除额度耗尽/故障转移账号）
     * @return array|null ['account_id'=>int, 'exit'=>array|string]；无法分配返回 null
     */
    public function allocateOrReuse(array $candidateAccountIds): ?array
    {
        if (empty($candidateAccountIds)) {
            return null;
        }

        $lock = Cache::lock(self::KEY_LOCK, self::LOCK_TTL);
        try {
            $lock->block(5);
        } catch (\Throwable $e) {
            Log::warning('[Codexproxy] 获取出口池锁失败，降级无锁分配', ['error' => $e->getMessage()]);
            return $this->allocateOrReuseUnlocked($candidateAccountIds);
        }

        try {
            return $this->allocateOrReuseUnlocked($candidateAccountIds);
        } finally {
            $lock->release();
        }
    }

    /**
     * 无锁一体化分配（锁内执行）
     *
     * @param array $candidateAccountIds 候选账号 ID
     * @return array|null 分配结果；无法分配返回 null
     */
    protected function allocateOrReuseUnlocked(array $candidateAccountIds): ?array
    {
        // 整理候选绑定状态：bound[account_id=>exitKey]；绑定失效代理的解除旧绑定归入未绑定
        $bound = [];
        $unboundIds = [];
        foreach ($candidateAccountIds as $id) {
            $id = (int) $id;
            $key = $this->getBoundProxyKey($id);
            if ($key === null) {
                $unboundIds[] = $id;
                continue;
            }
            if ($key === self::LOCAL_SLOT) {
                $bound[$id] = $key;
                continue;
            }
            if ($this->getEnabledProxyConfig($key) !== null) {
                $bound[$id] = $key;
                continue;
            }
            // 绑定的代理已被禁用/删除：解除旧绑定，归入未绑定重新分配
            $this->releaseById($id);
            $unboundIds[] = $id;
        }

        // 1) 有空闲出口且有未绑定账号 → 绑一个空闲出口（铺满全部出口）
        $freeExits = $this->freeExitKeys();
        if (!empty($freeExits) && !empty($unboundIds)) {
            $accountId = $this->pickAccountForBind($unboundIds);
            $account = Account::where('id', $accountId)->first();
            if ($account) {
                // 优先复用账号上次使用的出口（last_proxy_ip 持久化在 DB）
                $lastProxyIp = Account::where('id', $accountId)->value('last_proxy_ip');
                $exitKey = $this->pickFreeExitKey($freeExits, $lastProxyIp);
                $this->bind($account, $exitKey);
                $this->markInFlight($accountId, 1);
                return ['account_id' => $accountId, 'exit' => $this->resolveExit($exitKey)];
            }
        }

        // 2) 无空闲出口（全部被占用）→ 复用已绑定出口的账号（按在途最少分摊）
        if (!empty($bound)) {
            $accountId = $this->pickAccountToReuse(array_keys($bound));
            $this->markInFlight($accountId, 1);
            return ['account_id' => $accountId, 'exit' => $this->resolveExit($bound[$accountId])];
        }

        // 3) 无候选可用 → 并发已满/无出口可分配
        return null;
    }

    /**
     * 获取当前空闲的出口 key 集合（启用代理未占用 + 本地直连未占用）
     *
     * @return string[] 出口 key（ProxyIp id 或 LOCAL_SLOT）
     */
    protected function freeExitKeys(): array
    {
        $free = [];
        foreach (ProxyIp::where('status', ProxyIp::STATUS_ACTIVE)->orderBy('id')->get() as $ip) {
            $key = (string) $ip->id;
            if (!$this->isOccupied($key)) {
                $free[] = $key;
            }
        }
        // 本地直连作为独立出口参与分配，不会闲置
        if (!$this->isOccupied(self::LOCAL_SLOT)) {
            $free[] = self::LOCAL_SLOT;
        }
        return $free;
    }

    /**
     * 在候选出口中挑选一个出口 key（优先复用上次使用的出口，否则均匀随机）
     *
     * @param string[] $candidates 可用的空闲出口 key 集合
     * @param string|null $preferredKey 账号上次使用的出口 key
     * @return string 选中的出口 key
     */
    protected function pickFreeExitKey(array $candidates, ?string $preferredKey): string
    {
        // 上次使用的出口仍空闲 → 优先复用（保持串行稳定）
        if ($preferredKey !== null && $preferredKey !== '' && in_array($preferredKey, $candidates, true)) {
            return $preferredKey;
        }
        // 均匀随机：多个空闲出口时随机分散账号
        return $candidates[array_rand($candidates)];
    }

    /**
     * 从未绑定候选账号中挑选一个用于绑定新出口（铺满阶段）
     *
     * 按 priority DESC → call_count ASC → id ASC：手动指定优先的账号优先，
     * 同优先级下调用次数少的先占出口（均匀分布）。
     *
     * @param int[] $unboundIds 未绑定出口的候选账号 ID
     * @return int 选中的账号 ID
     */
    protected function pickAccountForBind(array $unboundIds): int
    {
        return $this->sortCandidates($unboundIds)[0];
    }

    /**
     * 从已绑定出口的账号中挑选一个用于复用（在途最少 + 均匀分散）
     *
     * 在途数相同时随机挑选——不能按 call_count 选，因为 call_count 只在请求
     * 完成后累加，并发瞬间多个请求看到的 call_count 相同，会全部选中同一账号。
     *
     * @param int[] $boundIds 已绑定出口的候选账号 ID
     * @return int 选中的账号 ID
     */
    protected function pickAccountToReuse(array $boundIds): int
    {
        $buckets = [];
        $min = PHP_INT_MAX;
        foreach (array_map('intval', $boundIds) as $id) {
            $n = $this->getInFlightCount($id);
            $buckets[$n][] = $id;
            $min = min($min, $n);
        }
        $lowest = $buckets[$min] ?? array_map('intval', $boundIds);
        return $lowest[array_rand($lowest)];
    }

    /**
     * 记录账号在途请求计数变化（分配时 +1，请求结束/失败时 -1）
     *
     * @param int $accountId 账号 ID
     * @param int $delta 变化量（+1 增加在途，-1 减少在途）
     */
    public function markInFlight(int $accountId, int $delta): void
    {
        $key = self::KEY_INFLIGHT . $accountId;
        // 尚无在途计数且为扣减 → 直接返回（避免产生残留键）
        if ($delta <= 0 && !Cache::has($key)) {
            return;
        }
        if (!Cache::has($key)) {
            Cache::put($key, 0, self::INFLIGHT_TTL);
        }
        if ($delta > 0) {
            Cache::increment($key, $delta);
        } else {
            Cache::decrement($key, abs($delta));
            // 兜底：计数不为负（并发异常时 miscalc 保护）
            if ((int) Cache::get($key, 0) < 0) {
                Cache::put($key, 0, self::INFLIGHT_TTL);
            }
        }
    }

    /**
     * 获取账号当前的（非负）在途请求数
     */
    public function getInFlightCount(int $accountId): int
    {
        $count = (int) Cache::get(self::KEY_INFLIGHT . $accountId, 0);
        return $count > 0 ? $count : 0;
    }

    /**
     * 按 priority DESC → call_count ASC → id ASC 排序候选账号 ID
     *
     * @param int[] $ids 候选账号 ID
     * @return int[] 排序后的账号 ID
     */
    protected function sortCandidates(array $ids): array
    {
        $rows = Account::whereIn('id', $ids)
            ->orderBy('priority', 'desc')
            ->orderBy('call_count', 'asc')
            ->orderBy('id', 'asc')
            ->pluck('id')
            ->all();

        $sorted = array_values(array_map('intval', $rows));
        // 兜底：数据库查询为空时回退原集合
        return $sorted !== [] ? $sorted : array_values(array_map('intval', $ids));
    }

    /**
     * 解析出口 key 为对外返回的 exit 值
     *
     * @param string $exitKey 出口 key（ProxyIp id 或 LOCAL_SLOT）
     * @return array|string LOCAL_SLOT=本地直连 或 代理配置数组
     */
    protected function resolveExit(string $exitKey): array|string
    {
        if ($exitKey === self::LOCAL_SLOT) {
            return self::LOCAL_SLOT;
        }
        return $this->getEnabledProxyConfig($exitKey) ?? self::LOCAL_SLOT;
    }

    /**
     * 占用直连本地 IP 槽（供需要显式控制本地槽的调用方使用）
     *
     * 注：均匀随机分配模式下，普通请求改由 allocate() 统一分配出口，
     * 无需再单独调用本方法。
     *
     * @return bool true=占用成功（可直连）；false=本地槽被其他账号占用（429）
     */
    public function acquireLocal(Account $account): bool
    {
        $lock = Cache::lock(self::KEY_LOCK, self::LOCK_TTL);
        try {
            $lock->block(5);
        } catch (\Throwable $e) {
            return false;
        }

        try {
            // 账号已绑定本地槽 → 复用（同一账号不重复计数）
            if ($this->getBoundProxyKey($account->id) === self::LOCAL_SLOT) {
                return true;
            }
            if ($this->isOccupied(self::LOCAL_SLOT)) {
                return false;
            }
            $this->bind($account, self::LOCAL_SLOT);
            return true;
        } finally {
            $lock->release();
        }
    }

    /**
     * 释放账号占用的出口（回池）
     */
    public function release(Account $account): void
    {
        $this->releaseById($account->id);
    }

    /**
     * 刷新账号占用槽的最后活动时间（活跃请求成功后调用，续期 TTL）
     */
    public function touch(Account $account): void
    {
        $key = $this->getBoundProxyKey($account->id);
        if ($key === null) {
            return;
        }
        $data = ['account_id' => $account->id, 'last_active_at' => time()];
        Cache::put(self::KEY_POOL . $key, $data, self::SLOT_TTL);
        Cache::put(self::KEY_ACCOUNT . $account->id, $key, self::SLOT_TTL);
    }

    /**
     * 判断出口/本地槽是否被占用
     */
    public function isOccupied(string $proxyKey): bool
    {
        return Cache::has(self::KEY_POOL . $proxyKey);
    }

    /**
     * 获取占用指定出口的账号 ID
     */
    public function getOccupiedAccount(string $proxyKey): ?int
    {
        $data = Cache::get(self::KEY_POOL . $proxyKey);
        return is_array($data) && isset($data['account_id']) ? (int) $data['account_id'] : null;
    }

    /**
     * 获取占用指定出口的原始数据（账号 ID + 最后活动时间）
     */
    public function getOccupiedData(string $proxyKey): ?array
    {
        $data = Cache::get(self::KEY_POOL . $proxyKey);
        return is_array($data) ? $data : null;
    }

    /**
     * 按代理 IP 释放其占用绑定（后台禁用/删除代理时调用）
     */
    public function releaseByProxy(ProxyIp $proxyIp): void
    {
        $accountId = $this->getOccupiedAccount((string) $proxyIp->id);
        if ($accountId === null) {
            return;
        }
        $this->releaseById($accountId);
    }

    /**
     * 按账号 ID 释放其占用的出口（回池）
     */
    public function releaseById(int $accountId): void
    {
        $key = $this->getBoundProxyKey($accountId);
        if ($key === null) {
            return;
        }
        Cache::forget(self::KEY_POOL . $key);
        Cache::forget(self::KEY_ACCOUNT . $accountId);
    }

    /**
     * 获取账号当前绑定的出口 key（ProxyIp id 或 __local__）
     */
    public function getBoundProxyKey(int $accountId): ?string
    {
        $key = Cache::get(self::KEY_ACCOUNT . $accountId);
        return $key ?: null;
    }

    /**
     * 获取当前占用出口的启用账号 ID 集合
     */
    public function getOccupiedAccountIds(): array
    {
        $ids = [];
        foreach (Account::where('status', Account::STATUS_ACTIVE)->pluck('id') as $id) {
            if ($this->getBoundProxyKey((int) $id) !== null) {
                $ids[] = (int) $id;
            }
        }
        return $ids;
    }

    /**
     * 后台出口池状态展示：每个代理 IP 的占用/空闲/归属账号
     */
    public function getPoolStatus(): array
    {
        $accounts = Account::pluck('name', 'id')->toArray();

        return ProxyIp::orderBy('id')->get()->map(function (ProxyIp $ip) use ($accounts) {
            $key = (string) $ip->id;
            $accountId = $this->getOccupiedAccount($key);
            $data = Cache::get(self::KEY_POOL . $key);

            return [
                'id'             => $ip->id,
                'name'           => $ip->name,
                'proxy_url'      => $ip->proxy_url,
                'status'         => (int) $ip->status,
                'health_status'  => (int) $ip->health_status,
                'remark'         => $ip->remark,
                'occupied'       => $accountId !== null,
                'account_id'     => $accountId,
                'account_name'   => $accountId !== null ? ($accounts[$accountId] ?? '账号#' . $accountId) : null,
                'last_active_at' => $data['last_active_at'] ?? null,
                'fail_count'     => (int) $ip->fail_count,
                'last_error'     => $ip->last_error,
                'last_check_at'  => $ip->last_check_at ? (string) $ip->last_check_at : null,
            ];
        })->toArray();
    }

    /**
     * 从订阅链接导入代理 IP 节点
     *
     * 支持常见订阅格式：
     * - 纯文本代理列表（http/https/socks4/socks5/socks5h）
     * - base64 编码的订阅内容（自动检测解码）
     * - 单行格式：host:port、user:pass@host:port、protocol://[user:pass@]host:port、
     *   host:port:user:pass
     *
     * 加密/不支持协议（ss/ssr/vmess/trojan/vless/tuic/hysteria 等）自动跳过；
     * 同一 proxy_url 已存在的节点自动去重。
     *
     * @param string $url 订阅链接
     * @return array 导入结果统计 ['total','imported','skipped','duplicated']
     * @throws \RuntimeException 拉取失败或内容为空/无可解析节点
     */
    public function importFromSubscription(string $url): array
    {
        $content = $this->fetchSubscription($url);
        $content = $this->decodeIfBase64($content);

        $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];
        $result = ['total' => 0, 'imported' => 0, 'skipped' => 0, 'duplicated' => 0];

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $result['total']++;

            $node = $this->parseProxyLine($line);
            if ($node === null) {
                $result['skipped']++;
                continue;
            }

            if ($this->upsertProxyNode($node)) {
                $result['imported']++;
            } else {
                $result['duplicated']++;
            }
        }

        if ($result['total'] === 0) {
            throw new \RuntimeException('订阅内容中未解析到任何代理节点');
        }

        // 全部行均未解析成功且无重复命中 → 订阅可能已失效
        if ($result['imported'] === 0 && $result['duplicated'] === 0) {
            throw new \RuntimeException('订阅链接无效或已失效：内容中未解析到任何代理节点，请检查订阅链接');
        }

        return $result;
    }

    /**
     * 拉取订阅链接内容
     *
     * @throws \RuntimeException 拉取失败或返回内容为空
     */
    protected function fetchSubscription(string $url): string
    {
        try {
            $client = new \GuzzleHttp\Client([
                'timeout'         => 20,
                'connect_timeout' => 10,
                'allow_redirects' => ['max' => 5],
                'headers'         => [
                    'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
                    'Accept'     => '*/*',
                ],
            ]);
            $response = $client->get($url);
        } catch (\Throwable $e) {
            throw new \RuntimeException('订阅链接拉取失败：' . $e->getMessage());
        }

        $body = (string) $response->getBody();
        if ($body === '') {
            throw new \RuntimeException('订阅链接返回内容为空');
        }

        return $body;
    }

    /**
     * 自动检测并解码 base64 订阅内容
     *
     * 判定策略：内容为纯 base64 字符集（且足够长）且解码后呈现代理节点特征
     * （含 "://"、多行文本或 host:port 格式）时才解码，避免误解析普通文本。
     */
    protected function decodeIfBase64(string $content): string
    {
        $trimmed = trim($content);
        if ($trimmed === '' || strlen($trimmed) < 16) {
            return $content;
        }

        // 非纯 base64 字符集（含 "://"、":"、换行等）→ 已是明文，直接返回
        if (!preg_match('/^[A-Za-z0-9+\/=]+$/', $trimmed)) {
            return $content;
        }

        $decoded = base64_decode($trimmed, true);
        if ($decoded === false || trim($decoded) === '') {
            return $content;
        }

        $decoded = trim($decoded);
        if (str_contains($decoded, '://') || str_contains($decoded, "\n")
            || preg_match('/^[^\s:]+:\d+$/', $decoded)) {
            return $decoded;
        }

        return $content;
    }

    /**
     * 解析单行代理节点为结构化数据
     *
     * 支持格式：
     * - protocol://[user:pass@]host:port（http/https/socks4/socks5/socks5h）
     * - user:pass@host:port（默认 http）
     * - host:port（默认 http）
     * - host:port:user:pass（默认 http）
     *
     * @return array|null ['proxy_url'=>string, 'name'=>string]；无法解析返回 null
     */
    protected function parseProxyLine(string $line): ?array
    {
        // 带协议前缀：protocol://[user:pass@]host:port
        if (preg_match('/^([a-zA-Z][a-zA-Z0-9+.-]*):\/\//', $line, $m)) {
            $scheme = strtolower($m[1]);
            if (!in_array($scheme, ['http', 'https', 'socks4', 'socks5', 'socks5h'], true)) {
                return null; // 加密或不支持的协议（ss/vmess/trojan 等）
            }
            return $this->parseUriAuth(substr($line, strlen($m[0])), $scheme);
        }

        // 无协议前缀 → 默认 http 代理
        $hostPort = $line;
        $username = null;
        $password = null;

        if (str_contains($line, '@')) {
            // user:pass@host:port（认证以 @ 分隔）
            [$auth, $hostPort] = explode('@', $line, 2);
            [$username, $password] = $this->splitAuth($auth);
        } elseif (preg_match('/^([^:@]+):(\d+):([^:]+):(.+)$/', $line, $m)) {
            // host:port:user:pass
            $hostPort = $m[1] . ':' . $m[2];
            $username = $m[3];
            $password = $m[4];
        }

        return $this->buildNode($hostPort, 'http', $username, $password);
    }

    /**
     * 解析 URI 中 "://" 之后的部分：["user:pass@"]host:port
     */
    protected function parseUriAuth(string $rest, string $protocol): ?array
    {
        $username = null;
        $password = null;
        if (str_contains($rest, '@')) {
            [$auth, $rest] = explode('@', $rest, 2);
            [$username, $password] = $this->splitAuth($auth);
        }
        return $this->buildNode($rest, $protocol, $username, $password);
    }

    /**
     * 拆分认证字符串 user:pass（无冒号则仅用户名）
     *
     * @return array{0:?string,1:?string} [username, password]
     */
    protected function splitAuth(string $auth): array
    {
        $auth = trim($auth);
        if ($auth === '') {
            return [null, null];
        }
        if (str_contains($auth, ':')) {
            [$u, $p] = explode(':', $auth, 2);
            return [$u ?: null, $p ?: null];
        }
        return [$auth, null];
    }

    /**
     * 校验并构建代理节点（拼接规范化 proxy_url）
     *
     * @return array|null ['proxy_url'=>string, 'name'=>string]；host/port 非法返回 null
     */
    protected function buildNode(string $hostPort, string $protocol, ?string $username, ?string $password): ?array
    {
        $hostPort = trim($hostPort);
        // 防御性处理：host:port 前仍可能携带认证前缀（如 user:pass@host:port）
        if (str_contains($hostPort, '@')) {
            [$auth, $hostPort] = explode('@', $hostPort, 2);
            [$u, $p] = $this->splitAuth($auth);
            $username = $username ?? $u;
            $password = $password ?? $p;
        }

        if (!preg_match('/^(.+):(\d+)$/', $hostPort, $m)) {
            return null;
        }
        $host = trim($m[1], '[]'); // 兼容 IPv6 带方括号写法
        $port = (int) $m[2];
        if ($host === '' || $port < 1 || $port > 65535) {
            return null;
        }

        $auth = '';
        if ($username !== null && $username !== '') {
            $auth = rawurlencode($username);
            if ($password !== null && $password !== '') {
                $auth .= ':' . rawurlencode($password);
            }
            $auth .= '@';
        }

        return [
            'proxy_url' => "{$protocol}://{$auth}{$host}:{$port}",
            'name'      => "{$host}:{$port}",
        ];
    }

    /**
     * 去重入库代理节点（同一 proxy_url 已存在则跳过，避免与占用键冲突）
     *
     * @return bool true=新增；false=已存在重复
     */
    protected function upsertProxyNode(array $node): bool
    {
        $exists = ProxyIp::where('proxy_url', $node['proxy_url'])->exists();
        if ($exists) {
            return false;
        }

        ProxyIp::create([
            'name'          => $node['name'],
            'proxy_url'     => $node['proxy_url'],
            'status'        => ProxyIp::STATUS_ACTIVE,
            'health_status' => ProxyIp::HEALTH_OK,
            'remark'        => '订阅导入',
        ]);

        return true;
    }

    /**
     * 无锁分配（锁内执行）
     *
     * 账号级长期绑定：
     * - 账号已绑定代理 → 直接复用该代理（若仍启用）；已绑定本地 → 恒复用；
     * - 账号未绑定 → 从所有空闲出口中随机分配一个并长期占用；
     * - 绑定的代理被禁用 → 解除旧绑定，重新分配空闲出口。
     *
     * @return array|string|null 代理配置数组 | LOCAL_SLOT | null（出口均被占用）
     */
    protected function allocateUnlocked(Account $account): array|string|null
    {
        $boundKey = $this->getBoundProxyKey($account->id);
        if ($boundKey !== null) {
            if ($boundKey === self::LOCAL_SLOT) {
                return self::LOCAL_SLOT;
            }
            $config = $this->getEnabledProxyConfig($boundKey);
            if ($config !== null) {
                return $config;
            }
            // 绑定的代理已被禁用/删除：解除旧绑定后重新分配
            $this->releaseById($account->id);
        }

        // 账号未绑定（或原绑定失效）：从所有空闲出口中随机分配一个并长期占用。
        // 优先复用账号上次使用的出口：last_proxy_ip 持久化在 DB 中，bind() 每次成功
        // 绑定代理都会写回，故必须从 DB 读取最新值（传入的 $account 对象可能陈旧）。
        $lastProxyIp = Account::where('id', $account->id)->value('last_proxy_ip');
        $exitKey = $this->pickRandomFreeExitKey($lastProxyIp);
        if ($exitKey === null) {
            return null; // 所有出口均被占用 → 429 语义
        }

        $this->bind($account, $exitKey);
        if ($exitKey === self::LOCAL_SLOT) {
            return self::LOCAL_SLOT;
        }

        return $this->getEnabledProxyConfig($exitKey);
    }

    /**
     * 在所有空闲出口（代理 IP + 本地直连）中随机选一个
     *
     * - 优先复用账号上次使用的出口（last_proxy_ip，若空闲且仍启用）；
     * - 否则在全部空闲出口（含本地直连）中随机挑选一个，实现账号均匀分布；
     * - 所有出口均被占用时返回 null。
     *
     * @param string|null $preferredKey 账号上次使用的出口 key
     * @return string|null 出口 key；无可用出口返回 null
     */
    protected function pickRandomFreeExitKey(?string $preferredKey): ?string
    {
        $candidates = [];
        foreach (ProxyIp::where('status', ProxyIp::STATUS_ACTIVE)->orderBy('id')->get() as $ip) {
            $key = (string) $ip->id;
            if (!$this->isOccupied($key)) {
                $candidates[] = $key;
            }
        }
        // 本地直连作为独立出口参与分配，不会闲置
        if (!$this->isOccupied(self::LOCAL_SLOT)) {
            $candidates[] = self::LOCAL_SLOT;
        }

        if (empty($candidates)) {
            return null;
        }

        // 上次使用的出口仍空闲 → 优先复用（保持串行稳定）
        if ($preferredKey !== null && $preferredKey !== '' && in_array($preferredKey, $candidates, true)) {
            return $preferredKey;
        }

        // 均匀随机：多个空闲出口时随机分散账号
        return $candidates[array_rand($candidates)];
    }

    /**
     * 绑定账号与出口，并记录账号 last_proxy_ip
     */
    protected function bind(Account $account, string $proxyKey): void
    {
        $data = ['account_id' => $account->id, 'last_active_at' => time()];
        Cache::put(self::KEY_POOL . $proxyKey, $data, self::SLOT_TTL);

        if ($proxyKey !== self::LOCAL_SLOT
            && (string) Account::where('id', $account->id)->value('last_proxy_ip') !== $proxyKey) {
            // 记录账号上次使用的出口，供恢复后优先分配
            Account::where('id', $account->id)->update(['last_proxy_ip' => $proxyKey]);
        }
        Cache::put(self::KEY_ACCOUNT . $account->id, $proxyKey, self::SLOT_TTL);
    }

    /**
     * 获取出口代理配置（仅启用状态）
     *
     * @param string $proxyKey 出口 key（ProxyIp id）
     * @return array|null ['id','proxy_url','name']；不存在/已禁用返回 null
     */
    protected function getEnabledProxyConfig(string $proxyKey): ?array
    {
        if (!ctype_digit($proxyKey)) {
            return null;
        }

        $ip = ProxyIp::where('status', ProxyIp::STATUS_ACTIVE)
            ->where('id', (int) $proxyKey)
            ->first();

        if (!$ip) {
            return null;
        }

        return [
            'id'        => $ip->id,
            'proxy_url' => $ip->proxy_url,
            'name'      => $ip->name,
        ];
    }

    // ---- 代理可用性检测与自动禁用 ----

    /**
     * 健康探测目标地址
     *
     * 必须能反映"真实转发链路"：优先取后台配置的 proxy_check_target，
     * 未配置时回退到 api_base。刻意不使用 IP 回显服务——代理到 IP 回显站点能通，
     * 不代表到 Codex 上游的 TLS 隧道也能通。
     *
     * @return string 探测 URL
     */
    protected function healthCheckTarget(): string
    {
        $target = trim((string) config('apps.cmspro.codexproxy.proxy_check_target', ''));
        if ($target !== '') {
            return $target;
        }
        return rtrim((string) config('apps.cmspro.codexproxy.api_base', 'https://chatgpt.com/backend-api/codex'), '/') . '/';
    }

    /**
     * 是否启用代理可用性自动检测（后台 proxy_health_check_enabled）
     */
    protected function isHealthCheckEnabled(): bool
    {
        $enabled = config('apps.cmspro.codexproxy.proxy_health_check_enabled', true);
        return $enabled === true || $enabled === 1 || $enabled === '1';
    }

    /**
     * 自动禁用的连续失败阈值（0=仅计数不禁用）
     */
    protected function failThreshold(): int
    {
        return max(0, (int) config('apps.cmspro.codexproxy.proxy_fail_threshold', 3));
    }

    /**
     * 主动探测代理到上游的链路可用性
     *
     * 判定标准：只要能收到任何 HTTP 响应（哪怕是 401/404），说明隧道 + TLS 握手 +
     * 到上游的路由都是通的；只有传输层异常（连接被拒、DNS 失败、TLS 握手失败、
     * 超时）才判定链路不可用。
     *
     * @param ProxyIp $ip 待检测代理
     * @return array ['success'=>bool, 'message'=>string, 'status_code'=>int]
     */
    public function checkProxyHealth(ProxyIp $ip): array
    {
        $target = $this->healthCheckTarget();
        $timeout = max(1, (int) config('apps.cmspro.codexproxy.proxy_check_timeout', 8));
        $startedAt = microtime(true);

        try {
            $client = new \GuzzleHttp\Client([
                'timeout'         => $timeout,
                'connect_timeout' => min($timeout, 5),
                'proxy'           => $ip->proxy_url,
                // 关闭 SSL 校验：连通性探测关注链路可达性，不校验上游证书链
                'verify'          => false,
                // 4xx/5xx 不抛异常：拿到响应本身就说明链路通
                'http_errors'     => false,
                'allow_redirects' => false,
            ]);
            $response = $client->get($target);
            $statusCode = (int) $response->getStatusCode();

            $ip->forceFill(['last_check_at' => now()->format('Y-m-d H:i:s')])->save();

            return [
                'success'     => true,
                'message'     => sprintf('链路正常（HTTP %d，耗时 %.2fs）', $statusCode, microtime(true) - $startedAt),
                'status_code' => $statusCode,
            ];
        } catch (\Throwable $e) {
            $reason = $this->briefError($e->getMessage());
            $ip->forceFill([
                'last_check_at' => now()->format('Y-m-d H:i:s'),
                'last_error'    => mb_substr($reason, 0, 500),
            ])->save();

            return [
                'success'     => false,
                'message'     => '链路不可用：' . $reason,
                'status_code' => 0,
            ];
        }
    }

    /**
     * 将分配结果解析为代理模型（本地直连/无代理返回 null）
     *
     * @param array|string|null $exit 出口（代理配置数组 | LOCAL_SLOT | null）
     * @return ProxyIp|null 对应的代理记录；本地直连或无代理返回 null
     */
    protected function resolveProxyModel(array|string|null $exit): ?ProxyIp
    {
        if (!is_array($exit) || empty($exit['id'])) {
            return null;
        }
        return ProxyIp::find((int) $exit['id']);
    }

    /**
     * 记录一次代理出口调用失败，达阈值自动禁用该出口
     *
     * 仅在归因到具体代理记录时生效；本地直连失败不参与代理健康计数。
     *
     * @param array|string|null $exit 本次调用使用的出口
     * @param string $reason 失败原因
     */
    public function recordProxyFailure(array|string|null $exit, string $reason): void
    {
        $ip = $this->resolveProxyModel($exit);
        if ($ip === null) {
            return;
        }

        $ip->increment('fail_count', 1, ['last_error' => mb_substr($reason, 0, 500)]);

        Log::warning('[Codexproxy] 代理出口调用失败，累计失败计数', [
            'proxy_id'   => $ip->id,
            'proxy_url'  => $ip->proxy_url,
            'fail_count' => (int) $ip->fail_count,
            'reason'     => mb_substr($reason, 0, 200),
        ]);

        if (!$this->isHealthCheckEnabled()) {
            return;
        }
        $threshold = $this->failThreshold();
        if ($threshold <= 0 || (int) $ip->fail_count < $threshold) {
            return;
        }

        $this->disableProxy($ip, $reason);
    }

    /**
     * 记录一次代理出口调用成功，清零失败计数
     *
     * 注意：不改变 status。人工禁用的代理即便探测成功也保持禁用，
     * 只有 health_status=HEALTH_FAILED（自动禁用）的节点才会被定时复检自动拉起。
     *
     * @param array|string|null $exit 本次调用使用的出口
     */
    public function recordProxySuccess(array|string|null $exit): void
    {
        $ip = $this->resolveProxyModel($exit);
        if ($ip === null) {
            return;
        }
        if ((int) $ip->fail_count === 0 && (string) $ip->last_error === '') {
            return;
        }
        $ip->forceFill(['fail_count' => 0, 'last_error' => ''])->save();
    }

    /**
     * 禁用故障代理出口并释放其账号绑定
     *
     * 释放绑定是关键：绑定的账号会在下次请求重新分配出口，
     * 否则账号会被永久锁死在已故障的出口上。
     *
     * @param ProxyIp $ip 故障代理
     * @param string $reason 禁用原因
     */
    public function disableProxy(ProxyIp $ip, string $reason): void
    {
        if ((int) $ip->status === ProxyIp::STATUS_DISABLED) {
            return;
        }

        $ip->forceFill([
            'status'        => ProxyIp::STATUS_DISABLED,
            'health_status' => ProxyIp::HEALTH_FAILED,
            'last_error'    => mb_substr($reason, 0, 500),
        ])->save();

        // 释放该出口占用的账号绑定，让账号重新分配到健康出口
        $this->releaseByProxy($ip);

        Log::warning('[Codexproxy] 代理出口连续失败达阈值，已自动禁用并释放绑定', [
            'proxy_id'   => $ip->id,
            'proxy_url'  => $ip->proxy_url,
            'fail_count' => (int) $ip->fail_count,
            'reason'     => mb_substr($reason, 0, 200),
        ]);
    }

    /**
     * 复检全部代理：探测失败即禁用，探测成功则恢复自动禁用的节点
     *
     * 与运行期计数（recordProxyFailure）的区别：这里是主动探测，
     * 一次失败即终审禁用，无需等累计到阈值；恢复也只针对
     * health_status=HEALTH_FAILED 的自动禁用节点，用户手动停用的不会被自动拉起。
     *
     * @return array ['checked','disabled','recovered','details']
     */
    public function checkAllProxies(): array
    {
        $result = [
            'checked'   => 0,
            'disabled'  => 0,
            'recovered' => 0,
            'details'   => [],
        ];

        foreach (ProxyIp::orderBy('id')->get() as $ip) {
            $health = $this->checkProxyHealth($ip);
            $result['checked']++;

            if ($health['success']) {
                // 链路通：清零失败计数（status 不变，人工禁用的保持禁用）
                $ip->forceFill(['fail_count' => 0, 'last_error' => ''])->save();

                if ($this->isHealthCheckEnabled()
                    && (int) $ip->status === ProxyIp::STATUS_DISABLED
                    && (int) $ip->health_status === ProxyIp::HEALTH_FAILED) {
                    $ip->forceFill([
                        'status'        => ProxyIp::STATUS_ACTIVE,
                        'health_status' => ProxyIp::HEALTH_OK,
                    ])->save();
                    $result['recovered']++;
                    Log::info('[Codexproxy] 代理出口链路恢复，已自动重新启用', [
                        'proxy_id'  => $ip->id,
                        'proxy_url' => $ip->proxy_url,
                    ]);
                }
            } elseif ($this->isHealthCheckEnabled() && (int) $ip->status === ProxyIp::STATUS_ACTIVE) {
                $this->disableProxy($ip, $health['message']);
                $result['disabled']++;
            }

            $result['details'][] = [
                'id'            => $ip->id,
                'name'          => $ip->name,
                'proxy_url'     => $ip->proxy_url,
                'success'       => $health['success'],
                'message'       => $health['message'],
                'status'        => (int) $ip->status,
                'health_status' => (int) $ip->health_status,
                'fail_count'    => (int) $ip->fail_count,
            ];
        }

        return $result;
    }

    /**
     * 国内优先的 IP 回显服务候选列表（覆盖国内/境外线路代理）
     *
     * 注意：本列表仅用于后台"手动查看出口 IP"，不参与健康判定——
     * 出口 IP 探测通过不代表到 Codex 上游的链路可用，健康判定请用 checkProxyHealth()。
     */
    protected function testTargets(): array
    {
        return [
            'https://myip.ipip.net',
            'http://members.3322.org/dyndns/getip',
            'https://api.ipify.org',
        ];
    }

    /**
     * 测试代理 IP 连通性
     *
     * 通过该代理依次请求候选 IP 回显服务（国内优先、境外兜底），任一成功
     * 即判定连通并返回代理出口 IP。
     *
     * @param ProxyIp $ip 代理 IP 记录
     * @return array ['success' => bool, 'message' => string, 'exit_ip' => ?string]
     */
    public function testProxy(ProxyIp $ip): array
    {
        $lastError = '未知错误';

        foreach ($this->testTargets() as $target) {
            try {
                $client = new \GuzzleHttp\Client([
                    'timeout'         => 6,
                    'connect_timeout' => 4,
                    'proxy'           => $ip->proxy_url,
                    // 关闭 SSL 校验：部分代理证书链不完整，连通性测试优先
                    'verify'          => false,
                ]);
                $response = $client->get($target);
                $exitIp = $this->extractIp((string) $response->getBody());
                if ($exitIp !== null) {
                    return [
                        'success' => true,
                        'message' => '连接正常，出口 IP：' . $exitIp,
                        'exit_ip' => $exitIp,
                    ];
                }
                $lastError = '响应无法解析出 IP（HTTP ' . (int) $response->getStatusCode() . '）';
            } catch (\Throwable $e) {
                $lastError = $this->briefError($e->getMessage());
            }
        }

        return [
            'success' => false,
            'message' => '连接失败：' . $lastError,
            'exit_ip' => null,
        ];
    }

    /**
     * 从响应文本中提取 IPv4 地址
     */
    protected function extractIp(string $body): ?string
    {
        if (preg_match('/(\d{1,3}(?:\.\d{1,3}){3})/', $body, $m)) {
            return $m[1];
        }
        return null;
    }

    /**
     * 精简错误信息：截断过长的 Guzzle/cURL 异常消息，便于界面展示
     */
    protected function briefError(string $message): string
    {
        $message = trim($message);
        if (mb_strlen($message) > 120) {
            $message = mb_substr($message, 0, 120) . '…';
        }
        return $message ?: '未知错误';
    }
}