<?php

declare(strict_types=1);

namespace App\Tests\Local;

use App\Tests\Support\FinanceNetworkBrowserTest;

/** Run on the isolated local-model stack, not the default ChatGPT configuration. */
final class LocalModelTest extends FinanceNetworkBrowserTest
{
    public function testChatAndPdf(): void
    {
        $this->login();
        $page = $this->visit('/home/chat');
        $page->getByLabel('Your message')->fill('Show September 2026 spending by category for Maple Harbour Rewards Visa · 4826 in CAD as a horizontal bar chart, excluding card repayments. Briefly summarize the biggest expenses.');
        $page->getByRole('button', ['name' => 'Send message'])->click();
        $page->waitForURL('**/home/chat?conversation=*');
        $this->createdArtifactUrl = $page->url();
        $page->locator('.chat-answer[data-chat-saved]')->waitFor(['timeout' => 180000]);
        self::assertTrue($page->locator('.chat-chart-panel iframe')->first()->isVisible());
        $this->deleteCreatedChat();

        // Print the canonical CSV as a PDF so interpretation uses the same Jev recordings.
        $csv = file(\dirname(__DIR__, 2).'/resources/demo-statements/chequing/2026-10.csv', \FILE_IGNORE_NEW_LINES);
        $html = '<style>td,th {padding:6px;text-align:left;font:13px sans-serif}</style><h2>CAD chequing</h2><table><tr><th>Date</th><th>Description</th><th>Debit</th><th>Credit</th></tr>';
        foreach ($csv as $line) {
            $html .= '<tr><td>'.implode('</td><td>', array_map(htmlspecialchars(...), str_getcsv($line, escape: ''))).'</td></tr>';
        }
        $page->goto('about:blank');
        $page->setContent($html.'</table>');
        $path = $page->pdf(sys_get_temp_dir().'/'.bin2hex(random_bytes(12)).'.pdf');
        try {
            $this->visit('/home/statement-upload');
            $page->getByLabel('Source', ['exact' => true])->selectOption(['label' => 'Maple Harbour Chequing · 7318']);
            $page->getByLabel('Statement file', ['exact' => true])->setInputFiles($path);
            $page->getByRole('checkbox')->check();
            $page->getByRole('button', ['name' => 'Upload and prepare drafts'])->click();
            $page->waitForURL('**/home/statement-processing/*');
        } finally {
            unlink($path);
        }
        $this->createdArtifactUrl = $page->url();
        $page->locator('[data-processing-status]:is([data-status="completed"],[data-status="failed"])')->waitFor(['timeout' => 180000]);
        self::assertSame(\count($csv), $page->locator('[data-draft-results] tbody tr')->count());
        $this->deleteRecord($this->url.'/home/statement/'.basename($this->createdArtifactUrl));
        $this->createdArtifactUrl = null;
    }
}
