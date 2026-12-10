<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp;

use Ineersa\AcpSdk\Schema\CreateElicitationRequest\Form;
use Ineersa\AcpSdk\Schema\CreateElicitationResponse;
use Ineersa\AcpSdk\Schema\ElicitationPropertySchema\Boolean;
use Ineersa\AcpSdk\Schema\ElicitationPropertySchema\StringType;
use Ineersa\AcpSdk\Schema\PermissionOption;
use Ineersa\AcpSdk\Schema\PermissionOptionKind;
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Cancelled;
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Selected;
use Ineersa\AcpSdk\Schema\RequestPermissionRequest;
use Ineersa\AcpSdk\Schema\RequestPermissionResponse;
use Ineersa\CodingAgent\Acp\AcpQuestionMapper;
use Ineersa\CodingAgent\Acp\DTO\AcpPendingQuestion;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Tests\Acp\Support\HumanInputPayloads;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class AcpQuestionMapperTest extends TestCase
{
    private AcpQuestionMapper $mapper;

    protected function setUp(): void
    {
        $this->mapper = new AcpQuestionMapper();
    }

    public function testAToolApprovalIsAskedAsAPermissionRequestWhoseOptionIdsAreTheOptionStrings(): void
    {
        $question = $this->approval();

        $this->assertSame('q-1', $question->questionId);
        $request = $question->request;
        $this->assertInstanceOf(RequestPermissionRequest::class, $request);
        $this->assertSame('123', $request->sessionId);
        $this->assertSame('call-1', $request->toolCall->toolCallId);
        $this->assertSame('Run "rm -rf scratch"?', $request->toolCall->title);
        // Tool approvals reverse-map the answer by its exact option string: the id is that string.
        $this->assertSame(['✅ Allow', '❌ Deny'], array_map(static fn (PermissionOption $option): string => $option->optionId, $request->options));
        $this->assertSame(['✅ Allow', '❌ Deny'], array_map(static fn (PermissionOption $option): string => $option->name, $request->options));
        // The kind is a display hint derived from the wording.
        $this->assertSame(
            [PermissionOptionKind::AllowOnce, PermissionOptionKind::RejectOnce],
            array_map(static fn (PermissionOption $option): PermissionOptionKind => $option->kind, $request->options),
        );
    }

    #[TestWith(['✅ Allow always', PermissionOptionKind::AllowAlways])]
    #[TestWith(['❌ Never', PermissionOptionKind::RejectAlways])]
    #[TestWith(['Reject', PermissionOptionKind::RejectOnce])]
    #[TestWith(['Block', PermissionOptionKind::RejectOnce])]
    #[TestWith(['Whatever', PermissionOptionKind::AllowOnce])]
    public function testTheKindOfAPermissionOptionFollowsItsWording(string $option, PermissionOptionKind $kind): void
    {
        $request = $this->approval([$option])->request;
        $this->assertInstanceOf(RequestPermissionRequest::class, $request);

        $this->assertSame($kind, $request->options[0]->kind);
    }

    public function testAnApprovalWithoutACallIsAboutTheQuestionItself(): void
    {
        $request = $this->approval(toolCallId: null)->request;
        $this->assertInstanceOf(RequestPermissionRequest::class, $request);

        $this->assertSame('q-1', $request->toolCall->toolCallId);
    }

    public function testAConfirmationIsAskedAsAFormWithOneBooleanAnswer(): void
    {
        $question = $this->question(['prompt' => 'Continue?', 'schema' => ['type' => 'boolean'], 'ui_kind' => 'confirm']);

        $this->assertSame('q-2', $question->questionId);
        $request = $question->request;
        $this->assertInstanceOf(Form::class, $request);
        $this->assertSame('Continue?', $request->message);
        $this->assertSame('123', $request->sessionId);
        $this->assertSame('call-ask', $request->toolCallId);
        $this->assertSame(['answer'], $request->requestedSchema->required);
        $this->assertEquals(new Boolean(title: 'Continue?'), $request->requestedSchema->properties['answer']);
    }

    public function testAChoiceIsAskedAsAFormWithAnEnumAnswerUnderItsHeader(): void
    {
        $question = $this->question([
            'schema' => ['type' => 'string', 'enum' => ['red', 'blue']],
            'ui_kind' => 'choice',
            'choices' => [['label' => 'red'], ['label' => 'blue']],
            'header' => 'Pick one',
        ]);
        $request = $question->request;
        $this->assertInstanceOf(Form::class, $request);

        $this->assertSame("Pick one\n\nWhich?", $request->message);
        $this->assertEquals(new StringType(title: 'Which?', minLength: 1, enum: ['red', 'blue']), $request->requestedSchema->properties['answer']);
    }

    public function testAQuestionASubagentAsksNamesTheSessionAndKeepsTheRunOfTheSubagent(): void
    {
        // The event is the subagent's: its run gets the answer, and the client is asked about the session it
        // knows, told which subagent asks.
        $event = $this->event(['question_id' => 'q-3', 'prompt' => 'Continue?', 'schema' => ['type' => 'boolean'], 'ui_kind' => 'confirm']);
        $question = $this->mapper->request($event, $event->payload, '123', 'scout');
        $this->assertSame('124', $question->runId);
        $request = $question->request;
        $this->assertInstanceOf(Form::class, $request);
        $this->assertSame('123', $request->sessionId);
        $this->assertSame("Subagent scout asks\n\nContinue?", $request->message);

        // A header of the question itself stands.
        $event = $this->event(['question_id' => 'q-4', 'prompt' => 'Which?', 'schema' => ['type' => 'string'], 'header' => 'Pick one']);
        $request = $this->mapper->request($event, $event->payload, '123', 'scout')->request;
        $this->assertInstanceOf(Form::class, $request);
        $this->assertSame("Pick one\n\nWhich?", $request->message);

        $event = $this->event(HumanInputPayloads::approval());
        $question = $this->mapper->request($event, $event->payload, '123', 'scout');
        $this->assertSame('124', $question->runId);
        $request = $question->request;
        $this->assertInstanceOf(RequestPermissionRequest::class, $request);
        $this->assertSame('123', $request->sessionId);
        $this->assertSame('Subagent scout asks: Run "rm -rf scratch"?', $request->toolCall->title);
    }

    public function testAQuestionIsAskedWithoutASubagentToNameWhenTheSessionAsksItself(): void
    {
        $event = $this->event(['question_id' => 'q-3', 'prompt' => 'Continue?', 'schema' => ['type' => 'boolean']]);

        $question = $this->mapper->request($event, $event->payload, '124');
        $this->assertSame('124', $question->runId);
        $this->assertSame('Continue?', $question->request->message);
    }

    public function testAFreeTextQuestionIsAskedAsAFormWithAStringAnswer(): void
    {
        $question = $this->question(['schema' => ['type' => 'string']]);
        $request = $question->request;
        $this->assertInstanceOf(Form::class, $request);

        $this->assertSame('Which?', $request->message);
        $this->assertEquals(new StringType(title: 'Which?', minLength: 1), $request->requestedSchema->properties['answer']);
    }

    public function testAnEventThatCarriesNoQuestionIsNotAsked(): void
    {
        $this->assertNull($this->mapper->request($this->event([]), [], '123'));
        $this->assertNull($this->mapper->request($this->event(['question_id' => 'q-1']), ['question_id' => 'q-1'], '123'));
        $this->assertNull($this->mapper->request($this->event(['prompt' => 'Why?']), ['prompt' => 'Why?'], '123'));
    }

    public function testAQuestionNoAcpRequestCanCarryKeepsItsIdAndHasNoRequest(): void
    {
        // An approval without options has nothing to choose from.
        $event = $this->event(HumanInputPayloads::approval(options: null));
        $approval = $this->mapper->request($event, $event->payload, '123');
        $this->assertSame('q-1', $approval?->questionId);
        $this->assertNull($approval->request);

        // An answer schema of a type no elicitation property carries.
        $event = $this->event(['kind' => 'interrupt', 'question_id' => 'q-2', 'prompt' => 'Which?', 'schema' => ['type' => 'object'], 'ui_kind' => 'text']);
        $question = $this->mapper->request($event, $event->payload, '123');
        $this->assertSame('q-2', $question?->questionId);
        $this->assertNull($question->request);

        // Nothing can be answered through a question without request.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Question "q-2" has no request to answer.');

        $this->mapper->answer($question, new CreateElicitationResponse\Decline());
    }

    public function testTheOptionTheClientChoseIsTheAnswer(): void
    {
        $question = $this->approval();

        $this->assertSame('❌ Deny', $this->mapper->answer($question, new RequestPermissionResponse(new Selected('❌ Deny'))));
        $this->assertSame('✅ Allow', $this->mapper->answer($question, new RequestPermissionResponse(new Selected('✅ Allow'))));
        // An option that was not offered, or a cancelled request, is a cancellation.
        $this->assertSame('Cancelled by user', $this->mapper->answer($question, new RequestPermissionResponse(new Selected('anything else'))));
        $this->assertSame('Cancelled by user', $this->mapper->answer($question, new RequestPermissionResponse(new Cancelled())));
    }

    public function testAnAcceptedFormAnswersWithItsValue(): void
    {
        $confirm = $this->question(['schema' => ['type' => 'boolean']]);
        $choice = $this->question(['schema' => ['type' => 'string', 'enum' => ['red', 'blue']]]);
        $text = $this->question(['schema' => ['type' => 'string']]);

        $this->assertTrue($this->mapper->answer($confirm, new CreateElicitationResponse\Accept(content: ['answer' => true])));
        $this->assertSame('red', $this->mapper->answer($choice, new CreateElicitationResponse\Accept(content: ['answer' => 'red'])));
        $this->assertSame('because', $this->mapper->answer($text, new CreateElicitationResponse\Accept(content: ['answer' => 'because'])));
    }

    public function testAnAcceptedEmptyStringAnswersTheCancellationLikeADeclinedForm(): void
    {
        // The controller refuses an empty answer and applies nothing: the run would wait for its answer for good.
        $text = $this->question(['schema' => ['type' => 'string']]);
        $choice = $this->question(['schema' => ['type' => 'string', 'enum' => ['red', 'blue']]]);

        $this->assertSame('Cancelled by user', $this->mapper->answer($text, new CreateElicitationResponse\Accept(content: ['answer' => ''])));
        $this->assertSame('Cancelled by user', $this->mapper->answer($choice, new CreateElicitationResponse\Accept(content: ['answer' => ''])));
    }

    public function testTheOfferedFormTakesNoEmptyStringAnswer(): void
    {
        // What the wire carries for the answer property of a free-text question and of a choice.
        $text = $this->question(['schema' => ['type' => 'string']])->request;
        $choice = $this->question(['schema' => ['type' => 'string', 'enum' => ['red', 'blue']]])->request;
        $this->assertInstanceOf(Form::class, $text);
        $this->assertInstanceOf(Form::class, $choice);

        $this->assertSame(['type' => 'string', 'title' => 'Which?', 'minLength' => 1], $text->requestedSchema->properties['answer']->jsonSerialize());
        $this->assertSame(['type' => 'string', 'title' => 'Which?', 'minLength' => 1, 'enum' => ['red', 'blue']], $choice->requestedSchema->properties['answer']->jsonSerialize());
    }

    public function testADeclinedOrCancelledFormAnswersWithTheCancellationLiteral(): void
    {
        $question = $this->question(['schema' => ['type' => 'boolean']]);

        $this->assertSame('Cancelled by user', $this->mapper->answer($question, new CreateElicitationResponse\Decline()));
        $this->assertSame('Cancelled by user', $this->mapper->answer($question, new CreateElicitationResponse\Cancel()));
        $this->assertSame('Cancelled by user', $this->mapper->answer($question, new CreateElicitationResponse\Accept(content: [])));
        $this->assertSame('Cancelled by user', $this->mapper->answer($question, new CreateElicitationResponse\Accept(content: ['other' => true])));
    }

    #[TestWith(['{"action": "accept"}'])]
    #[TestWith(['{"action": "accept", "content": null}'])]
    public function testAnAcceptedFormThatCarriesNoContentAnswersTheCancellation(string $wire): void
    {
        // Through the SDK's reader, as the agent reads the client's answer. It keeps a null the client wrote
        // apart from an omitted member; neither carries an answer.
        $question = $this->question(['schema' => ['type' => 'boolean']]);
        $response = CreateElicitationResponse::fromArray(json_decode($wire, true, 512, \JSON_THROW_ON_ERROR));
        $this->assertInstanceOf(CreateElicitationResponse\Accept::class, $response);

        $this->assertSame('Cancelled by user', $this->mapper->answer($question, $response));
    }

    public function testAValueOfAnotherTypeThanTheQuestionAsksIsACancellation(): void
    {
        $confirm = $this->question(['schema' => ['type' => 'boolean']]);
        $text = $this->question(['schema' => ['type' => 'string']]);

        $this->assertSame('Cancelled by user', $this->mapper->answer($confirm, new CreateElicitationResponse\Accept(content: ['answer' => 'yes'])));
        $this->assertSame('Cancelled by user', $this->mapper->answer($text, new CreateElicitationResponse\Accept(content: ['answer' => true])));
    }

    public function testAResponseOfTheOtherKindIsRefused(): void
    {
        $permission = $this->approval();
        $form = $this->question(['schema' => ['type' => 'boolean']]);

        try {
            $this->mapper->answer($form, new RequestPermissionResponse(new Selected('❌ Deny')));
            $this->fail('A permission response answered a form.');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Expected a form response for question "q-2".', $e->getMessage());
        }

        try {
            $this->mapper->answer($permission, new CreateElicitationResponse\Decline());
            $this->fail('A form response answered a permission request.');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Expected a permission response for question "q-1".', $e->getMessage());
        }
    }

    /** @param list<string>|null $options */
    private function approval(?array $options = ['✅ Allow', '❌ Deny'], ?string $toolCallId = 'call-1'): AcpPendingQuestion
    {
        $event = $this->event(HumanInputPayloads::approval($options, $toolCallId));
        $question = $this->mapper->request($event, $event->payload, '123');
        $this->assertNotNull($question);

        return $question;
    }

    /** @param array<string, mixed> $extra */
    private function question(array $extra): AcpPendingQuestion
    {
        $event = $this->event($extra + [
            'kind' => 'interrupt',
            'question_id' => 'q-2',
            'prompt' => 'Which?',
            'schema' => ['type' => 'string'],
            'ui_kind' => 'text',
            'tool_call_id' => 'call-ask',
        ]);
        $question = $this->mapper->request($event, $event->payload, '123');
        $this->assertNotNull($question);

        return $question;
    }

    /** @param array<string, mixed> $payload */
    private function event(array $payload): RuntimeEvent
    {
        return new RuntimeEvent(RuntimeEventTypeEnum::HumanInputRequested->value, '124', 11, $payload);
    }
}
