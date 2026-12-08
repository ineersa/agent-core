<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp\Support;

use Ineersa\AcpSdk\Schema\SessionConfigOption;
use Ineersa\AcpSdk\Schema\SessionConfigOption\Select;
use Ineersa\AcpSdk\Schema\SessionConfigOptionCategory;
use Ineersa\AcpSdk\Schema\SessionConfigSelectOption;
use PHPUnit\Framework\Assert;

/** The session config options an agent answered with, as the tests read them. */
final class AcpConfigOptions
{
    /**
     * @param array<SessionConfigOption>|null $options What a session/new, session/load or session/set_config_option answer carried
     *
     * @return array<string, array{category: SessionConfigOptionCategory|string|null, current: string, values: list<string>}> Every option by its id
     */
    public static function of(?array $options): array
    {
        Assert::assertNotNull($options, 'The answer carried no session config options.');

        $byId = [];
        foreach ($options as $option) {
            Assert::assertInstanceOf(Select::class, $option);
            $byId[$option->id] = [
                'category' => $option->category,
                'current' => $option->currentValue,
                'values' => array_map(static fn (SessionConfigSelectOption $choice): string => $choice->value, $option->options),
            ];
        }

        return $byId;
    }
}
