<?php

declare(strict_types=1);

namespace App\Hatfield;

use App\Chat\Attachments;
use App\Entity\HatfieldChat;
use App\Entity\User;
use App\Repository\HatfieldChatRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;
use Twig\Extra\Markdown\MarkdownInterface;

use function Symfony\Component\String\u;

/**
 * Searches Hatfield's own files instead of an index. Bash in Hatfield's container can write them, so they are untrusted:
 * ripgrep follows no links, and a line counts only when it is an event with a question or an answer.
 */
final readonly class ConversationSearch
{
    /** The web container mounts Hatfield's volume read-only. */
    private const string SESSIONS = '/hatfield/project/.hatfield/sessions';
    private const string EVENTS = 'events.jsonl';
    private const string TYPE = 'type';
    private const string TEXT = 'text';
    private const string STARTED = 'run_started';
    private const string FOLLOWED_UP = 'agent_command_applied';
    private const string ANSWERED = 'llm_step_completed';
    private const string USER_ROLE = 'user';
    private const string BACKGROUND_COMPLETION = 'background_completion';
    /** Ripgrep refuses a backslash before any other character. */
    private const string REGEX_CHARACTERS = '\\.+*?()|[]{}^$';
    private const int TIMEOUT = 10;
    private const int NOTHING_FOUND = 1;
    private const int SNIPPET_BEFORE = 60;
    private const int SNIPPET_LENGTH = 200;

    public function __construct(private HatfieldChatRepository $chats, #[Autowire(service: 'twig.markdown.default')] private MarkdownInterface $markdown)
    {
    }

    /**
     * Finds chats with a title, question or answer that contains every word.
     *
     * @return list<array{id: string, label: string, snippet: string}> newest first
     */
    public function search(User $owner, string $query, int $limit): array
    {
        $words = array_map(strval(...), u($query)->collapseWhitespace()->split(' '));
        if ([''] === $words) {
            return [];
        }
        $chats = $this->chats->findBy(['user' => $owner], ['id' => 'DESC']);
        $snippets = $this->snippets(array_filter(array_map(static fn (HatfieldChat $chat): ?string => $chat->sessionId, $chats), is_string(...)), $words);
        $results = [];
        foreach ($chats as $chat) {
            $snippet = $snippets[$chat->sessionId ?? ''] ?? null;
            if (null === $snippet && !self::matches($chat->title, $words)) {
                continue;
            }
            $results[] = ['id' => $chat->id, 'label' => $chat->title, 'snippet' => $snippet ?? ''];
            if (\count($results) === $limit) {
                break;
            }
        }

        return $results;
    }

    /**
     * @param array<string>          $sessions
     * @param non-empty-list<string> $words
     *
     * @return array<string, string> the first match of each session
     */
    private function snippets(array $sessions, array $words): array
    {
        $files = [];
        foreach ($sessions as $session) {
            if (ctype_digit($session)) {
                array_push($files, '--glob', '/'.$session.'/'.self::EVENTS);
            }
        }
        if ([] === $files || !is_dir(self::SESSIONS)) {
            return [];
        }
        $longest = array_reduce($words, static fn (string $longest, string $word): string => mb_strlen($word) > mb_strlen($longest) ? $word : $longest, '');
        $pattern = '"'.self::TYPE.'":"(?:'.implode('|', [self::STARTED, self::FOLLOWED_UP, self::ANSWERED]).')",.*'.self::pattern($longest);
        $process = new Process(['rg', '--no-config', '--no-ignore', '--with-filename', '--null', '--no-line-number', '--color=never', ...$files, '--regexp', $pattern, '.'], self::SESSIONS, timeout: self::TIMEOUT);
        $process->start();
        $snippets = [];
        $rest = '';
        foreach ($process->getIterator(Process::ITER_SKIP_ERR) as $output) {
            $lines = explode("\n", $rest.$output);
            $rest = array_pop($lines);
            foreach ($lines as $line) {
                [$file, $event] = explode("\0", $line, 2) + [1 => ''];
                $session = basename(\dirname($file));
                if (isset($snippets[$session])) {
                    continue;
                }
                $event = json_decode($event, true);
                foreach (self::messages($event) as $text) {
                    if (self::matches($text, $words)) {
                        if (self::ANSWERED === $event[self::TYPE]) {
                            $text = html_entity_decode(strip_tags($this->markdown->convert($text)));
                        }
                        $snippets[$session] = self::snippet($text, $longest);
                        break;
                    }
                }
            }
        }
        if (!\in_array($process->getExitCode(), [0, self::NOTHING_FOUND], true)) {
            throw new ProcessFailedException($process);
        }

        return $snippets;
    }

    /** Hatfield writes JSON with escaped characters, so each character is matched in both cases as it is written there. */
    private static function pattern(string $word): string
    {
        return implode('', array_map(static function (string $character): string {
            $variants = array_unique([mb_strtolower($character), mb_strtoupper($character)]);

            return '(?:'.implode('|', array_map(static fn (string $variant): string => addcslashes(substr((string) json_encode($variant), 1, -1), self::REGEX_CHARACTERS), $variants)).')';
        }, mb_str_split($word)));
    }

    /** @return list<string> what the owner wrote and what the assistant answered */
    private static function messages(mixed $event): array
    {
        $payload = \is_array($event) ? ($event['payload'] ?? null) : null;
        if (!\is_array($payload)) {
            return [];
        }
        $messages = match ($event[self::TYPE] ?? null) {
            self::STARTED => array_filter(self::list($payload['payload']['messages'] ?? null), static fn (mixed $message): bool => self::USER_ROLE === ($message['role'] ?? null)),
            // Hatfield also reports the end of a background command in the user's name.
            self::FOLLOWED_UP => self::USER_ROLE === ($payload['message']['role'] ?? null) && !isset($payload['message']['metadata'][self::BACKGROUND_COMPLETION]) ? [$payload['message']] : [],
            self::ANSWERED => [$payload['assistant_message'] ?? null],
            default => [],
        };
        $texts = [];
        foreach ($messages as $message) {
            foreach (self::list($message['content'] ?? null) as $part) {
                if (self::TEXT === ($part[self::TYPE] ?? null) && \is_string($part[self::TEXT] ?? null)) {
                    $texts[] = Attachments::plain($part[self::TEXT]);
                }
            }
        }

        return $texts;
    }

    /** @return array<mixed> */
    private static function list(mixed $value): array
    {
        return \is_array($value) ? $value : [];
    }

    /** @param list<string> $words */
    private static function matches(string $text, array $words): bool
    {
        return array_all($words, static fn (string $word): bool => false !== mb_stripos($text, $word));
    }

    private static function snippet(string $text, string $word): string
    {
        $text = u($text)->collapseWhitespace()->toString();
        $start = max(0, (int) mb_stripos($text, $word) - self::SNIPPET_BEFORE);
        if ($start > 0) {
            $start = (int) mb_strpos($text, ' ', $start) + 1;
        }

        return ($start > 0 ? '… ' : '').mb_strimwidth(mb_substr($text, $start), 0, self::SNIPPET_LENGTH, '…');
    }
}
