<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool\CodeMode;

use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Application\Handler\ToolCallResultFactory;
use Ineersa\AgentCore\Application\Handler\ToolExecutionResultStore;
use Ineersa\AgentCore\Application\Handler\ToolExecutor;
use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolResponseRegistry;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionRepositoryInterface;
use Ineersa\AgentCore\Contract\Tool\ToolPayloadStoreInterface;
use Ineersa\AgentCore\Domain\Message\AgentMessageNormalizer;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Ineersa\AgentCore\Domain\Notification\ModelNotificationCodec;
use Ineersa\AgentCore\Domain\Tool\ToolCall;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\AgentMessageConverter;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\ConversationHistoryConversion;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\AgentCore\Tests\Support\PlatformCollaborators;
use Ineersa\CodingAgent\Config\OutputCapConfig;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tool\CodeModeTool;
use Ineersa\CodingAgent\Tool\OutputCap;
use Ineersa\CodingAgent\Tool\OutputCapToolResultProcessor;
use Ineersa\CodingAgent\Tool\ToolRuntime;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult as SymfonyToolResult;
use Symfony\AI\Platform\Result\ToolCall as SymfonyToolCall;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

final class CodeModeModelFacingDiagnosticsTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = TestDirectoryIsolation::createOsTempDir('code-mode-model-facing');
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->tmpDir);
        parent::tearDown();
    }

    public function testReturningScriptDiagnosticsAreVisibleInModelToolMessage(): void
    {
        $this->assertReport('plain', ['stdout' => 'OUT', 'stderr' => 'ERR']);
    }

    public function testNullReturnWithDiagnosticsRemainsVisible(): void
    {
        $this->assertReport(null, ['stdout' => 'null-out']);
    }

    public function testBooleanReturnsAreVisibleWithoutAndWithDiagnostics(): void
    {
        $this->assertReport(false, []);
        $this->assertReport(true, ['stderr' => 'warn']);
    }

    public function testOversizedReturnWithDiagnosticsIsStillCapped(): void
    {
        $large = str_repeat('A', 300);
        $toolbox = $this->toolboxReturning($large, [
            'stdout' => 'diag',
        ]);
        $executor = $this->executor($toolbox, defaultCap: 50);
        $domainResult = $executor->execute($this->toolCall('call-cap'));

        $this->assertSame(CodeModeTool::NAME.' completed', $domainResult->content[0]['text'] ?? null);
        $this->assertArrayNotHasKey('code_mode_diagnostics', \is_array($domainResult->details) ? $domainResult->details : []);

        $notifications = ModelNotificationCodec::denormalizeFromDetails(AttributeSerializerValidatorTestFactory::denormalizer(), $domainResult->details);
        $payload = $this->providerPayload($domainResult, 'call-cap');
        $this->assertArrayNotHasKey('structuredContent', $payload);
        $modelText = $payload['content'][0]['text'];

        // Cap wins for model-facing text via delivery=tool_result_replace.
        $this->assertNotSame($large, $modelText);
        $this->assertStringContainsString('capped', strtolower($modelText));
        $kinds = array_map(
            static fn (object $n): string => $n->kind,
            $notifications,
        );
        $this->assertNotContains('script_diagnostics', $kinds);
        $this->assertContains('output_capped', $kinds);
        $this->assertCount(1, $notifications);
    }

    public function testHugeStdoutDiagnosticsUseDocumentCapAndSavedOutputRecovery(): void
    {
        // Combined return + stdout must use ordinary OutputCap with the document
        // report selection (50k), not a separate diagnostics truncation marker.
        $toolbox = $this->toolboxReturning('ok', [
            'stdout' => str_repeat('X', 60_000),
        ]);
        $executor = $this->executor($toolbox, defaultCap: 20_000, docCap: 50_000);
        $domainResult = $executor->execute($this->toolCall('call-huge-diag'));

        $this->assertSame(CodeModeTool::NAME.' completed', $domainResult->content[0]['text'] ?? null);
        $this->assertArrayNotHasKey('code_mode_diagnostics', \is_array($domainResult->details) ? $domainResult->details : []);

        $notifications = ModelNotificationCodec::denormalizeFromDetails(AttributeSerializerValidatorTestFactory::denormalizer(), $domainResult->details);
        $payload = $this->providerPayload($domainResult, 'call-huge-diag');
        $this->assertArrayNotHasKey('structuredContent', $payload);
        $modelText = $payload['content'][0]['text'];

        $this->assertStringContainsString('capped', strtolower($modelText));
        $this->assertStringContainsString('Saved full output:', $modelText);
        $this->assertStringNotContainsString('diagnostics truncated', $modelText);
        $kinds = array_map(
            static fn (object $n): string => $n->kind,
            $notifications,
        );
        $this->assertNotContains('script_diagnostics', $kinds);
        $this->assertContains('output_capped', $kinds);
        $this->assertCount(1, $notifications);

        $capMeta = $domainResult->details['output_cap'] ?? null;
        $this->assertIsArray($capMeta);
        $this->assertSame(50_000, $capMeta['cap'] ?? null);
        $savedPath = (string) ($capMeta['saved_path'] ?? '');
        $this->assertNotSame('', $savedPath);
        $this->assertFileExists($savedPath);
        $saved = (string) file_get_contents($savedPath);
        $this->assertSame(['code_mode_value' => 'ok', 'code_mode_diagnostics' => ['stdout' => str_repeat('X', 60_000)]], json_decode($saved, true, flags: \JSON_THROW_ON_ERROR));
    }

    /** @param array{stdout?: string, stderr?: string} $diagnostics */
    private function assertReport(mixed $value, array $diagnostics): void
    {
        $executor = $this->executor($this->toolboxReturning($value, $diagnostics), defaultCap: 10_000);
        $result = $executor->execute($this->toolCall('call-visible'));
        $this->assertInstanceOf(ToolResult::class, $result);
        $expected = ['code_mode_value' => $value, 'code_mode_diagnostics' => $diagnostics];
        $this->assertSame($expected, $result->structuredContent);
        $this->assertSame([], $result->content);
        $this->assertSame([], ModelNotificationCodec::denormalizeFromDetails(AttributeSerializerValidatorTestFactory::denormalizer(), $result->details));
        $payload = $this->providerPayload($result, 'call-visible');
        $this->assertSame($expected, $payload['structuredContent']);
        $this->assertArrayNotHasKey('content', $payload);
    }

    private function providerPayload(ToolResult $result, string $callId): array
    {
        $envelope = ToolCallResultFactory::fromExecuteToolCallAndToolResult($this->executeMessage($callId), $result, new ToolResponseRegistry([]));
        $message = (new AgentMessageNormalizer())->toolMessage($envelope);
        $this->assertSame([], $message->content);
        $this->assertSame($result, $message->toolResponse);
        $converter = new AgentMessageConverter(new ConversationHistoryConversion(), new NativeClock(), AttributeSerializerValidatorTestFactory::serializer());

        return json_decode($converter->toMessageBag([$message])->getMessages()[0]->asText(), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function executor(ToolboxInterface $toolbox, int $defaultCap, ?int $docCap = null): ToolExecutor
    {
        $capCfg = new OutputCapConfig(storageDir: $this->tmpDir, defaultCap: $defaultCap, docCap: $docCap ?? $defaultCap);
        $cap = new OutputCapToolResultProcessor(
            new OutputCap($capCfg, new LockFactory(new FlockStore($this->tmpDir)), new NullLogger(), new ToolRuntime(new StackToolExecutionContextAccessor())),
            AttributeSerializerValidatorTestFactory::denormalizer(), $this->createStub(ToolPayloadStoreInterface::class), $this->createStub(DeferredToolCompletionRepositoryInterface::class));

        return new ToolExecutor(
            resultStore: new ToolExecutionResultStore(),
            toolbox: $toolbox,
            contextAccessor: new StackToolExecutionContextAccessor(),
            toolSetResolver: PlatformCollaborators::toolSetResolver(),
            clock: new MonotonicClock(),
            tracer: new RunTracer(new NullLogger()),
            toolResultProcessors: [$cap],
            toolResponses: new ToolResponseRegistry([]),
        );
    }

    /** @param array{stdout?: string, stderr?: string} $diagnostics */
    private function toolboxReturning(mixed $value, array $diagnostics = []): ToolboxInterface
    {
        $raw = ['code_mode_value' => $value, 'code_mode_diagnostics' => $diagnostics];

        return new class($raw) implements ToolboxInterface {
            public function __construct(private mixed $raw)
            {
            }

            public function getTools(): array
            {
                return [];
            }

            public function execute(SymfonyToolCall $toolCall): SymfonyToolResult
            {
                return new SymfonyToolResult($toolCall, $this->raw);
            }
        };
    }

    private function toolCall(string $id): ToolCall
    {
        return new ToolCall(
            toolCallId: $id,
            toolName: CodeModeTool::NAME,
            arguments: ['script' => 'echo "OUT"; fwrite(STDERR, "ERR\\n"); return "plain";'],
            orderIndex: 0,
            runId: 'code-mode-model-facing',
        );
    }

    private function executeMessage(string $toolCallId): ExecuteToolCall
    {
        return new ExecuteToolCall(
            runId: 'code-mode-model-facing',
            turnNo: 1,
            stepId: 'step-1',
            attempt: 1,
            idempotencyKey: 'ik-'.$toolCallId,
            toolCallId: $toolCallId,
            toolName: CodeModeTool::NAME,
            args: ['script' => 'return 1;'],
            orderIndex: 0,
            toolIdempotencyKey: null,
            mode: 'sequential',
        );
    }
}
