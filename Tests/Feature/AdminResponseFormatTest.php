<?php

namespace App\Apps\CmsproCodexproxy\Tests\Feature;

use App\Apps\CmsproCodexproxy\Models\Account;
use App\Apps\CmsproCodexproxy\Tests\CodexproxyTestCase;
use App\Models\AdminUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 后台管理接口响应格式与权限校验测试
 *
 * 背景（验收问题 P1/P2/P7，对应清单 F50/F61/F62）：
 * - 后台路由组必须挂载「强制 JSON 响应」中间件，保证 validate() 校验失败恒返回
 *   422 JSON、未登录恒返回 401 JSON，禁止 302 重定向（普通 post 不带 JSON Accept 头）；
 * - 后台接口必须做后端权限校验：无权限 403、有权限放行、权限码未注册放行、超管放行。
 *
 * 框架表（admin_users 等）在测试库中不存在，按基类「手写 schema」策略最小化补建。
 */
class AdminResponseFormatTest extends CodexproxyTestCase
{
    private const ACCOUNTS_URL = '/admin/cmspro/codexproxy/accounts';

    private const SETTING_URL = '/admin/cmspro/codexproxy/setting';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createFrameworkAuthTables();
    }

    /**
     * 创建框架鉴权与权限体系所需的最小表结构（幂等）
     */
    protected function createFrameworkAuthTables(): void
    {
        if (! Schema::hasTable('admin_users')) {
            Schema::create('admin_users', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('username', 50)->unique();
                $table->string('password');
                $table->string('name', 50)->default('');
                $table->string('email', 190)->default('');
                $table->unsignedTinyInteger('status')->default(1);
                $table->string('remember_token', 100)->nullable();
                $table->dateTime('last_login_at')->nullable();
                $table->timestamp('create_time')->nullable();
                $table->timestamp('update_time')->nullable();
            });
        }

        if (! Schema::hasTable('admin_roles')) {
            Schema::create('admin_roles', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('name', 50);
                $table->string('code', 50)->unique();
                $table->string('description', 255)->default('');
                $table->unsignedBigInteger('parent_id')->default(0);
                $table->unsignedInteger('sort')->default(0);
                $table->unsignedTinyInteger('status')->default(1);
                $table->timestamp('create_time')->nullable();
                $table->timestamp('update_time')->nullable();
            });
        }

        if (! Schema::hasTable('admin_user_roles')) {
            Schema::create('admin_user_roles', function (Blueprint $table) {
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('role_id');
                $table->unique(['user_id', 'role_id'], 'uk_admin_user_role');
            });
        }

        if (! Schema::hasTable('admin_permissions')) {
            Schema::create('admin_permissions', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('code', 150)->unique();
                $table->string('name', 100)->default('');
                $table->unsignedTinyInteger('status')->default(1);
                $table->timestamp('create_time')->nullable();
                $table->timestamp('update_time')->nullable();
            });
        }

        if (! Schema::hasTable('admin_role_permissions')) {
            Schema::create('admin_role_permissions', function (Blueprint $table) {
                $table->unsignedBigInteger('role_id');
                $table->unsignedBigInteger('permission_id');
                $table->unique(['role_id', 'permission_id'], 'uk_admin_role_permission');
            });
        }
    }

    /**
     * 创建管理员并按需绑定角色/权限
     *
     * @param  string|null  $roleCode  null=无任何角色；'super_admin'=超管；其他=普通角色
     * @param  array  $permissionCodes  绑定到普通角色上的权限码（同时注册到 admin_permissions 表）
     */
    protected function createAdminUser(?string $roleCode = null, array $permissionCodes = []): AdminUser
    {
        $user = AdminUser::create([
            'username' => 'admin_' . uniqid(),
            'password' => bcrypt('secret123'),
            'name'     => '测试管理员',
            'email'    => uniqid() . '@example.com',
            'status'   => 1,
        ]);

        if ($roleCode !== null) {
            $roleId = DB::table('admin_roles')->insertGetId([
                'name'       => $roleCode === 'super_admin' ? '超级管理员' : '普通角色',
                'code'       => $roleCode,
                'status'     => 1,
            ]);

            DB::table('admin_user_roles')->insert(['user_id' => $user->id, 'role_id' => $roleId]);

            foreach ($permissionCodes as $code) {
                $permissionId = DB::table('admin_permissions')->insertGetId([
                    'code'   => $code,
                    'name'   => $code,
                    'status' => 1,
                ]);
                DB::table('admin_role_permissions')->insert([
                    'role_id'       => $roleId,
                    'permission_id' => $permissionId,
                ]);
            }
        }

        return $user;
    }

    // ------------------------------------------------------------------
    // 一、强制 JSON 响应（F61 / F62：普通 post() 不带 JSON Accept 头）
    // ------------------------------------------------------------------

    public function test_validation_failure_with_plain_post_returns_422_json(): void
    {
        $admin = $this->createAdminUser('super_admin');
        $this->actingAs($admin, 'admin');

        // 普通 post()：不带 Accept: application/json 头，校验失败不得 302 重定向
        $response = $this->post(self::ACCOUNTS_URL, []);

        $response->assertStatus(422);
        $this->assertNotNull(json_decode($response->getContent(), true), '校验失败响应体必须可 json_decode');
    }

    public function test_unauthenticated_plain_post_returns_401_json(): void
    {
        $response = $this->post(self::ACCOUNTS_URL, []);

        $response->assertStatus(401);
        $this->assertNotNull(json_decode($response->getContent(), true), '未登录响应体必须可 json_decode');
    }

    // ------------------------------------------------------------------
    // 二、后端权限校验（F50）
    // ------------------------------------------------------------------

    public function test_user_without_app_permission_gets_403_json(): void
    {
        // 注册权限码后，无角色管理员不得访问
        DB::table('admin_permissions')->insert(['code' => 'cmspro.codexproxy.manage', 'name' => '管理', 'status' => 1]);
        DB::table('admin_permissions')->insert(['code' => 'cmspro.codexproxy.setting', 'name' => '配置', 'status' => 1]);

        $admin = $this->createAdminUser(null);
        $this->actingAs($admin, 'admin');

        $response = $this->get(self::ACCOUNTS_URL);

        $response->assertStatus(403);
        $this->assertNotNull(json_decode($response->getContent(), true));
    }

    public function test_user_with_manage_permission_can_access_accounts(): void
    {
        $admin = $this->createAdminUser('operator', ['cmspro.codexproxy.manage']);
        $this->actingAs($admin, 'admin');

        // 有权限 → 进入业务层，空载荷命中参数校验返回 422（而非 403）
        $response = $this->post(self::ACCOUNTS_URL, []);

        $response->assertStatus(422);
    }

    public function test_manage_permission_cannot_access_setting(): void
    {
        // 生产环境安装时两个权限码均已注册；此处需注册 setting 码才能验证「有 manage 无 setting 被拒」
        DB::table('admin_permissions')->insert(['code' => 'cmspro.codexproxy.setting', 'name' => '配置', 'status' => 1]);

        $admin = $this->createAdminUser('operator', ['cmspro.codexproxy.manage']);
        $this->actingAs($admin, 'admin');

        $response = $this->post(self::SETTING_URL, []);

        $response->assertStatus(403);
    }

    public function test_setting_permission_can_access_setting(): void
    {
        $admin = $this->createAdminUser('configurator', ['cmspro.codexproxy.setting']);
        $this->actingAs($admin, 'admin');

        $response = $this->post(self::SETTING_URL, []);

        $response->assertStatus(422);
    }

    public function test_super_admin_bypasses_permission_check(): void
    {
        $admin = $this->createAdminUser('super_admin');
        $this->actingAs($admin, 'admin');

        $response = $this->post(self::SETTING_URL, []);

        $response->assertStatus(422);
    }

    public function test_unregistered_permission_code_falls_back_to_allow(): void
    {
        // 与框架 CheckPermission 机制保持一致：权限码未注册到 admin_permissions 表则放行
        $admin = $this->createAdminUser('operator', []);
        $this->actingAs($admin, 'admin');

        $response = $this->post(self::ACCOUNTS_URL, []);

        $response->assertStatus(422);
    }

    // ------------------------------------------------------------------
    // 三、成功入库路径回归（last_error 列 NOT NULL DEFAULT ''，禁止写入 null）
    // ------------------------------------------------------------------

    public function test_store_account_persists_with_non_null_last_error(): void
    {
        $admin = $this->createAdminUser('super_admin');
        $this->actingAs($admin, 'admin');

        $response = $this->post(self::ACCOUNTS_URL, [
            'name'          => 'jaywang',
            'refresh_token' => 'rt-store-test-token',
            'status'        => Account::STATUS_ACTIVE,
            'priority'      => 0,
        ]);

        $response->assertStatus(200);
        $this->assertTrue($response->json('success'));

        $account = Account::query()->first();
        $this->assertNotNull($account, '账号应成功入库');
        $this->assertSame('jaywang', $account->name);
        $this->assertSame('rt-store-test-token', $account->refresh_token);
        $this->assertSame('', (string) $account->last_error, '新增账号 last_error 必须为空串（列 NOT NULL）');
    }

    public function test_update_account_with_new_credential_clears_error(): void
    {
        $account = Account::create([
            'name'           => '失效账号',
            'refresh_token'  => 'rt-old-token',
            'status'         => Account::STATUS_AUTH_FAILED,
            'last_error'     => 'invalid_grant',
            'auth_failed_at' => now()->format('Y-m-d H:i:s'),
        ]);

        $admin = $this->createAdminUser('super_admin');
        $this->actingAs($admin, 'admin');

        $response = $this->put(self::ACCOUNTS_URL . '/' . $account->id, [
            'name'          => '失效账号',
            'refresh_token' => 'rt-new-token',
        ]);

        $response->assertStatus(200);
        $this->assertTrue($response->json('success'));

        $account->refresh();
        $this->assertSame('rt-new-token', $account->refresh_token);
        $this->assertSame(Account::STATUS_ACTIVE, $account->status, '替换凭证后账号应恢复启用');
        $this->assertSame('', (string) $account->last_error, '替换凭证后 last_error 应清为空串（列 NOT NULL）');
    }
}
