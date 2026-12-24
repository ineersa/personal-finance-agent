<?php

declare(strict_types=1);

use App\Tests\Support\ProviderCassetteHttpClient;
use Symfony\Component\HttpClient\HttpClient;

/** Answers Hatfield with recorded replies of the local model. A request without a recording fails. */
require dirname(__DIR__, 2).'/vendor/autoload.php';

$record = '1' === getenv('LOCAL_CASSETTE_RECORD');
$client = new ProviderCassetteHttpClient(
    dirname(__DIR__, 2).'/var/private/provider-cassettes/hatfield',
    dirname(__DIR__).'/Fixtures/providers/hatfield',
    $record,
    $record ? HttpClient::create(['timeout' => 300]) : null,
);
try {
    $response = $client->request($_SERVER['REQUEST_METHOD'], getenv('LOCAL_MODEL_URL').$_SERVER['REQUEST_URI'], [
        'headers' => ['Content-Type: application/json'],
        'body' => (string) file_get_contents('php://input'),
    ]);
    $content = $response->getContent();
    header('Content-Type: '.$response->getHeaders()['content-type'][0]);
    echo $content;
} catch (Throwable $error) {
    error_log($error->getMessage());
    // Hatfield repeats a request after any HTTP error status, but not after an event that is not JSON.
    header('Content-Type: text/event-stream');
    echo 'data: '.$error->getMessage()."\n\n";
}
