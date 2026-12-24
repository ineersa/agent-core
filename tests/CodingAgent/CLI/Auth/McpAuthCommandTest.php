<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\CLI\Auth;

use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Build\ApplicationBuildIdentity;
use Ineersa\CodingAgent\CLI\Auth\McpAuthCommand;
use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Mcp\Auth\McpAuthenticatorFactory;
use Ineersa\CodingAgent\Mcp\Auth\McpCredentialStorage;
use Ineersa\CodingAgent\Mcp\Client\McpConnectionManager;
use Ineersa\CodingAgent\Mcp\Client\McpSdkClientFactory;
use Ineersa\CodingAgent\Tests\Support\Mcp\McpHttpFixture;
use Ineersa\CodingAgent\Tests\Support\Mcp\TestMcpConfigLoaderFactory;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;

final class McpAuthCommandTest extends TestCase
{
    public function testLoopbackAuthorizationReportsProviderDenialAndReusesRegistration(): void
    {
        $root = TestDirectoryIsolation::createProjectTempDir('mcp-auth-cli');
        TestDirectoryIsolation::createHatfieldTree($root);
        try {
            McpHttpFixture::run(function (string $host, int $port, $stderr) use ($root): void {
                stream_set_blocking($stderr, false);
                $origin = 'http://'.$host.':'.$port;
                $remote = $origin.'/oauth';
                $paths = new SettingsPathResolver(appRoot: $root, homeDir: $root);
                $storage = new McpCredentialStorage($paths, new Filesystem());
                $loader = TestMcpConfigLoaderFactory::create($paths, $root);
                $logger = new TestLogger();
                $callbackPort = McpHttpFixture::availablePort();
                $this->assertNotNull($callbackPort);
                file_put_contents($root.'/.hatfield/mcp.json', json_encode(['mcpServers' => [
                    'oauth' => ['url' => $remote, 'oauth' => ['issuer' => $origin, 'redirectUri' => 'http://127.0.0.1:'.$callbackPort.'/callback']],
                    'local' => ['command' => \PHP_BINARY],
                    'public' => ['url' => $origin.'/mcp'],
                    'wrong-issuer' => ['url' => $remote, 'oauth' => ['issuer' => 'https://wrong-issuer.test']],
                ]], \JSON_THROW_ON_ERROR));
                $auth = new McpAuthCommand($loader, new McpSdkClientFactory(new McpAuthenticatorFactory($storage), new ApplicationBuildIdentity('dev', 'unknown')), $logger);
                $output = $this->createStub(OutputInterface::class);
                $callback = null;
                $messages = [];
                $callbackError = true;
                $code = 'echoed-code';
                $output->method('writeln')->willReturnCallback(static function (string $message) use (&$messages, &$callback, $callbackPort, &$callbackError, &$code): void {
                    $messages[] = $message;
                    if (!str_contains($message, '/authorize?')) {
                        return;
                    }
                    parse_str((string) parse_url($message, \PHP_URL_QUERY), $params);
                    self::assertSame('http://127.0.0.1:'.$callbackPort.'/callback', $params['redirect_uri']);
                    $callback = stream_socket_client('tcp://127.0.0.1:'.$callbackPort, timeout: 1);
                    self::assertIsResource($callback);
                    $query = ['state' => $params['state']] + ($callbackError
                        ? ['error' => 'access_denied', 'error_description' => 'Fixture provider refused consent: '.$message.' '.urlencode($message)]
                        : ['code' => $code]);
                    fwrite($callback, 'GET /callback?'.http_build_query($query)." HTTP/1.1\r\n\r\n");
                });
                $this->assertSame(1, $auth('missing', $output, true));
                $this->assertSame(1, $auth('local', $output, true));
                $this->assertSame(1, $auth('wrong-issuer', $output, true));
                $this->assertStringContainsString('but only "https://wrong-issuer.test" is expected', implode("\n", $messages));
                $this->assertSame(0, $auth('public', $output, true));
                $this->assertStringContainsString('No authentication challenge required a browser login', implode("\n", $messages));
                $this->assertStringNotContainsString('Authenticated MCP server: public', implode("\n", $messages));
                $this->assertSame(1, $auth('oauth', $output, true));
                $this->assertIsResource($callback);
                fclose($callback);
                $this->assertStringContainsString('Fixture provider refused consent: <redacted> <redacted>', end($messages));
                $this->assertStringNotContainsString('%2Fauthorize%3F', json_encode($logger->records, \JSON_THROW_ON_ERROR));
                $definition = $loader->load()->servers['oauth'];
                $this->assertTrue($storage->exists($definition));
                $beforeHandoff = stream_get_contents($stderr);
                $this->assertSame(1, substr_count($beforeHandoff, 'oauth-fixture: /register'));
                $manager = new McpConnectionManager($loader, new McpSdkClientFactory(new McpAuthenticatorFactory($storage), new ApplicationBuildIdentity('dev', 'unknown')), $logger);
                $handoff = $manager->discoverServer('fixture-handoff', $definition);
                $this->assertSame('needs_auth', $handoff['status']);
                $this->assertStringContainsString('hatfield mcp:auth oauth', $handoff['errorMessage']);
                $this->assertStringNotContainsString('oauth-fixture: /register', stream_get_contents($stderr));

                $callbackError = false;
                $this->assertSame(1, $auth('oauth', $output, true));
                $this->assertIsResource($callback);
                fclose($callback);
                $this->assertStringContainsString('Provider rejected <redacted>', implode("\n", $messages));
                $this->assertStringNotContainsString('echoed-code', implode("\n", $messages));
                $this->assertStringNotContainsString('echoed-code', json_encode($logger->records, \JSON_THROW_ON_ERROR));
                $machine = $this->createStub(OutputInterface::class);
                $events = [];
                $machine->method('writeln')->willReturnCallback(static function (string $line) use (&$events): void {
                    $events[] = json_decode($line, true, flags: \JSON_THROW_ON_ERROR);
                });
                $this->assertSame(1, $auth('missing', $machine, true, true));
                $this->assertSame(1, $auth('local', $machine, true, true));
                $this->assertSame(1, $auth('wrong-issuer', $machine, true, true));
                $this->assertSame(0, $auth('public', $machine, true, true));
                $this->assertSame([false, false, false, true], array_column($events, 'success'));
                $this->assertSame(['result', 'result', 'result', 'result'], array_column($events, 'type'));
                $this->assertStringContainsString('Unknown or disabled', $events[0]['message']);
                $this->assertStringContainsString('must use HTTP', $events[1]['message']);
                $this->assertStringContainsString('wrong-issuer.test', $events[2]['message']);
                $events = [];
                $occupied = stream_socket_server('tcp://127.0.0.1:'.$callbackPort);
                $this->assertIsResource($occupied);
                try {
                    $this->assertSame(1, $auth('oauth', $machine, true, true));
                } finally {
                    fclose($occupied);
                }
                $this->assertSame(['authorization_url', 'result'], array_column($events, 'type'));
                $this->assertStringContainsString('/authorize?', $events[0]['url']);
                $this->assertFalse($events[1]['success']);
                $this->assertStringContainsString('Could not listen', $events[1]['message']);

                $code = 'fixture-code';
                $this->assertSame(0, $auth('oauth', $output, true));
                $this->assertIsResource($callback);
                fclose($callback);

                $this->assertStringNotContainsString('oauth-fixture: /register', stream_get_contents($stderr));
            });
        } finally {
            TestDirectoryIsolation::removeDirectory($root);
        }
    }
}
