<?php

declare(strict_types=1);

/**
 * Router of PHP's built-in server for process tests that need a completions provider.
 *
 * Answers a chat-completion request with the response of the cassette interaction whose request ends
 * with a message of the same role and content as the incoming one: the cassette, in the native Symfony
 * AI format, is both the script and the record of every request the scenario may make. A request no
 * interaction covers is refused with 410, never answered with a fabricated completion.
 *
 * Environment:
 * - HATFIELD_TEST_LLM_CASSETTE    path of the cassette, required
 * - HATFIELD_TEST_LLM_REQUEST_LOG file a line about every request body is appended to, optional: the path, the
 *   last message, every system message, the tools and the model and reasoning options it names, the names of
 *   its top-level members and its whole message list
 */
$cassettePath = getenv('HATFIELD_TEST_LLM_CASSETTE') ?: '';
$requestLog = getenv('HATFIELD_TEST_LLM_REQUEST_LOG') ?: '';
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', \PHP_URL_PATH);
$body = (string) file_get_contents('php://input');

$refuse = static function (int $status, string $message): never {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode(['error' => ['message' => $message, 'type' => 'invalid_request_error']], \JSON_THROW_ON_ERROR);
    exit;
};

$request = json_decode($body, true);
$last = is_array($request) ? (end($request['messages']) ?: null) : null;
$lastRole = is_array($last) ? ($last['role'] ?? null) : null;
$lastContent = is_array($last) ? ($last['content'] ?? '') : '';
$lastContent = is_string($lastContent) ? $lastContent : json_encode($lastContent, \JSON_THROW_ON_ERROR);

if ('' !== $requestLog) {
    $messages = is_array($request) && is_array($request['messages'] ?? null) ? $request['messages'] : [];
    $text = static fn (mixed $content): string => is_string($content) ? $content : (string) json_encode($content, \JSON_THROW_ON_ERROR);
    file_put_contents($requestLog, json_encode([
        'path' => $path,
        'role' => $lastRole,
        'content' => substr($text($lastContent), 0, 200),
        // Whole, and in order: a scenario asserts on the system prompt the provider is given.
        'system' => array_values(array_map(static fn (array $message): string => $text($message['content'] ?? ''), array_filter($messages, static fn (array $message): bool => 'system' === ($message['role'] ?? null)))),
        'tools' => is_array($request) ? array_values(array_map(static fn (array $tool): string => (string) ($tool['function']['name'] ?? ''), is_array($request['tools'] ?? null) ? $request['tools'] : [])) : [],
        'model' => is_array($request) ? ($request['model'] ?? null) : null,
        'reasoning_effort' => is_array($request) ? ($request['reasoning_effort'] ?? null) : null,
        // What the provider is given, as it is given: a scenario asserts that a request holds nothing else.
        'keys' => is_array($request) ? array_keys($request) : [],
        'messages' => $messages,
    ], \JSON_THROW_ON_ERROR)."\n", \FILE_APPEND | \LOCK_EX);
}

if ('' === $cassettePath || !is_file($cassettePath)) {
    $refuse(500, 'The completions fixture has no cassette.');
}

$cassette = json_decode((string) file_get_contents($cassettePath), true, 512, \JSON_THROW_ON_ERROR);

foreach ($cassette['interactions'] ?? [] as $interaction) {
    $expected = json_decode((string) ($interaction['request']['body'] ?? 'null'), true);
    $expectedLast = is_array($expected) ? (end($expected['messages']) ?: null) : null;
    if (!is_array($expectedLast) || $expectedLast['role'] !== $lastRole) {
        continue;
    }
    $expectedContent = $expectedLast['content'] ?? '';
    $expectedContent = is_string($expectedContent) ? $expectedContent : json_encode($expectedContent, \JSON_THROW_ON_ERROR);
    if (!str_contains((string) $lastContent, (string) $expectedContent)) {
        continue;
    }

    $response = $interaction['response'];
    http_response_code((int) ($response['status'] ?? 200));
    foreach (($response['headers'] ?? []) as $name => $values) {
        // The built-in server owns the framing of the response it sends.
        if (in_array(strtolower((string) $name), ['content-length', 'transfer-encoding', 'connection'], true)) {
            continue;
        }
        foreach ((array) $values as $value) {
            header($name.': '.$value);
        }
    }
    header('Connection: close');
    echo $response['body'];
    exit;
}

$refuse(410, 'No cassette interaction ends with a '.$lastRole.' message containing: '.substr((string) $lastContent, 0, 120));
