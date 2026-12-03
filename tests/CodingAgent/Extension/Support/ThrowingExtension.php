<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension\Support;

use Ineersa\Hatfield\ExtensionApi\ExtensionApiInterface;
use Ineersa\Hatfield\ExtensionApi\HatfieldExtensionInterface;

final class ThrowingExtension implements HatfieldExtensionInterface
{
    public function register(ExtensionApiInterface $api): void
    {
        throw new \RuntimeException('Fixture extension failed to register');
    }
}
