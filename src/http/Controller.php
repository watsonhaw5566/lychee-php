<?php

declare(strict_types=1);

namespace Lychee\http;

use Lychee\container\Container;
use Lychee\orm\Model;
use Lychee\orm\Query;

/**
 * 基础控制器：提供请求注入、initialize 生命周期与统一 JSON 响应。
 *
 * JSON 响应可直接使用 success()/fail()/paginate()；
 * 需要自定义信封结构时使用全局助手 json() 自行组装。
 * 需要资源路由与零代码 CRUD 的控制器请继承 {@see \Lychee\routing\ResourceController}。
 */
abstract class Controller
{
    protected Container $app;
    protected Request $request;

    /**
     * 分页每页条数上限（含）。
     *
     * 默认 200，避免前端传入过大 pageSize 一次性拉取过多数据拖垮数据库；
     * 确需更大单页的控制器（如导出、过磅列表）可在子类覆盖此属性放宽，
     * 该值会同时透传给 ORM 分页器，保证上下层上限一致。
     */
    protected int $maxPageSize = 200;

    final public function __construct(Container $container)
    {
        $this->app     = $container;
        $this->request = $container->get(Request::class);
    }

    /**
     * 控制器初始化钩子。
     *
     * 由 Kernel 在中间件执行完毕后、方法调用前调用。
     * 子类覆盖此方法做初始化，无需调用 parent。
     */
    protected function initialize(): void
    {
    }

    // ── 统一 JSON 响应 ─────────────────────────────────────────────

    /**
     * 成功响应。
     *
     * 信封格式：{errno, code, msg, data}。
     *
     * @param mixed  $data 响应数据
     * @param string $msg  提示信息
     * @param int    $code 业务码（同时作为 HTTP 状态码）
     */
    protected function success(mixed $data = null, string $msg = 'success', int $code = 200): JsonResponse
    {
        return new JsonResponse([
            'errno' => 0,
            'code'  => $code,
            'msg'   => $msg,
            'data'  => $data,
        ], $code);
    }

    /**
     * 失败响应。
     *
     * 信封格式：{errno, code, msg, data}。
     * HTTP 状态码固定为 200，业务错误码通过 body.code 返回。
     *
     * @param string $msg  错误信息
     * @param int    $code 业务错误码
     * @param mixed  $data 附加数据
     */
    protected function fail(string $msg = 'fail', int $code = 400, mixed $data = null): JsonResponse
    {
        return new JsonResponse([
            'errno' => 0,
            'code'  => $code,
            'msg'   => $msg,
            'data'  => $data,
        ]);
    }

    // ── 分页 JSON 响应 ──────────────────────────────────────────────

    /**
     * 分页响应。
     *
     * 传入 Query / Model 时委托 {@see Query::paginate()} 执行 count 统计与分页查询；
     * 传入数组时直接作为当页数据返回（total 为 0）。
     *
     * 页码与每页条数传 null 时自动从 Request 读取（?page= / ?current=、?pageSize= / ?limit=），
     * 便于在控制器中一行完成分页：`return $this->paginate(User::where('status', 1));`。
     *
     * @param mixed       $items      查询构建器、模型或当页数据数组
     * @param int|null    $page       当前页码；null 时从 Request 读取
     * @param int|null    $pageSize   每页条数；null 时从 Request 读取（自动限制在 1~maxPageSize，默认 200，可覆盖 $maxPageSize 属性调整）
     * @param string      $message    提示信息
     * @param int         $httpStatus HTTP 状态码
     */
    protected function paginate(
        mixed  $items = [],
        ?int   $page = null,
        ?int   $pageSize = null,
        string $message = 'success',
        int    $httpStatus = 200,
    ): JsonResponse {
        $total = 0;

        if ($page === null) {
            $page = (int) ($this->request->param('page') ?? $this->request->param('current', 1));
        }
        if ($pageSize === null) {
            $pageSize = (int) ($this->request->param('pageSize') ?? $this->request->param('limit', 10));
        }

        $page     = max(1, $page);
        $pageSize = max(1, min($this->maxPageSize, $pageSize));

        // 如果传入的是查询构建器对象
        if ($items instanceof Query || $items instanceof Model) {
            $query = $items instanceof Model ? $items->db() : $items;
            // 透传本控制器的上限，避免 ORM 分页器再次截断到默认 200
            $result = $query->paginate($page, $pageSize, maxPageSize: $this->maxPageSize);

            $total = $result->total();
            $list  = $result->list();
            $items = is_array($list) ? $list : $list->toArray();
        }

        // 确保 $items 是数组
        if (!is_array($items)) {
            $items = [];
        }

        return new JsonResponse([
            'errno' => 0,
            'code'  => $httpStatus,
            'msg'   => $message,
            'data'  => [
                'list'  => $items,
                'total' => $total,
            ],
        ], $httpStatus);
    }

    /**
     * 一行完成取参 + 校验。
     *
     * 从当前 Request 读取全部参数，用给定规则或验证器类校验，失败自动抛 ValidateException（HTTP 400）；
     * 通过则直接返回干净的参数数组。
     *
     * 用法：
     *   // 规则数组
     *   $data = $this->validateRequest(['username' => 'required|max:20']);
     *
     *   // 验证器类名（短名自动解析为 app\validate\User）
     *   $data = $this->validateRequest('User');
     *
     *   // 验证器 + 场景
     *   $data = $this->validateRequest('User.edit');
     *
     * @param array<string, string|array<int|string, mixed>>|string $rules   规则数组，或验证器类名（支持 "Class.scene"）
     * @param array<string, string>                                 $message 自定义提示
     * @return array<string, mixed> 请求参数
     *
     * @throws \Lychee\validate\ValidateException 校验失败时抛出
     */
    protected function validateRequest(array|string $rules, array $message = []): array
    {
        $data = $this->request->param();

        if (is_string($rules) && $rules !== '') {
            $scene = null;
            if (str_contains($rules, '.')) {
                [$rules, $scene] = explode('.', $rules, 2);
            }

            $class = str_contains($rules, '\\')
                ? $rules
                : $this->app->getNamespace() . '\\validate\\' . $rules;

            $v = new $class();

            if ($scene !== null) {
                $v->scene($scene);
            }
        } else {
            $v = new \Lychee\validate\Validate();
            if (is_array($rules) && $rules !== []) {
                $v->rule($rules);
            }
        }

        if ($message !== []) {
            $v->message($message);
        }

        $v->failException()->check($data);

        return $data;
    }
}
