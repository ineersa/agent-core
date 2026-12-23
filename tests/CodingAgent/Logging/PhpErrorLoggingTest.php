<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Logging;

use Ineersa\AgentCore\Tests\Support\TestLogger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\ErrorHandler;
use Symfony\Component\HttpKernel\Debug\ErrorHandlerConfigurator;
use Symfony\Component\Yaml\Yaml;

/** The shipped php_errors map decides which PHP errors reach the application log. */
final class PhpErrorLoggingTest extends TestCase
{
    public function testWarningsAndNoticesAreLoggedAndSilencedCallsAreNot(): void
    {
        $config = Yaml::parseFile(\dirname(__DIR__, 3).'/config/packages/framework.yaml', Yaml::PARSE_CONSTANT);
        $logger = new TestLogger();
        $handler = new ErrorHandler();
        (new ErrorHandlerConfigurator($logger, $config['framework']['php_errors']['log'], 0, false, false))->configure($handler);
        $missing = __DIR__.'/missing-file';

        // PHPUnit masks these levels; the application runs with the full level.
        $level = error_reporting(\E_ALL);
        set_error_handler($handler->handleError(...));
        try {
            file_get_contents($missing);
            @file_get_contents($missing);
            trigger_error('Fixture notice', \E_USER_NOTICE);
        } finally {
            restore_error_handler();
            error_reporting($level);
        }

        $this->assertSame(['warning', 'notice'], array_column($logger->records, 'level'));
        $this->assertStringContainsString('missing-file): Failed to open stream: No such file or directory', $logger->records[0]['message']);
        $this->assertStringContainsString('Fixture notice', $logger->records[1]['message']);
    }
}
