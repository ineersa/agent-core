<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool\CodeMode;

use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Domain\Tool\DTO\ToolPayloadReferenceDTO;
use Ineersa\CodingAgent\Session\SessionToolPayloadStore;
use Ineersa\CodingAgent\Tool\CodeMode\DTO\CodeModeReplyDTO;
use Ineersa\CodingAgent\Tool\CodeMode\DTO\CodeModeStandaloneReplyDTO;
use Ineersa\SqliteQueue\Messenger\Transport;
use Ineersa\SqliteQueue\Messenger\TransportFactory;
use Mcp\Schema\Result\CallToolResult;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

final readonly class CodeModeReplyTransportFactory
{
    public const int MAX_REPLY_BYTES = 8_388_608;

    public function __construct(
        private TransportFactory $factory,
        private SessionToolPayloadStore $payloads,
        #[Autowire(service: 'messenger.transport.symfony_serializer')] private SerializerInterface $serializer,
        #[Autowire('%env(HATFIELD_SQLITE_QUEUE_ENDPOINT)%')] private string $endpoint,
    ) {
    }

    /** @param array<string, mixed> $reply */
    public static function encode(array $reply): string
    {
        return json_encode($reply, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * @param array<string, mixed> $details
     *
     * @return array{content: list<array{type: string, text: string}>, isError: bool, details: array<string, mixed>}
     */
    public static function textResult(string $text, bool $isError = false, array $details = []): array
    {
        return ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $isError, 'details' => $details];
    }

    /**
     * @param array<string, mixed> $map
     *
     * @return array{content: array{}, structuredContent: array<string, mixed>, isError: bool, details: array{}}
     */
    public static function mapResult(array $map, bool $isError = false): array
    {
        return ['content' => [], 'structuredContent' => $map, 'isError' => $isError, 'details' => []];
    }

    /** Bytes added to an existing JSON string by a valid UTF-8 fragment. */
    public static function stringPayloadBytes(string $fragment): int
    {
        return \strlen(json_encode($fragment, \JSON_THROW_ON_ERROR)) - 2;
    }

    /** @param array<string, mixed>|CallToolResult $reply */
    public function publish(string $workspace, ToolPayloadReferenceDTO $root, array|CallToolResult $reply): ToolPayloadReferenceDTO
    {
        // Give each publication its own body: consuming a duplicate must not
        // delete the body another delivery still references.
        $id = 'code-mode-'.bin2hex(random_bytes(32));
        if ($reply instanceof CallToolResult) {
            // This branch is reachable only for an actual received SDK result,
            // not an array supplied by a native tool or extension.
            $reply = ['ok' => true, 'resultJson' => (new JsonEncoder())->encode($reply, JsonEncoder::FORMAT, ['json_encode_options' => \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION])];
        } else {
            try {
                $encoded = self::encode(CodeModeValueCodec::assertEncodable($reply, 'Code-mode result'));
                if (\strlen($encoded) > self::MAX_REPLY_BYTES) {
                    throw new \RuntimeException('Code-mode result exceeds 8388608 bytes.');
                }
            } catch (\RuntimeException|\JsonException $error) {
                $reply = ['ok' => false, 'error' => $error->getMessage()];
            }
        }

        return $this->payloads->forWorkspaceReplies($root->runId, $workspace)->publish(new ToolCallResult(
            $root->runId, $root->turnNo, $root->stepId, $root->attempt, $id, $id, $root->orderIndex,
            $reply, true !== ($reply['ok'] ?? false),
        ));
    }

    public function send(string $invocationId, string $callId, ToolPayloadReferenceDTO $reference): void
    {
        $transport = $this->create($invocationId);
        try {
            $transport->send(new Envelope(new CodeModeReplyDTO($callId, $reference)));
        } finally {
            $transport->close();
        }
    }

    public function terminal(): Transport
    {
        return $this->factory->createTransport('sqlite-queue://code_mode_requests', ['endpoint' => $this->endpoint], $this->serializer);
    }

    /** @param array{queue: string, incarnation: string} $address */
    public function sendStandalone(array $address, string $id, ToolPayloadReferenceDTO $reference): void
    {
        $transport = $this->create($address['queue']);
        try {
            $transport->send(new Envelope(new CodeModeStandaloneReplyDTO($address['incarnation'], $id, $reference), [new BusNameStamp('agent.execution.bus')]));
        } finally {
            $transport->close();
        }
    }

    public function create(string $invocationId): Transport
    {
        return $this->factory->createTransport('sqlite-queue://code_mode_reply.'.$invocationId, ['endpoint' => $this->endpoint], $this->serializer);
    }
}
