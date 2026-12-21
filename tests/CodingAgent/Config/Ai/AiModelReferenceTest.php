<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Config\Ai;

use Ineersa\CodingAgent\Config\Ai\AiModelReference;
use PHPUnit\Framework\TestCase;

class AiModelReferenceTest extends TestCase
{
    public function testTryParseValid(): void
    {
        $ref = AiModelReference::tryParse('deepseek/deepseek-v4-pro');
        $this->assertNotNull($ref);
        $this->assertSame('deepseek/deepseek-v4-pro', $ref->toString());
    }

    public function testTryParseInvalidReturnsNull(): void
    {
        $this->assertNull(AiModelReference::tryParse('no-slash'));
        $this->assertNull(AiModelReference::tryParse('/empty-provider'));
        $this->assertNull(AiModelReference::tryParse('empty-model/'));
        $this->assertNull(AiModelReference::tryParse(''));
    }

    public function testToStringRoundTrip(): void
    {
        $original = 'zai/glm-5.1';
        $this->assertSame($original, AiModelReference::tryParse($original)?->toString());
    }
}
