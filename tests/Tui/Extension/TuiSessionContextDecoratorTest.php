<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Extension;

use Ineersa\Hatfield\ExtensionApi\Session\DTO\BackgroundSnapshotDTO;
use Ineersa\Hatfield\ExtensionApi\Session\DTO\SessionMessageDTO;
use Ineersa\Hatfield\ExtensionApi\Session\SessionContextInterface;
use Ineersa\Tui\Extension\TuiSessionContextDecorator;
use Ineersa\Tui\Runtime\DTO\FooterInvocationDTO;
use Ineersa\Tui\Runtime\TuiSessionState;
use PHPUnit\Framework\TestCase;

final class TuiSessionContextDecoratorTest extends TestCase
{
    public function testExistingMethodsDelegateWithoutChangingValues(): void
    {
        $inner = $this->createMock(SessionContextInterface::class);
        $background = new BackgroundSnapshotDTO('session', 1, 2);
        $message = new SessionMessageDTO('source', 'label', 'message');
        $inner->expects($this->once())->method('getSessionId')->willReturn('session');
        $inner->expects($this->once())->method('getSessionDisplayTitle')->willReturn('title');
        $inner->expects($this->once())->method('getSessionEventsPath')->willReturn('/events.jsonl');
        $inner->expects($this->once())->method('getBackgroundSnapshot')->willReturn($background);
        $inner->expects($this->once())->method('sendMessage')->with($this->identicalTo($message));
        $context = new TuiSessionContextDecorator($inner);
        $this->assertSame('session', $context->getSessionId());
        $this->assertSame('title', $context->getSessionDisplayTitle());
        $this->assertSame('/events.jsonl', $context->getSessionEventsPath());
        $this->assertSame($background, $context->getBackgroundSnapshot());
        $context->sendMessage($message);
    }

    public function testReadsOnlyTheMatchingBoundStateAndClearsIt(): void
    {
        $inner = $this->createStub(SessionContextInterface::class);
        $inner->method('getSessionId')->willReturn('selected');
        $context = new TuiSessionContextDecorator($inner);
        $this->assertNull($context->getContextUsage());
        $state = new TuiSessionState('other');
        $context->bindState($state);
        $this->assertNull($context->getContextUsage());
        $state->sessionId = 'selected';
        $usage = $context->getContextUsage();
        $this->assertNotNull($usage);
        $this->assertNull($usage->model);
        $this->assertNull($usage->contextTokens);
        $this->assertNull($usage->contextWindow);
        $this->assertNull($usage->reasoning);
        $state->footerModel = 'model';
        $state->footerReasoning = 'high';
        $state->usage->latestInputTokens = 1234;
        $usage = $context->getContextUsage();
        $this->assertSame('model', $usage?->model);
        $this->assertSame(1234, $usage?->contextTokens);
        $this->assertNull($usage?->contextWindow);
        $this->assertSame('high', $usage?->reasoning);
        $state->contextWindow = 200000;
        $this->assertSame(200000, $context->getContextUsage()?->contextWindow);
        $state->footerInvocation = new FooterInvocationDTO('other/answering', 'low', false);
        $this->assertSame('answering', $context->getContextUsage()?->model);
        $this->assertNull($context->getContextUsage()?->contextWindow);
        $this->assertSame('low', $context->getContextUsage()?->reasoning);
        $state->footerInvocation = new FooterInvocationDTO('other/answering', '', false);
        $this->assertNull($context->getContextUsage()?->reasoning, 'Unknown live-stream effort must not fall back to the selected effort.');
        $state->footerInvocation = new FooterInvocationDTO('other/answering', 'low', true);
        $this->assertSame('model', $context->getContextUsage()?->model);
        $this->assertSame('high', $context->getContextUsage()?->reasoning);
        $context->bindState(null);
        $this->assertNull($context->getContextUsage());
    }
}
