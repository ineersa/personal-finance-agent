<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Entity\User;
use App\Finance\Sql\ReadOnlyQuery;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use Symfony\Bundle\SecurityBundle\Security;

final readonly class ExportTools
{
    public const string NAME = 'export_sql';

    /** The app writes this volume; Hatfield mounts it read-only at the same path. */
    private const string DIRECTORY = '/exports';
    private const int MAX_ROWS = 20000;
    private const int MAX_BYTES = 16 * 1024 * 1024;
    private const int LIFETIME = 86400;

    public function __construct(private Security $security, private ReadOnlyQuery $query)
    {
    }

    /** @return array{path: string, columns: list<string>, rows: int} */
    #[McpTool(name: self::NAME, description: 'Save the result of one read-only SELECT (same rules as read_sql) as a CSV file for a script, up to 20000 rows. Returns its path, columns and row count, not the data. The file is read-only and temporary: export again if it is gone. NULL becomes an empty field.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function export(string $sql): array
    {
        $owner = $this->security->getUser();
        if (!$owner instanceof User) {
            throw new ToolCallException('Authenticate as the finance owner.');
        }
        if (!is_dir(self::DIRECTORY)) {
            throw new ToolCallException('Exports are available only in the chat.');
        }
        try {
            $result = $this->query->execute($owner, $sql, self::MAX_ROWS, self::MAX_BYTES);
        } catch (\Exception $error) {
            throw new ToolCallException($error->getMessage());
        }
        if ($result['truncated']) {
            throw new ToolCallException('The result has more than '.self::MAX_ROWS.' rows. Filter or aggregate it.');
        }
        $exports = glob(self::DIRECTORY.'/*.csv');
        foreach (false === $exports ? [] : $exports as $old) {
            if (filemtime($old) < time() - self::LIFETIME) {
                @unlink($old);
            }
        }
        $path = self::DIRECTORY.'/'.bin2hex(random_bytes(8)).'.csv';
        $file = new \SplFileObject($path, 'x');
        foreach ([$result['columns'], ...$result['rows']] as $row) {
            $file->fputcsv($row, escape: '', eol: "\n");
        }

        return ['path' => $path, 'columns' => $result['columns'], 'rows' => \count($result['rows'])];
    }
}
