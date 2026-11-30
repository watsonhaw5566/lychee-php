<?php

declare(strict_types=1);

namespace Tests\feature;

use Lychee\Application;
use Lychee\orm\facade\Db;
use PHPUnit\Framework\TestCase;

/**
 * 验证 whereOrIn / whereOrNotIn 的 OR IN 查询行为。
 */
class WhereOrInTest extends TestCase
{
    protected function setUp(): void
    {
        new Application(
            basePath: STUB_DIR,
            controllerNamespace: 'Tests\\stub\\app\\controller',
        );

        $conn = app('db')->connect();
        $conn->execute('CREATE TABLE woi_users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name VARCHAR(255) NOT NULL,
            status INTEGER NOT NULL
        )');

        $conn->execute("INSERT INTO woi_users (id, name, status) VALUES (1, 'a', 1)");
        $conn->execute("INSERT INTO woi_users (id, name, status) VALUES (2, 'b', 1)");
        $conn->execute("INSERT INTO woi_users (id, name, status) VALUES (3, 'c', 0)");
        $conn->execute("INSERT INTO woi_users (id, name, status) VALUES (4, 'd', 1)");
    }

    public function test_where_or_in_matches_either_set(): void
    {
        // id ∈ {1} 或 id ∈ {3} → 1、3
        $ids = Db::table('woi_users')
            ->whereIn('id', [1])
            ->whereOrIn('id', [3])
            ->column('id');

        sort($ids);
        $this->assertSame([1, 3], $ids);
    }

    public function test_where_or_in_equivalent_to_other_or_in_forms(): void
    {
        // 三种写法应等价
        $a = Db::table('woi_users')->whereOrIn('id', [2, 4])->column('id');
        $b = Db::table('woi_users')->whereIn('id', [2, 4], 'OR')->column('id');
        $c = Db::table('woi_users')->whereOr('id', 'in', [2, 4])->column('id');

        sort($a);
        sort($b);
        sort($c);
        $this->assertSame($a, $b);
        $this->assertSame($a, $c);
        $this->assertSame([2, 4], $a);
    }

    public function test_ungrouped_or_in_bypasses_and_filter(): void
    {
        // 未分组：status = 1 OR id IN (3)
        // → id3 虽 status=0 仍被 OR 命中，过滤被绕过 → 全部命中
        $ids = Db::table('woi_users')
            ->where('status', 1)
            ->whereOrIn('id', [3])
            ->column('id');

        sort($ids);
        $this->assertSame([1, 2, 3, 4], $ids);
    }

    public function test_grouped_or_in_preserves_and_filter(): void
    {
        // 用闭包分组：status = 1 AND (id IN (99) OR id IN (2,3))
        // → 仅 status=1 且 id ∈ {2,3} → id2（id3 的 status=0 被排除）
        $ids = Db::table('woi_users')
            ->where('status', 1)
            ->where(function ($q) {
                $q->whereIn('id', [99])->whereOrIn('id', [2, 3]);
            })
            ->column('id');

        sort($ids);
        $this->assertSame([2], $ids);
    }

    public function test_where_or_in_empty_array_degrades_to_no_match(): void
    {
        // 空数组 IN () 永远不成立（编译为 0=1），无其他条件时返回空
        $ids = Db::table('woi_users')
            ->whereOrIn('id', [])
            ->column('id');

        $this->assertSame([], $ids);
    }

    public function test_where_or_not_in_combines_with_and(): void
    {
        // status = 0 OR id NOT IN (1, 2)
        // → id3（status=0）、id4（id 不在 {1,2}）；id1/id2 被排除
        $ids = Db::table('woi_users')
            ->where('status', 0)
            ->whereOrNotIn('id', [1, 2])
            ->column('id');

        sort($ids);
        $this->assertSame([3, 4], $ids);
    }
}
