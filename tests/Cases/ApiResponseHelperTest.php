<?php

declare(strict_types=1);
/**
 * This file is part of tgkw-adc.
 *
 * @link     https://www.tgkw.com
 * @document https://hyperf.wiki
 */

namespace HyperfTest\Cases;

use GuzzleHttp\Psr7\Response;
use Hyperf\Context\ApplicationContext;
use Hyperf\Context\Context;
use Hyperf\Contract\ContainerInterface as HyperfContainerInterface;
use Hyperf\HttpServer\Contract\ResponseInterface as HttpResponseInterface;
use Hyperf\Resource\Json\JsonResource;
use Psr\Container\ContainerInterface;
use RuntimeException;
use TgkwAdc\Constants\Code\CommonCode;
use TgkwAdc\Helper\ApiResponseHelper;
use TgkwAdc\Helper\EnumStore;

/**
 * @internal
 * @covers \TgkwAdc\Helper\ApiResponseHelper
 */
class ApiResponseHelperTest extends AbstractTestCase
{
    private ?ContainerInterface $previousContainer = null;

    private array $capturedPayload = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = ApplicationContext::hasContainer()
            ? ApplicationContext::getContainer()
            : null;
        $this->capturedPayload = [];
        Context::destroy('locale');
        EnumStore::clear(CommonCode::class);
        $this->setTestContainer();
    }

    protected function tearDown(): void
    {
        Context::destroy('locale');
        EnumStore::clear(CommonCode::class);
        if ($this->previousContainer instanceof ContainerInterface) {
            ApplicationContext::setContainer($this->previousContainer);
        }
        parent::tearDown();
    }

    public function testSuccessUsesOperationSuccessI18nMessageByDefault(): void
    {
        Context::set('locale', 'zh_CN');
        $resource = new JsonResource(['id' => 1]);

        $response = ApiResponseHelper::success($resource);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(0, $this->capturedPayload['code']);
        $this->assertSame('操作成功', $this->capturedPayload['message']);
        $this->assertSame($resource, $this->capturedPayload['data']);
    }

    public function testSuccessDefaultMessageFollowsCurrentLocaleAndKeepsCodeZero(): void
    {
        Context::set('locale', 'en');

        $response = ApiResponseHelper::success(null, null);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(0, $this->capturedPayload['code']);
        $this->assertSame('Operation successful', $this->capturedPayload['message']);
        $this->assertNull($this->capturedPayload['data']);
    }

    public function testSuccessSupportsEnumCodeMessageWithoutChangingBusinessCode(): void
    {
        Context::set('locale', 'en');

        $response = ApiResponseHelper::success(null, CommonCode::SAVE_SUCCESS);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(0, $this->capturedPayload['code']);
        $this->assertSame('Saved successfully', $this->capturedPayload['message']);

        Context::set('locale', 'zh_HK');

        ApiResponseHelper::success(null, CommonCode::SAVE_SUCCESS);

        $this->assertSame(0, $this->capturedPayload['code']);
        $this->assertSame('儲存成功', $this->capturedPayload['message']);
    }

    public function testSuccessSupportsEnumCodeMessageWithI18nParams(): void
    {
        Context::set('locale', 'en');

        ApiResponseHelper::success(
            null,
            CommonCode::PARAMS_EMPTY_WITH_FIELD,
            0,
            200,
            ['field' => 'name']
        );

        $this->assertSame(0, $this->capturedPayload['code']);
        $this->assertSame('Field (name) cannot be empty', $this->capturedPayload['message']);
    }

    public function testSuccessKeepsExplicitStringMessage(): void
    {
        Context::set('locale', 'en');

        $response = ApiResponseHelper::success(null, 'Custom OK', 0, 201);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(0, $this->capturedPayload['code']);
        $this->assertSame('Custom OK', $this->capturedPayload['message']);
    }

    private function setTestContainer(): void
    {
        $httpResponse = $this->createMock(HttpResponseInterface::class);
        $httpResponse->method('json')->willReturnCallback(function (array $data) {
            $this->capturedPayload = $data;

            return new Response(200);
        });

        ApplicationContext::setContainer(new ApiResponseHelperTestContainer($httpResponse));
    }
}

final class ApiResponseHelperTestContainer implements HyperfContainerInterface
{
    public function __construct(private readonly HttpResponseInterface $httpResponse)
    {
    }

    public function get(string $id)
    {
        return match ($id) {
            ContainerInterface::class,
            HyperfContainerInterface::class => $this,
            HttpResponseInterface::class => $this->httpResponse,
            default => throw new RuntimeException("Unexpected container entry: {$id}"),
        };
    }

    public function has(string $id): bool
    {
        return in_array($id, [
            ContainerInterface::class,
            HyperfContainerInterface::class,
            HttpResponseInterface::class,
        ], true);
    }

    public function make(string $name, array $parameters = [])
    {
        return $this->get($name);
    }

    public function set(string $name, $entry): void
    {
    }

    public function unbind(string $name): void
    {
    }

    public function define(string $name, $definition): void
    {
    }
}
