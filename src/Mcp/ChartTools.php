<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Chat\ChartFiles;
use App\Entity\User;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Client;
use Mcp\Client\Transport\HttpTransport;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\ToolAnnotations;
use Nyholm\Psr7\Factory\Psr17Factory;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpClient\NativeHttpClient;
use Symfony\Component\HttpClient\Psr18Client;

final readonly class ChartTools
{
    public const string NAME = 'create_chart';
    public const string FILE = 'chart';
    public const string TITLE = 'title';
    public const string GUIDELINES = 'Create a chart when it materially helps answer the question. Calculate its values with SQL first; never invent them. The application shows the chart next to the tool call: do not emit HTML, images or chart links. If the tool returns an error, correct the call.';

    private const string ENDPOINT = 'http://charts:3737/mcp';
    private const string OUTPUT_TYPE = 'html';
    private const string THEME = 'dark';
    private const array COLORS = ['#b9edd1', '#94b9ef', '#d9b6ed', '#edcb94', '#edaaaa', '#92d4d4'];
    private const string DONUT = 'donut';
    private const array GENERATORS = ['bar' => 'generate_bar_chart', 'line' => 'generate_line_chart', 'area' => 'generate_area_chart', self::DONUT => 'generate_donut_chart'];

    public function __construct(private Security $security, private ChartFiles $files)
    {
    }

    public static function directory(User $owner): string
    {
        return 'hatfield-'.$owner->getId();
    }

    /**
     * @param list<array<string, scalar|null>> $data
     * @param list<string>                     $y
     *
     * @return array<string, string>
     */
    #[McpTool(name: self::NAME, description: 'Show an interactive chart to the owner. data is a list of flat records, x names the category or date field, y the numeric fields (a donut uses the first).', annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false))]
    public function create(
        #[Schema(enum: ['bar', 'line', 'area', 'donut'])] string $type,
        string $title,
        #[Schema(items: ['type' => 'object', 'additionalProperties' => ['type' => ['string', 'number', 'boolean', 'null']]], minItems: 1)] array $data,
        string $x,
        #[Schema(items: ['type' => 'string'], minItems: 1)] array $y,
        #[Schema(description: 'Set true when x holds dates (line and area charts).')] bool $xIsTime = false,
        #[Schema(description: 'Horizontal bars, for ranking categories.')] bool $horizontal = false,
        #[Schema(description: 'Names the bottom axis: the categories or dates, or the values of horizontal bars. Add the currency only when this axis shows the values.')] ?string $xAxisLabel = null,
        #[Schema(description: 'Names the side axis: the values, or the categories of horizontal bars. Add the currency only when this axis shows the values.')] ?string $yAxisLabel = null,
    ): array {
        $owner = $this->security->getUser();
        if (!$owner instanceof User) {
            throw new ToolCallException('Authenticate as the finance owner.');
        }
        $generator = self::GENERATORS[$type] ?? throw new ToolCallException('type: choose '.implode(', ', array_keys(self::GENERATORS)).'.');
        $fields = self::DONUT === $type ? ['label' => $x, 'value' => $y[0]] : ['x' => $x, 'y' => $y, 'xAxisLabel' => $xAxisLabel, 'yAxisLabel' => $yAxisLabel];
        if ($xIsTime && \in_array($type, ['line', 'area'], true)) {
            $fields['xIsTime'] = true;
        }
        if ($horizontal && 'bar' === $type) {
            $fields['orientation'] = 'horizontal';
        }
        $path = $this->files->outputPath();
        try {
            // Not the Amp client: it cannot suspend inside the Fiber the MCP SDK runs this tool in (ADR 0037).
            $factory = new Psr17Factory();
            $http = new Psr18Client(new NativeHttpClient(['timeout' => 15, 'max_duration' => 45, 'max_redirects' => 0]), $factory, $factory);
            $client = Client::builder()->setClientInfo('finance-charts', '1.0')->setInitTimeout(10)->setRequestTimeout(45)->setMaxRetries(0)->build();
            $client->connect(new HttpTransport(self::ENDPOINT, httpClient: $http, requestFactory: $factory, streamFactory: $factory));
            $result = $client->callTool($generator, [...self::keepBarLabelsOnOneLine([...array_filter($fields, static fn (mixed $value): bool => null !== $value), 'data' => $data]), 'title' => $title, 'theme' => self::THEME, 'colors' => self::COLORS, 'outputType' => self::OUTPUT_TYPE, 'outputPath' => $path]);
            if ($result->isError) {
                $text = implode("\n", array_map(static fn (TextContent $content): string => $content->text, array_filter($result->content, static fn (mixed $content): bool => $content instanceof TextContent)));
                throw new ToolCallException(str_replace($path, '[private chart output]', $text));
            }

            return [self::FILE => $this->files->retain(self::directory($owner), $path), self::TITLE => $title];
        } finally {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    /**
     * Unovis wraps long names on horizontal bars over the next row. Non-breaking spaces keep each on one line.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private static function keepBarLabelsOnOneLine(array $arguments): array
    {
        $field = $arguments['x'] ?? null;
        if ('horizontal' !== ($arguments['orientation'] ?? null) || !\is_string($field) || !\is_array($arguments['data'] ?? null)) {
            return $arguments;
        }
        foreach ($arguments['data'] as $index => $row) {
            if (\is_array($row) && \is_string($row[$field] ?? null)) {
                $arguments['data'][$index][$field] = str_replace(' ', "\u{A0}", $row[$field]);
            }
        }

        return $arguments;
    }
}
