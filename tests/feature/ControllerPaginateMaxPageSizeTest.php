<?php

declare(strict_types=1);

namespace Tests\feature;

use Lychee\Application;
use Lychee\container\Container;
use Lychee\http\Controller;
use Lychee\http\JsonResponse;
use Lychee\http\Request;
use Lychee\orm\facade\Db;
use PHPUnit\Framework\TestCase;

/**
 * 验证 Controller::paginate() 的每页条数上限可通过覆盖 $maxPageSize 属性调整，
 * 且该上限会透传到 ORM 分页器，避免被 Query::paginate() 的默认 200 二次截断。
 */
class ControllerPaginateMaxPageSizeTest extends TestCase
{
    private Container $container;

    protected function setUp(): void
    {
        $app = new Application(
            basePath: STUB_DIR,
            controllerNamespace: 'Tests\\stub\\app\\controller',
        );

        $this->container = $app->container;

        $this->container->get('db')->connect()->execute('CREATE TABLE paginate_cap (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            val INTEGER NOT NULL
        )');

        // 插入 250 行，用于验证 200 这条默认上限的截断与放宽
        foreach (range(1, 250) as $val) {
            Db::table('paginate_cap')->insert(['val' => $val]);
        }
    }

    private function bindPageSizeRequest(int $pageSize): void
    {
        $this->container->instance(Request::class, new Request(
            method: 'GET',
            path: '/',
            query: ['pageSize' => (string) $pageSize],
            body: [],
            headers: [],
        ));
    }

    public function test_default_controller_caps_page_size_at_200(): void
    {
        $this->bindPageSizeRequest(300);

        $controller = new class ($this->container) extends Controller {
            public function list(): JsonResponse
            {
                return $this->paginate(Db::table('paginate_cap'));
            }
        };

        $data = json_decode($controller->list()->content, true);

        $this->assertCount(200, $data['data']['list']);
        $this->assertSame(250, $data['data']['total']);
    }

    public function test_max_page_size_can_be_raised_above_200(): void
    {
        $this->bindPageSizeRequest(300);

        $controller = new class ($this->container) extends Controller {
            protected int $maxPageSize = 300;

            public function list(): JsonResponse
            {
                return $this->paginate(Db::table('paginate_cap'));
            }
        };

        $data = json_decode($controller->list()->content, true);

        // 全部 250 行返回，证明已突破旧的 200 硬编码上限
        $this->assertCount(250, $data['data']['list']);
        $this->assertSame(250, $data['data']['total']);
    }

    public function test_max_page_size_can_be_lowered(): void
    {
        $this->bindPageSizeRequest(300);

        $controller = new class ($this->container) extends Controller {
            protected int $maxPageSize = 50;

            public function list(): JsonResponse
            {
                return $this->paginate(Db::table('paginate_cap'));
            }
        };

        $data = json_decode($controller->list()->content, true);

        $this->assertCount(50, $data['data']['list']);
        $this->assertSame(250, $data['data']['total']);
    }

    public function test_page_size_within_cap_is_not_truncated(): void
    {
        $this->bindPageSizeRequest(10);

        $controller = new class ($this->container) extends Controller {
            public function list(): JsonResponse
            {
                return $this->paginate(Db::table('paginate_cap'));
            }
        };

        $data = json_decode($controller->list()->content, true);

        $this->assertCount(10, $data['data']['list']);
        $this->assertSame(250, $data['data']['total']);
    }
}
