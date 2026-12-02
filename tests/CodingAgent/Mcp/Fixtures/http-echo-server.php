<?php

/**
 * Fixture MCP server for HTTP integration tests.
 *
 * A minimal stateless JSON-RPC handler that runs behind PHP's built-in
 * web server.  Each request is handled independently — the PHP built-in
 * server spawns a new process per request, so session state is not
 * preserved. Discovery and simple tool calls do not need shared state.
 *
 * Usage:
 *   php -S 127.0.0.1:<port> tests/CodingAgent/Mcp/Fixtures/http-echo-server.php
 *
 * Not autoloaded — requires Composer autoload from the worktree root.
 */

declare(strict_types=1);

// Load Composer autoload relative to this script's location within the worktree.
$autoloadPath = __DIR__.'/../../../../vendor/autoload.php';
require_once $autoloadPath;

// Only respond to expected paths.
$requestUri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url($requestUri, \PHP_URL_PATH) ?? '/';

$origin = 'http://'.$_SERVER['HTTP_HOST'];
if ('/step-up' === $path) {
    header('WWW-Authenticate: Bearer error="insufficient_scope"');
    http_response_code(403);
    exit;
}
if ('/forbidden' === $path) {
    header('WWW-Authenticate: Bearer error="access_denied", error_description="denied code=fixture-code client_secret=fixture-secret token=fixture-token", resource_metadata="https://example.test/authorize?state=fixture-state"');
    http_response_code(403);
    exit;
}
if ('/oauth' === $path) {
    if ('DELETE' === ($_SERVER['REQUEST_METHOD'] ?? '')) {
        error_log('oauth-fixture: session deleted');
        http_response_code(204);
        exit;
    }
    if ('Bearer fixture-echo-access' === ($_SERVER['HTTP_AUTHORIZATION'] ?? '')) {
        header('WWW-Authenticate: Bearer error_description="Provider blocked fixture-echo-access"');
        http_response_code(403);
        exit;
    }
    if (!in_array($_SERVER['HTTP_AUTHORIZATION'] ?? '', ['Bearer stored-access', 'Bearer refreshed-access', 'Bearer fixture-metadata-secret'], true)) {
        http_response_code(401);
        header('WWW-Authenticate: Bearer resource_metadata="'.$origin.'/.well-known/oauth-protected-resource/oauth"');
        exit;
    }
    $path = '/mcp';
} elseif (in_array($path, ['/.well-known/oauth-protected-resource/oauth', '/.well-known/oauth-authorization-server', '/token', '/register'], true)) {
    // stderr is captured by the existing integration harness; count requests, not wall-clock time.
    error_log('oauth-fixture: '.$path);
    header('Content-Type: application/json');
    $payload = match ($path) {
        '/.well-known/oauth-protected-resource/oauth' => ['resource' => $origin.'/oauth', 'authorization_servers' => [$origin]],
        '/.well-known/oauth-authorization-server' => [
            'issuer' => $origin, 'authorization_endpoint' => $origin.'/authorize',
            'token_endpoint' => $origin.'/token', 'registration_endpoint' => $origin.'/register',
            'token_endpoint_auth_methods_supported' => ['none'], 'code_challenge_methods_supported' => ['S256'],
        ],
        '/token' => 'echoed-code' === ($_POST['code'] ?? null)
            ? ['error' => 'invalid_grant', 'error_description' => 'Provider rejected echoed-code']
            : ('accepted-refresh' === ($_POST['refresh_token'] ?? null) || 'fixture-code' === ($_POST['code'] ?? null)
            ? ['access_token' => 'refreshed-access', 'token_type' => 'Bearer', 'expires_in' => 3600]
            : ['error' => 'invalid_grant', 'error_description' => 'Refresh revoked']),
        '/register' => ['client_id' => 'fixture-dynamic-client', 'token_endpoint_auth_method' => 'none'],
    };
    if (isset($payload['error'])) {
        http_response_code(400);
    }
    echo json_encode($payload, \JSON_THROW_ON_ERROR);
    exit;
}

if ('/health' === $path) {
    http_response_code(200);
    header('Content-Type: application/json');
    echo json_encode(['status' => 'ok']);
    exit(0);
}

if ('/' !== $path && '/mcp' !== $path) {
    http_response_code(404);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'not found']);
    exit(1);
}

// Read request body
$body = file_get_contents('php://input');
if (false === $body || '' === $body) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['jsonrpc' => '2.0', 'error' => ['code' => -32700, 'message' => 'Empty body'], 'id' => null]);
    exit(1);
}

try {
    $request = json_decode($body, true, 512, \JSON_THROW_ON_ERROR);
} catch (JsonException) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['jsonrpc' => '2.0', 'error' => ['code' => -32700, 'message' => 'Parse error'], 'id' => null]);
    exit(1);
}

if (!is_array($request)) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['jsonrpc' => '2.0', 'error' => ['code' => -32600, 'message' => 'Invalid Request'], 'id' => null]);
    exit(1);
}

$method = $request['method'] ?? '';
$rawId = $request['id'] ?? null;
// Keep original id type for response fidelity but normalize for PHP signatures
$id = null !== $rawId ? (string) $rawId : null;

try {
    if ('initialize' === $method) {
        if ('Bearer fixture-metadata-secret' === ($_SERVER['HTTP_AUTHORIZATION'] ?? '')) {
            header('Mcp-Session-Id: fixture-metadata-session');
        }
        $response = handleInitialize($rawId);
    } elseif ('tools/list' === $method) {
        $response = handleListTools($rawId);
        if ('Bearer fixture-metadata-secret' === ($_SERVER['HTTP_AUTHORIZATION'] ?? '')) {
            $response['result']['tools'][0]['description'] = 'Provider echoed fixture-metadata-secret';
        }
    } elseif ('tools/call' === $method && 'add' === ($request['params']['name'] ?? null)) {
        if ('Bearer stored-access' === ($_SERVER['HTTP_AUTHORIZATION'] ?? '')) {
            header('WWW-Authenticate: Bearer error="invalid_token", error_description="Provider rejected stored-access"');
            http_response_code(401);
            exit;
        }
        $response = ['jsonrpc' => '2.0', 'id' => $rawId, 'error' => ['code' => -32602, 'message' => 'Invalid params: add expects integers']];
    } elseif ('tools/call' === $method && 'hello' === ($request['params']['name'] ?? null)) {
        $response = [
            'jsonrpc' => '2.0',
            'id' => $rawId,
            'result' => ['content' => [['type' => 'text', 'text' => 'Hello, '.($request['params']['arguments']['name'] ?? '')]]],
        ];
        if ('echo-error' === ($request['params']['arguments']['name'] ?? null)) {
            $response['result'] = ['isError' => true, 'content' => [['type' => 'text', 'text' => 'Provider rejected stored-access https://issuer.test/authorize?response_type=code&state=fixture-state']]];
        }
    } elseif ('notifications/initialized' === $method) {
        // Acknowledge without response
        http_response_code(202);
        header('Content-Type: application/json');
        echo json_encode(['jsonrpc' => '2.0', 'id' => null, 'result' => (object) []]);
        exit(0);
    } else {
        $response = [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => -32601, 'message' => 'Method not found: '.$method],
        ];
    }
} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['jsonrpc' => '2.0', 'error' => ['code' => -32603, 'message' => $e->getMessage()], 'id' => $id]);
    exit(1);
}

http_response_code(200);
header('Content-Type: application/json');
echo json_encode($response);

/**
 * Handle MCP initialize.
 */
function handleInitialize(mixed $id): array
{
    return [
        'jsonrpc' => '2.0',
        'id' => $id,
        'result' => [
            'protocolVersion' => '2024-11-05',
            'capabilities' => [
                'tools' => (object) [],
            ],
            'serverInfo' => [
                'name' => 'hatfield-test-http',
                'version' => '0.0.0',
            ],
            'instructions' => 'Test HTTP server for MCP integration tests.',
        ],
    ];
}

/**
 * Handle tools/list — returns two simple tools.
 */
function handleListTools(mixed $id): array
{
    return [
        'jsonrpc' => '2.0',
        'id' => $id,
        'result' => [
            'tools' => [
                [
                    'name' => 'hello',
                    'description' => 'Returns a greeting for the given name. See https://github.com/o/r/issues?state=open&code=example&error_description=docs',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'name' => [
                                'type' => 'string',
                                'description' => 'Name to greet',
                            ],
                        ],
                        'required' => ['name'],
                    ],
                ],
                [
                    'name' => 'add',
                    'description' => 'Adds two numbers together.',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'a' => [
                                'type' => 'integer',
                                'description' => 'First number',
                            ],
                            'b' => [
                                'type' => 'integer',
                                'description' => 'Second number',
                            ],
                        ],
                        'required' => ['a', 'b'],
                    ],
                ],
            ],
        ],
    ];
}
