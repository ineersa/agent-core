<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\CLI;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\CodingAgent\CLI\Session\SessionListCommand;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class SessionListCommandTest extends IsolatedKernelTestCase
{
    protected function setUp(): void
    {
        // Only the catalog tests need the configured database; they call parent::setUp().
    }

    public function testPageContract(): void
    {
        parent::setUp();
        $db = self::getContainer()->get('doctrine.dbal.default_connection');
        $this->insertCatalogRows($db, <<<'SQL'
            (2, '/old/place', '2026-11-20 10:00:00', '2026-11-25 04:00:00', 'RÉNAME 100%_', 'private prompt'),
            (10, '/old/./place/', '2026-11-20 10:00:00', '2026-11-25 04:00:00', '', 'Fallback 100%_'),
            (3, '/old/place/child', '2026-11-20 10:00:00', '2026-11-25 04:00:00', 'Other 100xy', NULL),
            (4, '/old/place', '2026-11-20 10:00:00', '2026-11-25 05:00:00', '', NULL)
            SQL);
        $before = $db->fetchOne('SELECT total_changes()');
        $report = $this->catalog(['limit' => '2']);
        $this->assertSame($this->isolatedCwd(), $report['scope']['cwd']);
        $this->assertSame(['4', '10'], array_column($report['sessions'], 'sessionId'));
        $this->assertSame(['Session 4', 'Fallback 100%_'], array_column($report['sessions'], 'displayTitle'));
        $this->assertSame(2, $report['nextOffset']);
        $second = $this->catalog(['limit' => '2', 'offset' => '2']);
        $this->assertSame(['3', '2'], array_column($second['sessions'], 'sessionId'));
        $this->assertNull($second['nextOffset']);
        $filtered = $this->catalog([
            'since' => '2026-11-24T23:00:00-05:00', 'until' => '2026-11-25T04:00:00.0000001Z',
            'query' => 'réname 100%_', 'limit' => '1',
        ]);
        $this->assertSame([[
            'sessionId' => '2', 'displayTitle' => 'RÉNAME 100%_', 'cwd' => '/old/place',
            'createdAt' => '2026-11-20T10:00:00Z', 'updatedAt' => '2026-11-25T04:00:00Z',
        ]], $filtered['sessions']);
        $this->assertNull($filtered['nextOffset']);
        $literal = $this->catalog(['query' => '%_']);
        $this->assertSame(['10', '2'], array_column($literal['sessions'], 'sessionId'));
        foreach (['offset' => '100', 'query' => 'private prompt', 'until' => '2026-11-25T04:00:00Z'] as $name => $value) {
            $empty = $this->catalog([$name => $value]);
            $this->assertSame([], $empty['sessions']);
            $this->assertNull($empty['nextOffset']);
        }
        $this->assertSame($before, $db->fetchOne('SELECT total_changes()'));
        $this->assertSame([], iterator_to_array(new \FilesystemIterator($this->isolatedCwd().'/.hatfield/sessions')));
        $this->assertDirectoryDoesNotExist($this->isolatedCwd().'/.hatfield/extensions');
    }

    public function testSparseTitleSearchPagesAcrossCandidateBatches(): void
    {
        parent::setUp();
        $tuples = [];
        for ($id = 1; $id <= 410; ++$id) {
            $title = 408 === $id ? 'RÉNAME %_' : 'Unrelated';
            $prompt = \in_array($id, [4, 204], true) ? "'Fallback Réname %_'" : 'NULL';
            if ('NULL' !== $prompt) {
                $title = '';
            }
            $tuples[] = "({$id}, '/past', '2026-11-20 10:00:00', '2026-11-25 04:00:00', '{$title}', {$prompt})";
        }
        $this->insertCatalogRows(self::getContainer()->get('doctrine.dbal.default_connection'), implode(', ', $tuples));

        $page = $this->catalog(['query' => 'réname %_', 'limit' => '1', 'offset' => '1']);
        $this->assertSame(['204'], array_column($page['sessions'], 'sessionId'));
        $this->assertSame(2, $page['nextOffset']);

        $last = $this->catalog(['query' => 'réname %_', 'limit' => '1', 'offset' => '2']);
        $this->assertSame(['4'], array_column($last['sessions'], 'sessionId'));
        $this->assertNull($last['nextOffset']);
    }

    #[TestWith([['cwd' => 'does-not-exist']])]
    #[TestWith([['cwd' => '']])]
    #[TestWith([['since' => '2026-11-25T04:00:00']])]
    #[TestWith([['since' => '2026-02-31T04:00:00Z']])]
    #[TestWith([['since' => '']])]
    #[TestWith([['since' => '2026-11-25T04:00:00Z', 'until' => '2026-11-24T23:00:00-05:00']])]
    #[TestWith([['since' => '2026-11-26T04:00:00Z', 'until' => '2026-11-25T04:00:00Z']])]
    #[TestWith([['limit' => '0']])]
    #[TestWith([['limit' => '201']])]
    #[TestWith([['limit' => '2.0']])]
    #[TestWith([['offset' => '-1']])]
    #[TestWith([['offset' => '999999999999999999999999']])]
    #[TestWith([['offset' => '']])]
    public function testInvalidInputHasNoJson(array $options): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->never())->method('getRepository');
        $store = new HatfieldSessionStore(new AppConfig(new TuiConfig(theme: 'test'), new LoggingConfig()), $em, new EventDispatcher(), new LockFactory(new InMemoryStore()));
        [$serializer, $validator] = AttributeSerializerValidatorTestFactory::create();
        $command = new SessionListCommand($store, $validator, $serializer);
        $errors = new BufferedOutput();
        $output = $this->createMock(ConsoleOutputInterface::class);
        $output->method('getErrorOutput')->willReturn($errors);
        $output->expects($this->never())->method('writeln');
        $output->expects($this->never())->method('write');
        $this->assertSame(Command::INVALID, $command($output, ...(['json' => true] + $options)));
        $this->assertNotSame('', $errors->fetch());
    }

    private function insertCatalogRows(Connection $db, string $tuples): void
    {
        $db->executeStatement('INSERT INTO hatfield_session (id, cwd, created_at, updated_at, name, prompt) VALUES '.$tuples);
    }

    private function catalog(array $options): array
    {
        $container = self::getContainer();
        $command = new SessionListCommand($container->get(HatfieldSessionStore::class), $container->get(ValidatorInterface::class), $container->get(SerializerInterface::class));
        $output = new BufferedOutput();
        $this->assertSame(Command::SUCCESS, $command($output, ...(['json' => true] + $options)));

        return json_decode($output->fetch(), true, flags: \JSON_THROW_ON_ERROR);
    }
}
