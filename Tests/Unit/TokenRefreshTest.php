<?php

namespace App\Apps\CmsproCodexproxy\Tests\Unit;

use App\Apps\CmsproCodexproxy\Models\Account;
use App\Apps\CmsproCodexproxy\Services\AccountService;
use App\Apps\CmsproCodexproxy\Services\CodexApiClient;
use App\Apps\CmsproCodexproxy\Tests\CodexproxyTestCase;
use ReflectionMethod;

/**
 * 令牌刷新与 JWT 解析测试
 */
class TokenRefreshTest extends CodexproxyTestCase
{
    /**
     * 反射调用 CodexApiClient 的 protected parseJwtExp
     */
    private function parseJwtExp(string $jwt): ?int
    {
        $method = new ReflectionMethod(CodexApiClient::class, 'parseJwtExp');
        $method->setAccessible(true);

        return $method->invoke(new CodexApiClient(), $jwt);
    }

    /**
     * 反射调用 AccountService 的 protected hasFreshToken
     */
    private function hasFreshToken(Account $account, int $advanceSeconds): bool
    {
        $method = new ReflectionMethod(AccountService::class, 'hasFreshToken');
        $method->setAccessible(true);
        $service = new AccountService(new CodexApiClient());

        return $method->invoke($service, $account, $advanceSeconds);
    }

    /**
     * 构造无签名 JWT（base64url 编码 payload）
     */
    private function makeJwt(array $payload): string
    {
        $encode = static fn (array $data): string => rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=');

        return $encode(['alg' => 'none', 'typ' => 'JWT']) . '.' . $encode($payload) . '.signature';
    }

    // ------------------------------------------------------------------
    // parseJwtExp
    // ------------------------------------------------------------------

    public function test_parse_jwt_exp_returns_timestamp(): void
    {
        $jwt = $this->makeJwt(['exp' => 1735689600, 'sub' => 'abc']);

        $this->assertSame(1735689600, $this->parseJwtExp($jwt));
    }

    public function test_parse_jwt_exp_returns_null_when_missing(): void
    {
        $jwt = $this->makeJwt(['sub' => 'abc']);

        $this->assertNull($this->parseJwtExp($jwt));
    }

    public function test_parse_jwt_exp_returns_null_for_invalid_token(): void
    {
        $this->assertNull($this->parseJwtExp('not-a-jwt'));
        $this->assertNull($this->parseJwtExp('invalid.payload'));
    }

    // ------------------------------------------------------------------
    // parseIdToken
    // ------------------------------------------------------------------

    public function test_parse_id_token_extracts_account_claims(): void
    {
        $idToken = $this->makeJwt([
            'email' => 'user@example.com',
            'https://api.openai.com/auth' => [
                'chatgpt_account_id' => 'acc_123',
                'chatgpt_plan_type'  => 'plus',
            ],
        ]);

        $this->assertSame([
            'email'      => 'user@example.com',
            'account_id' => 'acc_123',
            'plan_type'  => 'plus',
        ], (new CodexApiClient())->parseIdToken($idToken));
    }

    public function test_parse_id_token_returns_empty_for_invalid_token(): void
    {
        $this->assertSame([], (new CodexApiClient())->parseIdToken('broken'));
    }

    // ------------------------------------------------------------------
    // hasFreshToken（提前量边界）
    // ------------------------------------------------------------------

    public function test_has_fresh_token_true_when_beyond_advance(): void
    {
        $account = new Account([
            'access_token'     => 'token',
            'token_expires_at' => now()->addSeconds(400)->format('Y-m-d H:i:s'),
        ]);

        $this->assertTrue($this->hasFreshToken($account, 300));
    }

    public function test_has_fresh_token_false_when_within_advance(): void
    {
        $account = new Account([
            'access_token'     => 'token',
            'token_expires_at' => now()->addSeconds(200)->format('Y-m-d H:i:s'),
        ]);

        $this->assertFalse($this->hasFreshToken($account, 300));
    }

    public function test_has_fresh_token_false_when_token_absent(): void
    {
        $noToken = new Account(['token_expires_at' => now()->addHours(1)->format('Y-m-d H:i:s')]);
        $this->assertFalse($this->hasFreshToken($noToken, 300));

        $noExpiry = new Account(['access_token' => 'token']);
        $this->assertFalse($this->hasFreshToken($noExpiry, 300));
    }
}