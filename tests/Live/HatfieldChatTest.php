<?php

declare(strict_types=1);

namespace App\Tests\Live;

use App\Enum\Direction;
use App\Enum\TransactionMeaning;
use App\Finance\Entity\Category;
use App\Tests\Support\FinanceNetworkBrowserTest;
use Symfony\Component\Yaml\Yaml;

final class HatfieldChatTest extends FinanceNetworkBrowserTest
{
    /** Recorded answers name files by a path with the chat's ID, so it is the same in every run. A free ID is a new chat. */
    private const string CHAT = '/home/chat/01900000-0000-7000-8000-000000000060';
    private const string QUESTION = 'Show my September 2026 spending by category for Maple Harbour Rewards Visa · 4826 in CAD as a horizontal bar chart with every category, excluding card repayments. Briefly summarize the biggest expenses.';
    private const string FOLLOW_UP = 'Which category in that chart was the largest?';
    private const string ATTACHED = '2026-10.csv';
    private const string ABOUT_ATTACHED = 'What is the largest withdrawal in this file? Do not import it.';
    private const string IMAGE_QUESTION = 'Only from the picture: what is the total?';
    private const string IMAGE_TOTAL = '41.87';
    private const string REPORT_QUESTION = 'Make a short PDF report of the spending in that chart.';
    /** The page says here that a reply failed. */
    private const string FAILED = '[id^="hatfield-notice-"]:not(:empty)';

    public function testChartReloadFollowUpAndAttachments(): void
    {
        $this->login();
        $this->deleteChat(); // A run that was killed can have left it.
        try {
            $this->converse();
        } finally {
            $this->deleteChat();
        }
    }

    private function converse(): void
    {
        $page = $this->visit(self::CHAT);
        $this->ask(self::QUESTION);
        $thinking = $page->locator('.chat-thinking')->first();
        $thinking->waitFor();
        self::assertNull($thinking->getAttribute('open'));
        $thinking->locator('summary')->press('Enter');
        $page->locator('.chat-chart-link, '.self::FAILED)->first()->waitFor(['timeout' => 120000]);
        $page->locator('[data-chat-send]:not([disabled])')->waitFor(['timeout' => 120000]);
        self::assertSame(0, $page->locator(self::FAILED)->count(), 'The reply failed. If a recording is missing, the log of the model service names it.');
        self::assertTrue($thinking->locator('pre')->isVisible());
        self::assertTrue('' !== trim((string) $thinking->locator('pre')->textContent()));
        $src = (string) $page->locator('.chat-chart-panel iframe')->getAttribute('src');
        $page->frameLocator('.chat-chart-panel iframe')->locator('svg path[class$="-bar"]')->first()->waitFor();

        $tool = $page->locator('.chat-tool')->filter(['hasText' => 'Create chart']);
        self::assertSame('Finished', $tool->locator('.chat-tool-status')->textContent());
        $arguments = json_decode((string) $tool->locator('pre')->first()->textContent(), true, flags: \JSON_THROW_ON_ERROR);
        $actual = [];
        foreach ($arguments['data'] as $row) {
            $actual[$row[$arguments['x']]] = (int) round((float) $row[$arguments['y'][0]] * 100);
        }
        arsort($actual);
        $expected = self::expectedSpending();
        self::assertEquals($expected, $actual, 'The chart must show the canonical purchases, without repayments.');

        $page->reload();
        $page->getByText(self::QUESTION, ['exact' => true])->waitFor();
        $page->locator('.chat-chart-link')->waitFor();
        $thinking->waitFor();
        self::assertNull($thinking->getAttribute('open'));
        self::assertSame($src, $page->locator('.chat-chart-panel iframe')->getAttribute('src'));

        $page->locator('[data-chat-send]:not([disabled])')->waitFor();
        self::assertMatchesRegularExpression('/^[1-9][\d,]* of 262,144 tokens of context used$/', (string) $page->locator('.chat-usage [title]')->getAttribute('title'));
        $this->ask(self::FOLLOW_UP);
        $page->locator('.chat-question ~ .chat-question ~ .chat-reply:not([hidden]), '.self::FAILED)->last()->waitFor(['timeout' => 120000]);
        $page->locator('[data-chat-send]:not([disabled])')->waitFor(['timeout' => 120000]);
        self::assertSame(0, $page->locator(self::FAILED)->count(), 'The reply failed. If a recording is missing, the log of the model service names it.');
        self::assertStringContainsString((string) array_key_first($expected), $page->locator('.chat-reply:not([hidden])')->last()->textContent());

        $page->locator('.chat-composer input[type="file"]')->setInputFiles(\dirname(__DIR__, 2).'/resources/demo-statements/chequing/'.self::ATTACHED);
        $page->locator('.chat-composer .chat-file')->getByText(self::ATTACHED, ['exact' => true])->waitFor();
        $this->ask(self::ABOUT_ATTACHED);
        $page->locator('.chat-question .chat-file')->getByText(self::ATTACHED, ['exact' => true])->waitFor();
        self::assertSame(0, $page->locator('.chat-composer .chat-file')->count(), 'The message box must be empty again.');
        $page->locator('.chat-reply:not([hidden]):has-text("1,480"), '.self::FAILED)->last()->waitFor(['timeout' => 120000]);
        $page->locator('[data-chat-send]:not([disabled])')->waitFor(['timeout' => 120000]);
        self::assertSame(0, $page->locator(self::FAILED)->count(), 'The reply failed. If a recording is missing, the log of the model service names it.');

        $question = $page->getByLabel('Your message', ['exact' => true]);
        $question->fill(self::IMAGE_QUESTION.' ');
        $this->pasteImage('Total '.self::IMAGE_TOTAL);
        $page->locator('.chat-composer .chat-images img')->waitFor();
        self::assertSame(self::IMAGE_QUESTION.' [Image #1]', $question->inputValue());
        $page->getByRole('button', ['name' => 'Send message'])->click();
        $page->locator('.chat-question img')->waitFor();
        $page->locator('.chat-question:has(img) ~ .chat-reply:not([hidden]), '.self::FAILED)->last()->waitFor(['timeout' => 120000]);
        $page->locator('[data-chat-send]:not([disabled])')->waitFor(['timeout' => 120000]);
        self::assertSame(0, $page->locator(self::FAILED)->count(), 'The reply failed. If a recording is missing, the log of the model service names it.');
        self::assertStringContainsString(self::IMAGE_TOTAL, $page->locator('.chat-reply:not([hidden])')->last()->textContent());

        $this->ask(self::REPORT_QUESTION);
        $page->locator('.chat-report, '.self::FAILED)->last()->waitFor(['timeout' => 120000]);
        $page->locator('[data-chat-send]:not([disabled])')->waitFor(['timeout' => 120000]);
        self::assertSame(0, $page->locator(self::FAILED)->count(), 'The reply failed. If a recording is missing, the log of the model service names it.');

        $page->reload();
        $page->locator('.chat-report')->waitFor();
        $download = $page->locator('.chat-report a')->evaluate('async link => { const response = await fetch(link.href); return {type: response.headers.get("content-type"), start: (await response.text()).slice(0, 5)}; }');
        self::assertSame(['type' => 'application/pdf', 'start' => '%PDF-'], $download);
        $page->locator('.chat-question .chat-file')->getByText(self::ATTACHED, ['exact' => true])->waitFor();
        $page->locator('.chat-question img')->waitFor();
        self::assertGreaterThan(0, $page->locator('.chat-question img')->evaluate('image => image.decode().then(() => image.naturalWidth)'));
        $page->locator('[data-chat-send]:not([disabled])')->waitFor();
    }

    private function deleteChat(): void
    {
        $page = $this->visit(self::CHAT);
        if (0 !== $page->locator('#chat-navigation-row-'.basename(self::CHAT))->count()) {
            $this->createdArtifactUrl = $page->url();
            $this->deleteCreatedChat();
        }
    }

    private function ask(string $question): void
    {
        $this->page->getByLabel('Your message', ['exact' => true])->fill($question);
        $this->page->getByRole('button', ['name' => 'Send message'])->click();
        $this->page->locator('.chat-question')->getByText($question, ['exact' => true])->waitFor();
    }

    private function pasteImage(string $text): void
    {
        $this->page->context()->grantPermissions(['clipboard-read', 'clipboard-write']);
        $this->page->evaluate(<<<'JS'
            async text => {
                const canvas = new OffscreenCanvas(400, 120);
                const context = canvas.getContext('2d');
                context.fillStyle = 'white';
                context.fillRect(0, 0, 400, 120);
                context.fillStyle = 'black';
                context.font = '48px sans-serif';
                context.fillText(text, 20, 76);
                await navigator.clipboard.write([new ClipboardItem({ 'image/png': await canvas.convertToBlob() })]);
            }
            JS, $text);
        $this->page->getByLabel('Your message', ['exact' => true])->press('Control+V');
    }

    /** @return array<string, int> cents by category, largest first */
    private static function expectedSpending(): array
    {
        $manifest = json_decode((string) file_get_contents(\dirname(__DIR__, 2).'/resources/demo-statements/expected.json'), true, flags: \JSON_THROW_ON_ERROR);
        $statement = array_find($manifest['statements'], static fn (array $entry): bool => 'credit/2026-09.csv' === $entry['file']);
        self::assertNotNull($statement);
        $categories = Yaml::parseFile(\dirname(__DIR__, 2).'/fixtures/category.yaml')[Category::class];
        $expected = [];
        foreach ($statement['rows'] as $row) {
            if (strtolower(Direction::Debit->value) === $row['direction'] && TransactionMeaning::Expense->value === $row['meaning']) {
                $name = $categories[$row['category']]['__construct'][0];
                $expected[$name] = ($expected[$name] ?? 0) + (int) round((float) $row['amount'] * 100);
            }
        }
        arsort($expected);

        return $expected;
    }
}
