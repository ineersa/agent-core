<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\ObservationalMemory\Tests;

use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\Hatfield\ExtensionApi\Command\CommandContextInterface;
use Ineersa\Hatfield\ExtensionApi\Session\SessionContextInterface;
use Ineersa\HatfieldExt\ObservationalMemory\Command\OmViewCommandHandler;
use Ineersa\HatfieldExt\ObservationalMemory\Query\OmQueryService;
use Ineersa\HatfieldExt\ObservationalMemory\Query\OmSessionContext;
use Ineersa\HatfieldExt\ObservationalMemory\Runtime\OmSettings;
use Ineersa\HatfieldExt\ObservationalMemory\Tests\Support\OmTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class OmSessionContextCommandTest extends OmTestCase
{
    public function testViewResolvesLiveSessionOnEveryInvocation(): void
    {
        $selected = $this->createMock(SessionContextInterface::class);
        $selected->expects($this->exactly(2))->method('getSessionId')->willReturnOnConsecutiveCalls('first', 'second');
        $session = new OmSessionContext($selected);
        $urls = [];
        $http = new MockHttpClient(static function (string $method, string $url) use (&$urls): MockResponse {
            $urls[] = $url;

            return new MockResponse('{"ok":true,"contract_version":1,"text":"remote memory"}');
        });
        $handler = new OmViewCommandHandler($this->query($this->api(), $http), $session);
        $context = $this->createMock(CommandContextInterface::class);
        $context->expects($this->exactly(2))->method('notify')->with('remote memory', 'info');
        $handler->handle('', $context);
        $handler->handle('', $context);
        $this->assertSame(['http://librarian.test:8093/api/om/v1/sessions/hatfield/first/projection', 'http://librarian.test:8093/api/om/v1/sessions/hatfield/second/projection'], $urls);
    }

    public function testMissingSessionShowsItsReason(): void
    {
        $handler = new OmViewCommandHandler($this->query($this->api()), new OmSessionContext($this->createStub(SessionContextInterface::class)));
        $context = $this->createMock(CommandContextInterface::class);
        $context->expects($this->once())->method('notify')->with('OM view unavailable. No selected session is available for observational memory commands.', 'error');
        $handler->handle('', $context);
    }

    #[DataProvider('librarianFailures')]
    public function testViewShowsReasonOnceWithoutLeakingToken(MockResponse $response, string $expectedReason): void
    {
        $selected = $this->createStub(SessionContextInterface::class);
        $selected->method('getSessionId')->willReturn('session-1');
        $api = $this->api();
        $logger = new TestLogger();
        $settings = OmSettings::fromArray(['librarian' => ['url' => 'http://librarian.test:8093/prefix/_mcp', 'token' => 'secret-om-token']]);
        $query = new OmQueryService($api->exec(), $api->getCwd(), $api->isChildRun(...), $settings, $logger, new MockHttpClient($response));
        $handler = new OmViewCommandHandler($query, new OmSessionContext($selected), $logger);

        $notified = null;
        $level = null;
        $context = $this->createMock(CommandContextInterface::class);
        $context->expects($this->once())->method('notify')->willReturnCallback(static function (string $message, string $type) use (&$notified, &$level): void {
            $notified = $message;
            $level = $type;
        });

        $handler->handle('', $context);

        $this->assertSame('error', $level);
        $this->assertIsString($notified);
        $this->assertStringStartsWith('OM view unavailable. ', $notified);
        $this->assertStringContainsString($expectedReason, $notified);
        $this->assertStringNotContainsString('secret-om-token', $notified);
        $this->assertCount(1, $logger->records, 'Failure must be logged once by the command handler, not twice');
        $this->assertSame('om.command.view_failed', $logger->records[0]['message']);
        $this->assertStringNotContainsString('secret-om-token', json_encode($logger->records, \JSON_THROW_ON_ERROR));
    }

    public static function librarianFailures(): iterable
    {
        yield 'http 503' => [new MockResponse('{}', ['http_code' => 503]), 'Unexpected Librarian response status 503.'];
        yield 'connection refused' => [new MockResponse('', ['error' => 'Connection refused']), 'Connection refused'];
    }
}
