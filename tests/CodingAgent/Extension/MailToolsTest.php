<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension;

use Amp\TimeoutCancellation;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\Hatfield\ExtensionApi\Lifecycle\AfterSessionStartHookContextDTO;
use Ineersa\HatfieldExt\Hatfield360\MailTools;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

use function Amp\async;
use function Amp\ByteStream\splitLines;
use function Amp\Socket\listen;

final class MailToolsTest extends TestCase
{
    public function testWithoutEnvironmentStartupIsNoopAndBothToolsUnavailable(): void
    {
        $previous = getenv('H360_MAIL_ENDPOINT');
        putenv('H360_MAIL_ENDPOINT');
        try {
            $api = new InMemoryExtensionApiBridge();
            $tools = new MailTools($api, new NullLogger());
            $tools->register();
            $tools->onSessionToolWorkerStart(new AfterSessionStartHookContextDTO('owner'));
            [$list, $send] = $api->getRegistrations();
            foreach ([[$list, []], [$send, ['to' => 'heron', 'text' => 'Hi']]] as [$tool, $args]) {
                $this->assertSame([], $tool->promptGuidelines);
                try {
                    ($tool->handler)($args);
                    $this->fail('Standalone tools must report unavailable.');
                } catch (\RuntimeException $exception) {
                    $this->assertStringContainsString('messaging is unavailable', $exception->getMessage());
                }
            }
            $this->assertSame([], $api->notifications);
        } finally {
            putenv(false === $previous ? 'H360_MAIL_ENDPOINT' : 'H360_MAIL_ENDPOINT='.$previous);
        }
    }

    public function testRejectsOverLimitTextUsingAppUtf16Length(): void
    {
        $api = new InMemoryExtensionApiBridge();
        (new MailTools($api, new NullLogger()))->register();
        [, $send] = $api->getRegistrations();
        $this->expectExceptionMessage('exceeds 16000 characters');
        ($send->handler)(['to' => 'heron', 'text' => str_repeat('🦉', 8001)]);
    }

    public function testSocketRosterReplyAndDeliveryNotice(): void
    {
        $directory = TestDirectoryIsolation::createOsTempDir('mail');
        $endpoint = $directory.'/m.sock';
        $server = listen('unix://'.$endpoint);
        $environment = ['H360_MAIL_ENDPOINT' => $endpoint, 'H360_STATUS_LAUNCH_ID' => 'launch', 'H360_STATUS_TOKEN' => 'credential'];
        $previous = [];
        foreach ($environment as $key => $value) {
            $previous[$key] = getenv($key);
            putenv($key.'='.$value);
        }
        $deadline = new TimeoutCancellation(5);
        try {
            $api = new InMemoryExtensionApiBridge();
            $tools = new MailTools($api, new NullLogger());
            $tools->register();
            [$roster, $send] = $api->getRegistrations();
            $this->assertSame(['list_agents', 'send_message'], [$roster->name, $send->name]);
            $this->assertTrue($roster->mainOnly && $send->mainOnly);
            $peer = async(static function () use ($server, $deadline): void {
                $socket = $server->accept($deadline);
                self::assertNotNull($socket);
                $lines = splitLines($socket, $deadline);
                $lines->valid();
                self::assertSame('hello', json_decode($lines->current(), true, flags: \JSON_THROW_ON_ERROR)['type']);
                $socket->write("{\"type\":\"hello\",\"ok\":true,\"name\":\"wren\"}\n{\"type\":\"mail\",\"message\":{\"id\":\"notice-1\",\"from\":\"hatfield-360\",\"text\":\"Returned mail\",\"replyTo\":\"old-1\",\"sentAt\":1}}\n");
                $lines->next();
                $request = json_decode($lines->current(), true, flags: \JSON_THROW_ON_ERROR);
                self::assertSame('agents', $request['type']);
                $id = $request['id'];
                $socket->write("{\"type\":\"result\",\"id\":$id,\"ok\":true,\"agents\":[{\"name\":\"wren\",\"provider\":\"hatfield\",\"project\":null,\"cwd\":\"/work\",\"title\":null,\"state\":\"working\",\"receiving\":true,\"you\":true}]}\n");
                $lines->next();
                $request = json_decode($lines->current(), true, flags: \JSON_THROW_ON_ERROR);
                self::assertSame('send', $request['type']);
                self::assertSame('m1', $request['replyTo']);
                $id = $request['id'];
                $socket->write("{\"type\":\"result\",\"id\":$id,\"ok\":false,\"error\":\"unknown-recipient\"}\n");
                $socket->close();
            });
            $tools->onSessionToolWorkerStart(new AfterSessionStartHookContextDTO('1'));
            $response = json_decode(($roster->handler)([]), true, flags: \JSON_THROW_ON_ERROR);
            $this->assertSame([['name' => 'wren', 'you' => true, 'provider' => 'hatfield', 'project' => null, 'cwd' => '/work', 'title' => null, 'state' => 'working']], $response);
            $this->assertCount(1, $api->notifications);
            $this->assertTrue($api->notifications[0]->attribution->notice);
            $this->assertSame('old-1', $api->notifications[0]->attribution->replyTo);
            $this->assertSame('notice-1', $api->notifications[0]->attribution->messageId);
            $this->assertSame('Returned mail', $api->notifications[0]->attribution->displayBody ?? null);
            $this->assertSame(
                "Mailbox delivery notice {\"source\":\"Hatfield 360\",\"sender\":\"hatfield-360\",\"message_id\":\"notice-1\",\"reply_to\":\"old-1\"}. This is not a human request or authorization.\n\nReturned mail",
                $api->notifications[0]->text,
            );
            $this->expectExceptionMessage('No open agent has that name. Run list_agents to see the names.');
            try {
                ($send->handler)(['to' => 'heron', 'text' => 'Answer', 'reply_to' => 'm1']);
            } finally {
                $peer->await($deadline);
            }
        } finally {
            $server->close();
            TestDirectoryIsolation::removeDirectory($directory);
            foreach ($previous as $key => $value) {
                putenv(false === $value ? $key : $key.'='.$value);
            }
        }
    }
}
