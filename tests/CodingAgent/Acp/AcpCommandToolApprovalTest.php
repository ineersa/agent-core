<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp;

use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\PermissionOption;
use Ineersa\AcpSdk\Schema\PermissionOptionKind;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\ToolCallStatus;
use Ineersa\CodingAgent\Tests\Acp\Support\AcpProcessTestCase;
use Ineersa\CodingAgent\Tests\Acp\Support\AcpTestClient;
use Ineersa\CodingAgent\Tests\Support\CommandApprovalTestExtension;
use PHPUnit\Framework\Attributes\Group;

/**
 * End-to-end offline proof of extension-driven tool-call approval (approve, deny, cancel)
 * through a real `hatfield acp` process, its `agent --controller` subprocess, Messenger workers,
 * `HATFIELD_APPROVAL_CHANNEL`, and {@see CommandApprovalTestExtension}.
 *
 * No lower layer can prove the real process boundary, channel propagation, and worker resume;
 * timeouts are safety caps only.
 */
#[Group('controller-replay')]
final class AcpCommandToolApprovalTest extends AcpProcessTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extraSettings['extensions']['enabled'] = [CommandApprovalTestExtension::class];
    }

    public function testExtensionToolApprovalSupportsApproveDenyAndCancel(): void
    {
        $probe = $this->tempDir.'/probe.txt';

        $this->withCompletions('acp-tool-approval.json', function () use ($probe): void {
            $this->startAgent(function ($connection, AcpTestClient $client) use ($probe): void {
                // 1. Deny: file stays, call ends as failed with refusal.
                file_put_contents($probe, 'keep me');
                $client->permissionAnswers = [CommandApprovalTestExtension::DENY];
                $denySession = $this->newSession($connection);
                $denyResponse = $connection->prompt(new PromptRequest($denySession, [new Text('Remove probe.txt')]))->await();

                self::assertSame('end_turn', self::stopReason($denyResponse));
                self::assertCount(1, $client->permissionRequests);
                self::assertSame(
                    [CommandApprovalTestExtension::ALLOW, CommandApprovalTestExtension::DENY],
                    array_map(static fn (PermissionOption $option): string => $option->optionId, $client->permissionRequests[0]->options),
                );
                self::assertSame(
                    [PermissionOptionKind::AllowOnce, PermissionOptionKind::RejectOnce],
                    array_map(static fn (PermissionOption $option): PermissionOptionKind => $option->kind, $client->permissionRequests[0]->options),
                );
                $denyUpdate = self::lastToolUpdate($client->updatesFor($denySession));
                self::assertSame(ToolCallStatus::Failed, $denyUpdate->status);
                self::assertStringContainsString('reason: '.CommandApprovalTestExtension::REASON_DENIED, self::toolContent($denyUpdate));
                self::assertFileExists($probe);
                self::assertSame(['Denied.'], self::agentMessages($client->updatesFor($denySession)));

                // 2. Cancel: client cancels permission request; file stays, call ends as failed with cancel refusal.
                $client->permissionAnswers = [];
                $cancelSession = $this->newSession($connection);
                $cancelResponse = $connection->prompt(new PromptRequest($cancelSession, [new Text('Remove probe.txt')]))->await();

                self::assertSame('end_turn', self::stopReason($cancelResponse));
                self::assertCount(2, $client->permissionRequests);
                $cancelUpdate = self::lastToolUpdate($client->updatesFor($cancelSession));
                self::assertSame(ToolCallStatus::Failed, $cancelUpdate->status);
                self::assertStringContainsString('reason: '.CommandApprovalTestExtension::REASON_CANCELLED, self::toolContent($cancelUpdate));
                self::assertFileExists($probe);
                self::assertSame(['Cancelled.'], self::agentMessages($client->updatesFor($cancelSession)));

                // 3. Approve: command runs and removes the file, call completes.
                $client->permissionAnswers = [CommandApprovalTestExtension::ALLOW];
                $allowSession = $this->newSession($connection);
                $allowResponse = $connection->prompt(new PromptRequest($allowSession, [new Text('Remove probe.txt')]))->await();

                self::assertSame('end_turn', self::stopReason($allowResponse));
                self::assertCount(3, $client->permissionRequests);
                $allowUpdate = self::lastToolUpdate($client->updatesFor($allowSession));
                self::assertSame(ToolCallStatus::Completed, $allowUpdate->status);
                self::assertFileDoesNotExist($probe);
                self::assertSame(['Removed.'], self::agentMessages($client->updatesFor($allowSession)));
            }, arguments: ['--temporary']);
        });
    }
}
