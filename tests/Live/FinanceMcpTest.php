<?php

declare(strict_types=1);

namespace App\Tests\Live;

use App\Enum\InstrumentKind;
use App\Enum\ProcessingStatus;
use App\Enum\RecurrenceKind;
use App\Enum\TransactionMeaning;
use App\Tests\Support\FinanceNetworkBrowserTest;
use Mcp\Client;
use Mcp\Client\Transport\HttpTransport;
use Mcp\Exception\RequestException;
use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Schema\JsonRpc\Error;
use Nyholm\Psr7\Response;
use Playwright\API\APIRequestContextInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final class FinanceMcpTest extends FinanceNetworkBrowserTest
{
    public function testImportAndCategorizeThroughMcp(): void
    {
        $this->login();
        $this->deleteLeftImports();
        $this->deleteLeftRecords('category', 'MCP category ', 'MCP category ');
        $this->deleteLeftRecords('source', 'MCP account ', 'MCP account ');
        $http = new class($this->page->context()->request()) implements ClientInterface {
            public function __construct(private APIRequestContextInterface $context)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $headers = [];
                foreach (array_keys($request->getHeaders()) as $name) {
                    $headers[$name] = $request->getHeaderLine($name);
                }
                $response = $this->context->fetch((string) $request->getUri(), [
                    'method' => $request->getMethod(),
                    'headers' => $headers,
                    'data' => (string) $request->getBody(),
                ]);

                return new Response($response->status(), $response->headers(), $response->body());
            }
        };
        // The API context runs outside Chromium's host-resolver rules. Route via the same proxy.
        $host = parse_url($this->url, \PHP_URL_HOST);
        $headers = ['Host' => $host, 'Authorization' => 'Bearer browser-'.explode('.', $host)[0]];
        $client = Client::builder()->setClientInfo('finance-browser', '1')->setProtocolVersion(ProtocolVersion::latestHandshake())->build();
        $client->connect(new HttpTransport('http://'.getenv('FINANCE_PROXY_IP').'/mcp', $headers, $http));
        $tools = $client->listTools()->tools;
        $descriptions = array_column($tools, 'description', 'name');
        $schemas = array_column($tools, 'inputSchema', 'name');
        foreach (['edit_transaction', 'set_transaction_classification'] as $name) {
            $properties = $schemas[$name]['properties'];
            self::assertSame(['type' => 'string', 'enum' => array_column(TransactionMeaning::cases(), 'value')], $properties['meaning']);
            self::assertSame(['type' => 'string', 'enum' => array_column(RecurrenceKind::cases(), 'value')], $properties['recurrence']);
        }
        self::assertArrayHasKey('upload_statement', $descriptions);
        $call = static function (string $name, array $arguments) use ($client): array {
            $result = $client->callTool($name, $arguments);
            self::assertFalse($result->isError, $result->isError ? $result->content[0]->text : $name);

            return $result->structuredContent;
        };

        // The structure is written by hand, so a renamed column must show here.
        self::assertSame(6, preg_match_all('/^(\w+)\(([\w, ]+)\)/m', $descriptions['read_sql'], $tables, \PREG_SET_ORDER));
        foreach ($tables as [, $table, $columns]) {
            self::assertSame(explode(', ', $columns), $call('read_sql', ['sql' => 'SELECT '.$columns.' FROM "'.$table.'" LIMIT 0'])['columns']);
        }

        $suffix = bin2hex(random_bytes(5));
        $source = $call('create_source', ['name' => 'MCP account '.$suffix, 'currency' => 'CAD', 'instrumentKind' => InstrumentKind::BankAccount->value]);
        $statement = $call('upload_statement', ['sourceId' => $source['id'], 'path' => 'chequing/2026-10.csv']);
        self::assertNotEmpty($statement['id']);
        $this->visit('/home/statement-processing/'.$statement['id']);
        $this->page->locator('[data-processing-status]:is([data-status="completed"],[data-status="failed"])')->waitFor(['timeout' => 120000]);
        $status = $call('list_statements', ['statementId' => $statement['id']])['statements'][0];
        self::assertSame(ProcessingStatus::Completed->value, $status['status'], $status['error'] ?? '');
        $drafts = $call('search_transactions', ['statementId' => $statement['id'], 'drafts' => true]);
        self::assertFalse($drafts['truncated']);
        $ids = array_column($drafts['transactions'], 'id');
        self::assertNotEmpty($ids);
        $draft = $drafts['transactions'][0];
        $readDraft = ['sql' => 'SELECT meaning, recurrence, is_draft FROM financial_transaction WHERE id = '.$ids[0]];
        try {
            $client->callTool('edit_transaction', ['transactionId' => $ids[0], 'meaning' => null, 'recurrence' => null]);
            self::fail('Explicit null classifications must not be accepted as an edit.');
        } catch (RequestException $error) {
            self::assertSame(Error::INVALID_PARAMS, $error->getCode());
        }
        self::assertSame([[$draft['meaning'], $draft['recurrence'], 1]], $call('read_sql', $readDraft)['rows']);
        $expense = TransactionMeaning::Expense->value;
        $bill = RecurrenceKind::RecurringBill->value;
        $edited = $call('edit_transaction', ['transactionId' => $ids[0], 'meaning' => $expense, 'recurrence' => $bill]);
        self::assertSame([$expense, $bill], [$edited['meaning'], $edited['recurrence']]);
        self::assertSame([[$expense, $bill, 1]], $call('read_sql', $readDraft)['rows']);
        self::assertSame(\count($ids), $call('approve_statement', ['statementId' => $statement['id']])['approved']);
        $pair = [$ids[0], $ids[1]];
        $read = ['sql' => 'SELECT meaning, recurrence, is_draft FROM financial_transaction WHERE id IN ('.implode(',', $pair).') ORDER BY id'];
        $refund = TransactionMeaning::Refund->value;
        $once = RecurrenceKind::NonRecurring->value;
        self::assertSame(2, $call('set_transaction_classification', ['transactionIds' => $pair, 'meaning' => $refund, 'recurrence' => $once])['changed']);
        self::assertSame([[$refund, $once, 0], [$refund, $once, 0]], $call('read_sql', $read)['rows']);
        self::assertSame(2, $call('set_transaction_classification', ['transactionIds' => $pair, 'recurrence' => $bill])['changed']);
        self::assertSame([[$refund, $bill, 0], [$refund, $bill, 0]], $call('read_sql', $read)['rows']);

        // Create only after classification so the canonical Jev category options stay unchanged.
        $category = $call('create_category', ['name' => 'MCP category '.$suffix]);
        self::assertSame(\count($ids), $call('set_transaction_category', ['transactionIds' => $ids, 'categoryId' => $category['id']])['changed']);
        $client->disconnect();
        $this->visit('/home/transaction/'.$ids[0]);
        $this->assertPageContains($source['name']);
        $this->assertPageContains($category['name']);
        $this->deleteRecord($this->url.'/home/statement/'.$statement['id']);
        $this->deleteRecord($this->url.'/home/category/'.$category['id']);
        $this->deleteRecord($this->url.'/home/source/'.$source['id']);
    }
}
