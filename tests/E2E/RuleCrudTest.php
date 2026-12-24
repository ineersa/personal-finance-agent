<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Tests\Support\FinanceNetworkBrowserTest;

final class RuleCrudTest extends FinanceNetworkBrowserTest
{
    private const string SOURCE = 'Maple Harbour Chequing · 7318';

    public function testCreateEditViewAndDeleteRule(): void
    {
        $this->login();
        $suffix = bin2hex(random_bytes(6));
        $text = 'QTX '.$suffix.' is my rent.';
        $editedText = 'QTX '.$suffix.' is a transfer to my savings.';
        $page = $this->visit('/home/rule/new');
        $page->getByLabel('Rule', ['exact' => true])->fill($text);
        $page->getByRole('button', ['name' => 'Create', 'exact' => true])->click();
        $page = $this->visit('/home/rule?query='.$suffix);
        $row = $page->locator('tbody tr')->filter(['hasText' => $text]);
        $editUrl = $row->locator('a.action-edit')->getAttribute('href');
        $detailUrl = $row->locator('a.action-detail')->getAttribute('href');
        try {
            $page->goto($editUrl);
            $page->getByLabel('Rule', ['exact' => true])->fill($editedText);
            $page->getByLabel('Source', ['exact' => true])->selectOption(['label' => self::SOURCE]);
            $page->getByRole('button', ['name' => 'Save changes', 'exact' => true])->click();
            $page->goto($detailUrl);
            $this->assertPageContains($editedText);
            $this->assertPageContains(self::SOURCE);
        } finally {
            $this->deleteRecord($detailUrl);
        }
        $page = $this->visit('/home/rule?query='.$suffix);
        self::assertStringNotContainsString($suffix, $page->locator('tbody')->textContent());
    }
}
