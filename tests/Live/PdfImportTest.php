<?php

declare(strict_types=1);

namespace App\Tests\Live;

use App\Tests\Support\FinanceNetworkBrowserTest;

final class PdfImportTest extends FinanceNetworkBrowserTest
{
    public function testImportPdfWithTheLocalModel(): void
    {
        $this->login();
        $page = $this->page;
        // Print the canonical CSV as a PDF so interpretation uses the same Jev recordings.
        $csv = file(\dirname(__DIR__, 2).'/resources/demo-statements/chequing/2026-10.csv', \FILE_IGNORE_NEW_LINES);
        $html = '<style>td,th {padding:6px;text-align:left;font:13px sans-serif}</style><h2>CAD chequing</h2><table><tr><th>Date</th><th>Description</th><th>Debit</th><th>Credit</th></tr>';
        foreach ($csv as $line) {
            $html .= '<tr><td>'.implode('</td><td>', array_map(htmlspecialchars(...), str_getcsv($line, escape: ''))).'</td></tr>';
        }
        // A visible browser spaces letters differently, so its page image would not match the recording.
        $printer = $this->client->chromium()->withHeadless()->launch();
        $print = $printer->newPage();
        $print->setContent($html.'</table>');
        $path = $print->pdf(sys_get_temp_dir().'/'.bin2hex(random_bytes(12)).'.pdf');
        $printer->close();
        try {
            $this->visit('/home/statement-upload');
            $page->getByLabel('Source', ['exact' => true])->selectOption(['label' => 'Maple Harbour Chequing · 7318']);
            $page->getByLabel('Statement file', ['exact' => true])->setInputFiles($path);
            $page->getByRole('button', ['name' => 'Upload and prepare drafts'])->click();
            $page->waitForURL('**/home/statement-processing/*');
        } finally {
            unlink($path);
        }
        $this->createdArtifactUrl = $page->url();
        $page->locator('[data-processing-status]:is([data-status="completed"],[data-status="failed"])')->waitFor(['timeout' => 180000]);
        $page->getByRole('link', ['name' => 'View drafts'])->click();
        self::assertSame(\count($csv), $page->locator('tbody tr[data-id]')->count());
        $this->deleteRecord($this->url.'/home/statement/'.basename($this->createdArtifactUrl));
        $this->createdArtifactUrl = null;
    }
}
