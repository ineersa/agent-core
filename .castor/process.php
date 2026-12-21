<?php

declare(strict_types=1);

/**
 * Process management primitives for Castor parallel execution.
 *
 * Every subprocess spawned by Castor QA tasks runs inside an isolated
 * session (via setsid -w) so the session leader can be reaped cleanly
 * on timeout, failure, or normal completion.
 *
 * ── Session vs process-group cleanup ────────────────────────
 *
 * setsid -w does NOT fork: it calls setsid() in-process then execs
 * sh -lc <cmd>.  The proc_open child PID is the session leader (SID)
 * and initial process-group leader (PGID).
 *
 * kill(-PGID) alone is insufficient: grandchildren spawned in their
 * own PGIDs (messenger:consume, agent --controller) share the same
 * SID but have different PGIDs.  Session-based cleanup via
 * _reap_session() catches ALL processes in the SID.
 *
 * =========================================================================
 * FUTURE (MAINT-05B+): ParaTest will replace the custom PHPUnit
 * sharding.  The process management primitives in this file remain
 * for coarse Castor-level lane orchestration (running independent
 * check/test lanes concurrently).
 * =========================================================================
 */

use function CastorTasks\castor_check_lane_spawn;
use function CastorTasks\report_path;

require_once __DIR__.'/../vendor/autoload.php';
require_once __DIR__.'/helpers.php';
require_once __DIR__.'/shared.php';

// ── Shared proc_open parallel runner ──────────────────────────

/**
 * Absolute ceiling for standalone test runners and castor check wall clock.
 * Non-test tasks (build/packaging/composer/docker/agent) must not use this.
 */
function castor_test_runner_max_seconds(): int
{
    return 210;
}

/**
 * Run a standalone Castor test-suite command with session reaping + hard timeout.
 *
 * Replaces uncapped passthru() for test runners so PHPUnit/ParaTest/controller
 * children cannot hang forever. Timeout is clamped to castor_test_runner_max_seconds().
 *
 * @return array{exitCode:int,output:string,duration:float}
 */
function run_test_command_bounded(string $step, string $command, int $timeoutSeconds = 210, ?string $logPath = null): array
{
    $timeoutSeconds = max(1, min(castor_test_runner_max_seconds(), $timeoutSeconds));
    $results = run_commands_parallel(
        [
            $step => [
                'cmd' => $command,
                'log' => $logPath ?? report_path('test-'.$step.'.log'),
            ],
        ],
        [$step => $timeoutSeconds],
    );

    return $results[$step] ?? ['exitCode' => -1, 'output' => 'no result', 'duration' => 0.0];
}

/**
 * Standalone test-task DB migrate with session reaping + hard timeout.
 *
 * Caps migrate setup at 60s (well under castor_test_runner_max_seconds).
 * Used by `castor test` / `test:tui` filtered /
 * `test:controller-replay`. Check-lane migration remains separate and
 * already uses timeout_check_command under the absolute check wall.
 *
 * @return array{exitCode:int,output:string,duration:float}
 */
function run_test_db_migrate_bounded(string $command, int $timeoutSeconds = 60): array
{
    return run_test_command_bounded(
        'test-db-migrate',
        $command,
        max(1, min(60, $timeoutSeconds)),
        report_path('test-db-migrate.log'),
    );
}

/**
 * Run multiple shell commands concurrently via proc_open.
 *
 * Each command is spawned in an isolated process group via setsid -w
 * so Castor can cleanly reap the entire tree — including escaped
 * grandchildren like messenger:consume — after both timeout AND
 * normal completion.
 *
 * Pipe I/O is non-blocking and incremental: output is read during the
 * poll loop so that surviving grandchildren never cause a blocking
 * stream_get_contents hang after the direct child exits.
 *
 * @param array<string,array{cmd:string,log?:string|null}> $commands
 * @param array<string,int>                                $timeouts   Optional per-step timeout in seconds.
 *                                                                     Defaults to empty (no Castor-enforced timeout).
 * @param resource|null                                    $lockHandle the held `castor check` lock, kept by each lane leader
 *
 * @return array<string,array{exitCode:int,output:string,duration:float}>
 */
function run_commands_parallel(array $commands, array $timeouts = [], mixed $lockHandle = null): array
{
    $processes = [];
    $results = [];
    $cwd = (string) getcwd();

    // Start every process immediately.
    foreach ($commands as $step => $info) {
        [$argv, $descriptors] = castor_check_lane_spawn($info['cmd'], $lockHandle);

        // Spawn inside an isolated session via setsid -w.
        // setsid -w does NOT fork: it calls setsid() in-process then
        // execs sh -lc <cmd>.  The proc_open child PID is the session
        // leader (SID) and initial process-group leader (PGID).
        //
        // kill(-PGID) alone is insufficient: grandchildren spawned in
        // their own PGIDs (messenger:consume, agent --controller) share
        // the same SID but have different PGIDs.  Session-based cleanup
        // via _reap_session() catches ALL processes in the SID.
        $process = @proc_open(
            $argv,
            $descriptors,
            $pipes,
            $cwd,
        );

        if (!is_resource($process)) {
            $results[$step] = [
                'exitCode' => -1,
                'output' => 'proc_open() failed for: '.$info['cmd'],
                'duration' => 0,
            ];
            continue;
        }

        fclose($pipes[0]); // close stdin immediately

        // Non-blocking so the poll loop never blocks on reads when
        // grandchildren hold the write end of the pipe open after the
        // direct child has exited.
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        // The proc_open child *is* the session leader, so its PID is
        // both SID and PGID.  We store it as $sid for session-scoped
        // cleanup that catches separate-PGID grandchildren.
        $sid = proc_get_status($process)['pid'];

        $processes[$step] = [
            'handle' => $process,
            'pipes' => [$pipes[1], $pipes[2]],
            'start' => hrtime(true),
            'log' => $info['log'] ?? null,
            'outBuf' => '',
            'errBuf' => '',
            'timedOut' => false,
            'sid' => $sid > 0 ? $sid : null,
        ];
    }

    // Poll until every process exits or Castor hard-timeout fires.
    while (count($processes) > 0) {
        $finished = [];
        $now = hrtime(true);

        foreach ($processes as $step => $pInfo) {
            // ── Non-blocking incremental output capture ──
            $chunk = @fread($pInfo['pipes'][0], 65536);
            if (false !== $chunk && '' !== $chunk) {
                $processes[$step]['outBuf'] .= $chunk;
            }
            $chunk = @fread($pInfo['pipes'][1], 65536);
            if (false !== $chunk && '' !== $chunk) {
                $processes[$step]['errBuf'] .= $chunk;
            }

            $status = proc_get_status($pInfo['handle']);
            $elapsed = ($now - $pInfo['start']) / 1e9;
            $stepTimeout = $timeouts[$step] ?? null;

            if (!$status['running']) {
                $finished[] = $step;
            } elseif (null !== $stepTimeout && $elapsed >= $stepTimeout) {
                $processes[$step]['timedOut'] = true;
                $finished[] = $step;
            }
        }

        foreach ($finished as $step) {
            $pInfo = $processes[$step];
            $elapsed = (hrtime(true) - $pInfo['start']) / 1e9;

            // A process can exit after writing more data than the poll-loop
            // read consumed. Drain the bytes already buffered in each pipe
            // before closing it, or output can end inside a UTF-8 code point.
            // The helper caps reads so a noisy surviving grandchild cannot
            // keep the runner here forever after the step timeout has ended.
            $pInfo['outBuf'] .= drain_available_process_output($pInfo['pipes'][0]);
            $pInfo['errBuf'] .= drain_available_process_output($pInfo['pipes'][1]);

            // ── Snapshot descendant tree BEFORE intermediate parents exit ──
            // Once proc_close() returns, intermediate parents are dead and
            // grandchildren are reparented to systemd — pgrep -P can no
            // longer find them.  Collect the full tree first, then reap.
            // Also snapshot session PIDs: session cleanup is the primary
            // mechanism for separate-PGID grandchildren that pgrep -P misses.
            $descendantPids = _collect_descendant_pids($pInfo['sid'] ?? 0);
            $sessionPids = _collect_session_pids($pInfo['sid'] ?? 0);
            // Capture cmdlines before SIGTERM/SIGKILL — /proc cmdline is empty
            // for zombies and gone after reaping, so post-kill reads defeat the
            // "name the hung process" diagnostic.
            $cmdlineByPid = _collect_timeout_cmdline_snapshot(
                $pInfo['sid'] ?? null,
                $descendantPids,
                $sessionPids,
            );

            // ── Close our pipe ends FIRST ──
            // Close stdout/stderr before reaping so that processes
            // holding the write end get SIGPIPE / exit faster.
            @fclose($pInfo['pipes'][0]);
            @fclose($pInfo['pipes'][1]);

            // ── Reap by SESSION FIRST (primary mechanism) ──
            // This kills ALL processes in the step's session including
            // grandchildren in separate PGIDs (messenger:consume workers,
            // agent --controller children) that kill(-PGID) misses.
            _reap_session($pInfo['sid']);

            if ($pInfo['timedOut']) {
                // ── Kill the full process group (belt-and-suspenders) ──
                _reap_process_group($pInfo['sid']);
                @proc_close($pInfo['handle']);
                $exitCode = 124; // matches GNU timeout convention
                $stepTimeout = $timeouts[$step] ?? 0;
                $output = $pInfo['outBuf'].$pInfo['errBuf']
                    ."\n[Castor hard timeout after {$stepTimeout}s]"
                    ."\n"._format_timeout_process_diagnostics(
                        $pInfo['sid'] ?? null,
                        $descendantPids,
                        $sessionPids,
                        $cmdlineByPid,
                    );
            } else {
                $exitCode = proc_close($pInfo['handle']);
                $output = $pInfo['outBuf'].$pInfo['errBuf'];

                // Belt-and-suspenders: PG kill for any survivors.
                _reap_process_group($pInfo['sid']);
            }

            $output = normalize_process_output_utf8($output);

            // ── Kill any descendant that survived session + PG kills ──
            // pgrep -P descendants + ps sid scan give us the full set.
            foreach (array_merge($descendantPids, $sessionPids) as $pid) {
                @posix_kill($pid, \SIGKILL);
            }

            if (null !== $pInfo['log']) {
                @mkdir(dirname($pInfo['log']), 0755, true);
                file_put_contents($pInfo['log'], $output."\n");
            }

            $results[$step] = [
                'exitCode' => $exitCode,
                'output' => $output,
                'duration' => $elapsed,
            ];

            unset($processes[$step]);
        }

        if (count($processes) > 0) {
            usleep(50000); // 50 ms
        }
    }

    return $results;
}

/** @param resource $pipe */
function drain_available_process_output($pipe, int $maxReads = 64): string
{
    $output = '';
    for ($reads = 0; $reads < $maxReads; ++$reads) {
        $chunk = @fread($pipe, 65536);
        if (false === $chunk || '' === $chunk) {
            return $output;
        }

        $output .= $chunk;
    }

    return $output;
}

function normalize_process_output_utf8(string $output): string
{
    if (mb_check_encoding($output, 'UTF-8')) {
        return $output;
    }

    return mb_scrub($output, 'UTF-8')
        ."\n[Castor replaced malformed UTF-8 bytes in captured process output]";
}

// ── Process-group cleanup (belt-and-suspenders) ───────────────

/**
 * Bounded timeout diagnostic using already-collected process evidence.
 *
 * @param list<int>          $descendantPids
 * @param list<int>          $sessionPids
 * @param array<int, string> $cmdlineByPid   pre-reap /proc cmdline snapshot (pid => cmd)
 */
function _format_timeout_process_diagnostics(?int $sid, array $descendantPids, array $sessionPids, array $cmdlineByPid = []): string
{
    $sessionPid = (null !== $sid && $sid > 1) ? $sid : null;
    $pids = array_values(array_unique(array_filter(
        array_merge(null !== $sessionPid ? [$sessionPid] : [], $descendantPids, $sessionPids),
        static fn (int $pid): bool => $pid > 1,
    )));
    sort($pids);

    $lines = [
        '[Castor timeout process snapshot]',
        'session_pid='.(null !== $sessionPid ? (string) $sessionPid : '(none)'),
        'pid_count='.count($pids),
    ];

    $limit = 24;
    foreach (array_slice($pids, 0, $limit) as $pid) {
        $entry = $cmdlineByPid[$pid] ?? '(no snapshot)';
        $lines[] = "  pid={$pid} {$entry}";
    }
    if (count($pids) > $limit) {
        $lines[] = '  ... '.(count($pids) - $limit).' more pids omitted';
    }

    return implode("\n", $lines);
}

/**
 * Read bounded /proc cmdline strings for timeout diagnostics before any reaping.
 *
 * @param list<int> $descendantPids
 * @param list<int> $sessionPids
 *
 * @return array<int, string>
 */
function _collect_timeout_cmdline_snapshot(?int $sid, array $descendantPids, array $sessionPids): array
{
    $sessionPid = (null !== $sid && $sid > 1) ? $sid : null;
    $pids = array_values(array_unique(array_filter(
        array_merge(null !== $sessionPid ? [$sessionPid] : [], $descendantPids, $sessionPids),
        static fn (int $pid): bool => $pid > 1,
    )));
    sort($pids);

    $snapshot = [];
    foreach (array_slice($pids, 0, 24) as $pid) {
        $state = _proc_state($pid);
        $cmdRaw = @file_get_contents("/proc/{$pid}/cmdline");
        if (false === $cmdRaw || '' === $cmdRaw) {
            $snapshot[$pid] = "(state={$state} no cmdline)";
            continue;
        }
        $cmd = str_replace("\0", ' ', trim($cmdRaw));
        if (strlen($cmd) > 220) {
            $cmd = substr($cmd, 0, 217).'...';
        }
        $snapshot[$pid] = "state={$state} {$cmd}";
    }

    return $snapshot;
}

/**
 * Single-character /proc process state (R, S, D, Z, T, ...) or '?' when unreadable.
 */
function _proc_state(int $pid): string
{
    $stat = @file_get_contents("/proc/{$pid}/stat");
    if (false === $stat) {
        return '?';
    }

    // The comm field may contain spaces and parentheses; the state character
    // follows the last ')' in the line.
    $close = strrpos($stat, ')');
    if (false === $close) {
        return '?';
    }

    return substr($stat, $close + 2, 1);
}

/**
 * Reap all processes in a process group.
 *
 * Sends SIGTERM to the group, waits a short grace period, then sends
 * SIGKILL.  Surviving grandchildren (e.g. messenger:consume with
 * --time-limit=3600) that escaped shell/timeout/phpunit exit are
 * killed even though their original parent has already terminated.
 *
 * Falls back to _kill_descendant_tree when no PGID is available.
 */
function _reap_process_group(?int $pgid): void
{
    if (null === $pgid || $pgid <= 1) {
        return;
    }

    // Collect the full descendant tree BEFORE sending any signals.
    // Once intermediate parents exit (from kill(-PGID)), grandchild
    // pids are reparented to init/systemd and pgrep -P can no longer
    // find them.  Snapshot first, then kill everything we captured.
    $descendantPids = _collect_descendant_pids($pgid);

    // Best-effort SIGTERM to the process group.
    // kill(-pgid) targets all processes with that PGID even after
    // the original leader (setsid) has exited and children have been
    // reparented to init/systemd.
    @posix_kill(-$pgid, \SIGTERM);
    usleep(500_000); // 0.5 s grace
    @posix_kill(-$pgid, \SIGKILL);

    // Kill every captured descendant individually so grandchildren in
    // separate process groups (e.g. messenger:consume workers spawned
    // by the controller with their own PGID) are also reaped.
    foreach ($descendantPids as $pid) {
        @posix_kill($pid, \SIGKILL);
    }
}

/**
 * Recursively collect ALL descendant PIDs of a process.
 *
 * Walks pgrep -P depth-first to build a complete snapshot of the
 * process tree before intermediate parents exit.  The result includes
 * grandchildren in separate process groups (setsid, new PGID).
 *
 * @return list<int>
 */
function _collect_descendant_pids(int $pid): array
{
    if ($pid <= 1) {
        return [];
    }
    $children = _find_child_pids($pid);
    $pids = [];
    foreach ($children as $child) {
        $pids[] = $child;
        $pids = array_merge($pids, _collect_descendant_pids($child));
    }

    return $pids;
}

/**
 * Kill a process and all its descendants recursively.
 *
 * Uses pgrep -P to discover child PIDs, kills them depth-first,
 * then kills the parent.  Prevents orphaned grandchildren that
 * inherit pipe file descriptors and block proc_close/stream reads.
 */
function _kill_descendant_tree(int $pid, int $signal): void
{
    if ($pid <= 1) {
        return;
    }
    $children = _find_child_pids($pid);
    foreach ($children as $child) {
        _kill_descendant_tree($child, $signal);
    }
    @posix_kill($pid, $signal);
}

/**
 * Find immediate child PIDs of a process using pgrep.
 *
 * Returns an empty list when pgrep is unavailable or finds no children.
 *
 * @return list<int>
 */
function _find_child_pids(int $ppid): array
{
    if ($ppid <= 0) {
        return [];
    }
    $output = [];
    @exec("pgrep -P {$ppid} 2>/dev/null", $output);
    $pids = [];
    foreach ($output as $line) {
        $pid = (int) trim($line);
        if ($pid > 0) {
            $pids[] = $pid;
        }
    }

    return $pids;
}

// ── Session-scoped cleanup (primary mechanism) ──────────────

/**
 * Collect all PIDs in a session using ps -eo pid=,sid=.
 *
 * Unlike pgrep -P (parent-based tree walk), session lookup finds
 * ALL processes in a session regardless of intermediate parent
 * survival.  This catches grandchildren in separate PGIDs (e.g.
 * messenger:consume workers spawned via the controller with their
 * own setsid) that pgrep -P misses after the intermediate parent
 * exits.
 *
 * @return list<int>
 */
function _collect_session_pids(int $sid): array
{
    if ($sid <= 1) {
        return [];
    }
    $output = [];
    @exec('ps -eo pid=,sid= 2>/dev/null', $output);
    $pids = [];
    $myPid = getmypid();
    foreach ($output as $line) {
        $fields = preg_split('/\s+/', trim($line), 2);
        if (2 !== count($fields)) {
            continue;
        }
        $pid = (int) $fields[0];
        $psSid = (int) $fields[1];
        // Skip ourselves and init.
        if ($pid <= 1 || $pid === $myPid) {
            continue;
        }
        if ($psSid === $sid) {
            $pids[] = $pid;
        }
    }

    return $pids;
}

/**
 * Reap all processes in a session: SIGTERM, grace, SIGKILL.
 *
 * This is the PRIMARY cleanup mechanism.  It catches every process
 * in the step's session, including grandchildren that created their
 * own process groups (messenger:consume, agent --controller) and are
 * invisible to kill(-PGID).
 *
 * Paired with _reap_process_group() for belt-and-suspenders coverage.
 */
function _reap_session(?int $sid): void
{
    if (null === $sid || $sid <= 1) {
        return;
    }

    // Collect before signaling so we can individually kill survivors.
    $pids = _collect_session_pids($sid);

    // Best-effort SIGTERM to all session PIDs individually.
    foreach ($pids as $pid) {
        @posix_kill($pid, \SIGTERM);
    }
    usleep(500_000); // 0.5 s grace

    // SIGKILL any survivors.
    foreach ($pids as $pid) {
        @posix_kill($pid, \SIGKILL);
    }

    // Also SIGKILL via kill(0, -sid) — this sends to every process
    // in the process group whose value is $sid.  Since SID=PGID for
    // the session leader, this catches any process still lingering
    // in the leader's PG.
    @posix_kill(-$sid, \SIGKILL);
}
