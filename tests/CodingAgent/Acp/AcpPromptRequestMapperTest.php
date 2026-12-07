<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp;

use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\ContentBlock\Image;
use Ineersa\AcpSdk\Schema\ContentBlock\ResourceLink;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\CodingAgent\Acp\AcpPromptRequestMapper;
use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use PHPUnit\Framework\TestCase;

final class AcpPromptRequestMapperTest extends TestCase
{
    private AcpPromptRequestMapper $mapper;

    protected function setUp(): void
    {
        $this->mapper = new AcpPromptRequestMapper();
    }

    public function testTextBlocksAreJoinedByNewlines(): void
    {
        $this->assertSame("First\nSecond", $this->mapper->text([new Text('First'), new Text(''), new Text('Second')]));
        $this->assertSame('', $this->mapper->text([]));
    }

    public function testAFileInsideTheProjectBecomesItsPathRelativeToTheProject(): void
    {
        $path = ProjectDir::get().'/composer.json';
        $this->assertFileExists($path);

        $this->assertSame("composer.json\nWhat does it require?", $this->mapper->text([
            new ResourceLink(name: 'composer.json', uri: 'file://'.$path),
            new Text('What does it require?'),
        ]));
        // A link the editor wrote without a scheme is a path already.
        $this->assertSame('composer.json', $this->mapper->text([new ResourceLink(name: 'composer.json', uri: $path)]));
    }

    public function testAFileOutsideTheProjectKeepsItsAbsolutePath(): void
    {
        $this->assertSame('/etc/hosts', $this->mapper->text([new ResourceLink(name: 'hosts', uri: 'file:///etc/hosts')]));
        $this->assertSame('/tmp/with space.txt', $this->mapper->text([new ResourceLink(name: 'with space', uri: 'file:///tmp/with%20space.txt')]));
    }

    public function testAResourceOfAnotherSchemeKeepsItsUri(): void
    {
        $this->assertSame(
            'https://example.invalid/docs/page',
            $this->mapper->text([new ResourceLink(name: 'page', uri: 'https://example.invalid/docs/page')]),
        );
    }

    public function testABlockTheAgentDoesNotAdvertiseIsRefusedByItsTypeAndPosition(): void
    {
        try {
            $this->mapper->text([new Text('Look at this:'), new Image(data: 'AAAA', mimeType: 'image/png')]);
            $this->fail('An image block was accepted.');
        } catch (JsonRpcException $e) {
            $this->assertSame(ErrorCode::InvalidParams, $e->error->code);
            $this->assertSame('Unsupported prompt block type "image" at position 1.', $e->error->message);
        }
    }
}
