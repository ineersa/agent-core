# Provider HTTP cassettes

Regular QA is offline with respect to model providers: `castor test`, `castor test:controller-replay`, `castor test:tui`, and `castor check` do not require a model server or proxy. In the test container, the LLM transport uses Symfony AI `CassetteHttpClient` and `HttpCassette` with `record: false` and no live client. Tests that do not explicitly select a cassette reject all model requests.

Run the provider replay with `castor test --filter=ReasoningToolCallCassetteTest`. It uses the real OpenAI-compatible SSE conversion on a recorded reasoning-then-tool-call stream. The test selects its cassette by scenario name. Symfony verifies each full request against the next interaction; missing, mismatched, and exhausted cassettes fail without network fallback. Keep inputs deterministic instead of stripping prompts or normalizing tool calls. The recorder replaces only the configured endpoint with a placeholder URL, in addition to Symfony's built-in redaction.

## Explicit capture

1. Configure an enabled generic `llama_cpp` chat provider with the wire model ID `flash` and `completions_path: /chat/completions`, and start the server. A different path (including the implicit `/v1/chat/completions`) is rejected rather than silently routing elsewhere.
2. Run `castor llm:cassette:record` with exactly one scenario: `--reasoning` or `--mcp` (below). Without one, or with both, the task refuses to run. The task reads the user AI catalog (bundled fallback) and the usual defaults, user, and project settings without bootstrapping a user catalog. It imports only the base URL and API key. Recording and replay of a scenario share a fixed request definition; operator reasoning and compatibility settings do not alter the request. The server must accept that request. The scenario runs in isolated QA HOME and database paths. It prints a new private capture directory under `var/`; it never updates the checked-in fixture.
3. Inspect the private JSON for credentials, personal data, and machine-local details. Review the HTTP interactions and tool behavior before manually copying an approved cassette to `tests/CodingAgent/Fixtures/cassettes/`. Run the focused offline test after promotion.

A live recording attempt can fail if the model does not follow the tool instructions. Such a capture is evidence for diagnosis, not an approved fixture. Replays cover conversion and application behavior for recorded bytes, not model quality or live connectivity.

### Reasoning before a tool call

Run `castor llm:cassette:record --reasoning` with the same provider. This scenario has its own fixed request: one trivial `echo` tool call with `reasoning_effort: low`. The capture run only passes when the model reasons and then calls the tool without visible text. `castor test --filter=ReasoningToolCallCassetteTest` replays the promoted `reasoning-tool-call.json`: through the project converter the reasoning is stored once, and through the unmodified upstream converter it is repeated after the tool call, which the test pins as a characterization of the installed `symfony/ai-generic-platform` version.

### Live MCP tool-surface comparison

Run `castor llm:cassette:record --mcp` with an enabled local generic
`llama_cpp/flash` provider using `/chat/completions`. It runs the `cli` and `direct`
tool surfaces against an isolated 2-tool STDIO fixture: on `cli` the model must reach
it through `hatfield mcp` in bash, on `direct` through its declared tool. It prints
the private capture directory, which retains outcomes, observed result paths, bash
commands, declared tool names and request sizes—not the fixture's raw provider payloads. The run does not
promote a replay fixture or write operator settings.
