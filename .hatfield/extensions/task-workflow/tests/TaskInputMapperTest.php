<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\TaskWorkflow\Tests;

use Ineersa\HatfieldExt\TaskWorkflow\Exception\TaskInputException;
use Ineersa\HatfieldExt\TaskWorkflow\Validation\TaskInputMapper;
use PHPUnit\Framework\TestCase;

final class TaskInputMapperTest extends TestCase
{
    public function testProjectCannotBeUsedForTransitionsOrEdits(): void
    {
        foreach (['move', 'update'] as $operation) {
            try {
                TaskInputMapper::map(['project' => '/target'], $operation);
                $this->fail('Expected refusal');
            } catch (TaskInputException $exception) {
                $this->assertSame('project', $exception->errors[0]['path']);
                $this->assertStringContainsString('session working in that project', $exception->getMessage());
            }
        }
    }

    public function testIntegerTaskNumberIsAccepted(): void
    {
        foreach (['read' => [], 'update' => [], 'move' => ['to' => 'TODO']] as $operation => $extra) {
            $this->assertSame('992', TaskInputMapper::map(['task' => 992] + $extra, $operation)->task);
        }
    }

    public function testProjectMustBeAnAbsoluteExistingDirectory(): void
    {
        foreach (['.', '', '/nonexistent-hatfield-project-path', 42] as $project) {
            try {
                TaskInputMapper::map(['project' => $project], 'list');
                $this->fail('Expected refusal');
            } catch (TaskInputException $exception) {
                $this->assertNotEmpty($exception->errors);
            }
        }
    }

    public function testNullProjectMeansOmittedAndInvalidShapeIsRejectedBeforeStat(): void
    {
        $this->assertNull(TaskInputMapper::map(['project' => null], 'list')->project);
        try {
            TaskInputMapper::map(['project' => 'nonexistent-relative-project'], 'list');
            $this->fail('Expected path refusal');
        } catch (TaskInputException $exception) {
            $this->assertSame([['path' => 'project', 'message' => 'Project must be an absolute path.']], $exception->errors);
        }
    }

    public function testMapsSupportedInputsWithoutRewritingMarkdown(): void
    {
        $body = "# Free Markdown\n\n$(not shell)\n";
        $create = TaskInputMapper::map(['title' => 'Task', 'body' => $body], 'create');
        $this->assertSame($body, $create->body);
        $move = TaskInputMapper::map(['task' => 'https://github.com/acme/project/issues/7', 'to' => 'DONE', 'pr' => '9', 'accepted_head' => 'abc', 'pr_title' => 'PR title', 'pr_body' => $body, 'adopt' => true], 'move');
        $this->assertSame('abc', $move->acceptedHead);
        $this->assertSame('PR title', $move->prTitle);
        $this->assertSame($body, $move->prBody);
        $this->assertSame('9', $move->pr);
        $this->assertTrue($move->adopt);
        $this->assertSame('DONE', $move->to);
        $list = TaskInputMapper::map(['page' => 2, 'per_page' => 5], 'list');
        $this->assertSame(2, $list->page);
        $this->assertSame(5, $list->perPage);
    }

    public function testRejectsObsoleteCamelCaseArguments(): void
    {
        foreach (['perPage' => 'list', 'acceptedHead' => 'move', 'prTitle' => 'move', 'prBody' => 'move'] as $key => $operation) {
            try {
                TaskInputMapper::map([...('move' === $operation ? ['task' => '7', 'to' => 'DONE'] : []), $key => 'value'], $operation);
                $this->fail('Expected unsupported argument refusal');
            } catch (TaskInputException $exception) {
                $this->assertContains(['path' => $key, 'message' => 'Unsupported task argument.'], $exception->errors);
            }
        }
    }

    public function testTypeErrorsIdentifySnakeCaseArgumentsAndPreserveOriginalMessages(): void
    {
        foreach (['per_page' => ['list', 'perPage'], 'accepted_head' => ['move', 'acceptedHead'], 'pr_title' => ['move', 'prTitle'], 'pr_body' => ['move', 'prBody']] as $argument => [$operation, $property]) {
            try {
                TaskInputMapper::map([...('move' === $operation ? ['task' => '7', 'to' => 'DONE'] : []), $argument => []], $operation);
                $this->fail('Expected typed argument refusal');
            } catch (TaskInputException $exception) {
                $this->assertSame($argument, $exception->errors[0]['path']);
                $this->assertStringContainsString('"'.$property.'"', $exception->errors[0]['message']);
                $this->assertStringContainsString($argument, $exception->getMessage());
            }
        }
    }

    public function testRejectsLegacyAndRuntimeArgumentsWithTypedPaths(): void
    {
        foreach (['file', 'run_id', 'timeout', 'validationCommand', 'deleteBranch', 'requireCleanMain'] as $key) {
            try {
                TaskInputMapper::map(['task' => '7', 'to' => 'DONE', $key => true], 'move');
                $this->fail('Expected unsupported argument refusal');
            } catch (TaskInputException $exception) {
                $this->assertSame($key, $exception->errors[0]['path']);
                $this->assertStringContainsString($key, $exception->getMessage());
            }
        }
    }

    public function testRejectsMissingRequiredValuesAndInvalidPaginationOrStatus(): void
    {
        foreach ([['create', ['title' => '', 'body' => '']], ['move', ['task' => '', 'to' => 'bogus']], ['list', ['page' => 0]], ['list', ['per_page' => 101]], ['read', ['task' => []]]] as [$operation, $arguments]) {
            try {
                TaskInputMapper::map($arguments, $operation);
                $this->fail('Expected typed validation refusal');
            } catch (TaskInputException $exception) {
                $this->assertNotEmpty($exception->errors);
                if (isset($arguments['per_page'])) {
                    $this->assertSame('per_page', $exception->errors[0]['path']);
                }
                $this->assertArrayHasKey('path', $exception->errors[0]);
                $this->assertNotSame('', $exception->errors[0]['message']);
            }
        }
    }
}
