<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\Contract;

use Ineersa\CodingAgent\Runtime\Contract\DTO\BackgroundWorkSnapshotDTO;
use Ineersa\CodingAgent\Runtime\Contract\DTO\BashBackgroundCandidateDTO;
use Ineersa\CodingAgent\Runtime\Contract\DTO\ChildBackgroundCandidateDTO;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;

/**
 * Runtime boundary between TUI/presentation and the agent runtime.
 *
 * TUI code must only depend on this interface and the protocol DTOs.
 * It must not import Ineersa\AgentCore\Application, Infrastructure, or Messenger.
 *
 * Two implementations exist:
 * - InProcessAgentSessionClient — calls agent-core services directly
 * - JsonlProcessAgentSessionClient — spawns a headless process and communicates over JSONL
 */
interface AgentSessionClient
{
    public function start(StartRunRequest $request): RunHandle;

    /**
     * Passively attach to an existing session/run for event polling and commands.
     *
     * Loads no new AgentCore work: must not dispatch Continue or otherwise
     * advance the run. TUI resume and session switch use this path.
     *
     * A front-end that sends a client system prompt passes its text: the client stores it with the session once
     * the controller of the session owns it and before the session is attached, so that the controller builds the
     * system message from it. An attach that is refused stores nothing. Null, the default, keeps what is stored.
     *
     * The MCP servers a front-end was given for the session are handed over the same way, each in the shape of a
     * configured one. Hatfield keeps none of them: the runtime is given them as it attaches, as a start is given
     * them, and they reach the MCP of the session on its command queue.
     *
     * @param list<array<string, mixed>> $clientMcpServers Each server in the shape of a configured one
     */
    public function attach(string $runId, ?string $clientSystemPrompt = null, array $clientMcpServers = []): RunHandle;

    /** Confirm that the bounded view was mounted at this exact sealed protocol cut.
     * @param array<string, mixed> $cut */
    public function acknowledgeBootstrap(array $cut): void;

    public function cancelBootstrap(string $runId): void;

    public function send(string $runId, UserCommand $command): void;

    /** @return list<BashBackgroundCandidateDTO> Read-only native candidates for the visible run. */
    public function foregroundBash(string $runId): array;

    /** @return list<ChildBackgroundCandidateDTO> One candidate per registered subagent or agent_resume invocation. */
    public function foregroundChildren(string $runId): array;

    /**
     * Read active root-owned work and final outcomes for observed identities.
     * Complete child history is requested only when opening the live picker.
     *
     * @param list<string> $observedChildRunIds
     */
    public function backgroundWork(string $rootRunId, ?int $observedProcessId = null, array $observedChildRunIds = [], bool $includeChildHistory = false): BackgroundWorkSnapshotDTO;

    /** Request stop of the exact accepted record without waiting; false means it already finished. */
    public function stopBackgroundProcess(string $runId, int $recordId): bool;

    /**
     * Fatal controller-session diagnostics cross run filtering and may have an
     * empty runId. The process client retains them until explicit start, attach
     * or shutdown; polling and command retries must not resume that session.
     *
     * @param int $afterSeq Last successfully observed canonical sequence. Transient events are never cursor-filtered.
     *
     * @return iterable<RuntimeEvent>
     */
    public function events(string $runId, int $afterSeq = 0): iterable;

    /**
     * Begin retaining cross-run JSONL events for a child run a front-end reads: the subagent live
     * view of the terminal, or the questions a subagent of an ACP session raises.
     *
     * Must be called before canonical child snapshot replay so parent-poll half-race events
     * are not lost. Pair with {@see endObservingChildRun()} on live-view exit or child switch,
     * or wherever a session forgets the run.
     */
    public function beginObservingChildRun(string $childRunId): void;

    /**
     * Stop full observation retention for a child run; replayable durable backlog is released.
     */
    public function endObservingChildRun(string $childRunId): void;

    public function cancel(string $runId): void;

    /**
     * Execute a shell command (submitted via ! prefix) without invoking
     * the LLM. Creates a session if needed. Output is projected into the
     * transcript as tool execution events.
     *
     * @return RunHandle handle for polling events
     */
    public function shellExecute(string $command, string $sessionId, string $cwd): RunHandle;

    /**
     * Request compaction of the conversation for the given run.
     *
     * For active runs, the request queues until the next safe boundary
     * (after tool results or at turn start). For idle/terminal runs,
     * compaction starts immediately.
     *
     * @param string      $runId              The run to compact
     * @param string|null $customInstructions Optional custom instructions
     *                                        passed to the summarization model
     */
    public function compact(string $runId, ?string $customInstructions = null): void;

    /**
     * Apply session repair for the given run in the owning runtime process.
     *
     * Must execute where session Doctrine Messenger DSNs are configured
     * (controller/in-process runtime), never in the process-mode TUI parent.
     * Returns the repair outcome synchronously so slash-command UX can report
     * refusal/result wording without polling canonical events.
     */
    public function repair(string $runId, bool $apply = true): RepairResult;

    /**
     * Synchronously shut down the session client's runtime (controller
     * subprocess, consumers, held locks) and clear client-local cross-run
     * buffers/observation state. Used before process re-bootstrap (/reload)
     * and before same-process session switches (/new draft, /resume) so the
     * previous session's runtime cannot survive under a fresh draft or target.
     * Idempotent; safe to call when nothing is running.
     */
    public function shutdown(): void;

    /**
     * Dispatch MCP reconnect/rediscovery for the session's mcp worker.
     *
     * Call while the session is idle. Null reconnects all configured servers;
     * a name reconnects only that server (full discovery if the catalog is
     * missing). Unknown or disabled targets are refused without changing
     * connections or the catalog; the runtime delivers the refusal as an event.
     */
    public function refreshMcpCatalog(string $runId, ?string $serverName = null): void;
}
