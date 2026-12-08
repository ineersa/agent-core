<?php

declare(strict_types=1);

/*
 * The model check of `castor test:acp-live`, in a process of its own.
 *
 * Inside the Castor phar the Symfony HttpClient of this project cannot be loaded: the phar carries a copy of its
 * own whose classes are already there. So the task runs this file as a child, with the autoloader of the project
 * and nothing else, and repeats what it says.
 *
 * Usage: php .castor/acp-live-probe.php <the private connection file of the run>
 */

use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Yaml\Yaml;

require __DIR__.'/../vendor/autoload.php';

$connectionFile = $argv[1] ?? null;
if (!is_string($connectionFile) || !is_file($connectionFile)) {
    fwrite(\STDERR, "The model probe needs the private connection file of the run.\n");
    exit(2);
}

/** @var array<string, mixed> $connection */
$connection = Yaml::parseFile($connectionFile);
$baseUrl = $connection['base_url'] ?? null;
if (!is_string($baseUrl) || '' === $baseUrl) {
    fwrite(\STDERR, "The connection file of the run names no base_url.\n");
    exit(2);
}

$url = rtrim($baseUrl, '/').'/chat/completions';
$headers = ['Content-Type: application/json', 'Accept: application/json'];
$apiKey = $connection['api_key'] ?? null;
if (is_string($apiKey) && '' !== $apiKey) {
    $headers[] = 'Authorization: Bearer '.$apiKey;
}

// Without following a redirect: the key goes to the endpoint the operator named and nowhere else.
$client = HttpClient::create(['headers' => $headers, 'max_redirects' => 0]);

try {
    // Once: this client does not retry. Under a safety cap, as an endpoint that answers does so at once.
    $response = $client->request('POST', $url, [
        'json' => ['model' => 'flash', 'messages' => [['role' => 'user', 'content' => 'Say hi.']], 'max_tokens' => 1],
        'max_duration' => 60,
    ]);
    $status = $response->getStatusCode();
    $body = $response->getContent(false);
} catch (TransportException $e) {
    echo 'The model did not answer at '.$url.': '.$e->getMessage()."\n";
    exit(1);
}

if (200 !== $status) {
    echo 'The model did not answer at '.$url.': HTTP '.$status.' '.$body."\n";
    exit(1);
}

echo 'The model answered at '.$url.".\n";
