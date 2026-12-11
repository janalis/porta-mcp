<?php

declare(strict_types=1);

namespace Porta\McpPlugin\Ide;

use Porta\Editor\DiskText;
use Porta\Event\ChangeProposed;
use Porta\McpPlugin\Server\TextBlocks;
use Porta\McpPlugin\Tools\Presence;
use Porta\Overlay\State\ToastSeverity;
use Porta\Plugin\Api\PluginApi;
use Porta\Plugin\Api\ToolCaller;
use Porta\Support\Files;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;

/**
 * Claude Code's `openDiff`: the CLI proposes a file's new text and WAITS for
 * the user to take it or leave it.
 *
 * Porta shows the proposal where the user reads code: in the file itself,
 * brought forward, the changed lines replaced as one edit, the caret on the
 * first of them — and asks. Accept answers `FILE_SAVED` and the text as it
 * now stands, with whatever the user touched up first; reject puts the old
 * text back and answers `DIFF_REJECTED`. The answers are the ones the CLI
 * reads from VS Code, block by block. Accept does not save: the CLI writes
 * the file itself, and refuses to if it changed since Claude read it — the
 * buffer, holding exactly what is written, then reads as saved. A new file
 * is made empty on disk to be shown, and unmade on accept for the same reason.
 *
 * One proposal is shown at a time; the others wait their turn, in the order
 * they came, whichever Claude session sent them — none is answered "rejected"
 * unless the user rejected it. The one after a kept change to the same file
 * waits for the CLI's write to land, briefly: shown over the unwritten text,
 * the write would read as someone else's change under the user's edits.
 *
 * A file with unsaved edits here is not the text the CLI proposed against,
 * so its proposal is turned down when its turn comes rather than laid over
 * the user's work. The question can be dismissed; {@see review()} asks it
 * again. A session's new proposal under a tab of its own that waits
 * replaces it — rejected, as the client going and its `closeAllDiffTabs`
 * reject what it proposed.
 *
 * The proposal is an agent's edit like any other: {@see Presence} keeps the
 * file as it was for local history and shows the agent at the change.
 */
final class DiffReview
{
    /** The dock list the change is spelled out in: what goes, what comes, around it. */
    public const string LIST = 'claude-proposal';

    /** Where the waiting proposal is announced, replaced by its outcome. */
    private const string SLOT = 'mcp.proposal';

    /** Unchanged lines shown before and after the change, for where it is. */
    private const int CONTEXT = 2;

    /** How long the next proposal for a file waits for the CLI to write the change kept before it, in seconds. */
    private const float SETTLE = 5.0;

    /**
     * Every proposal not yet answered, in the order they came: the first may
     * be shown — what it changed with it — the rest wait their turn.
     *
     * @var array<int, array{asked: string, real: string, tab: string, sent: string, proposed: string, fetched: bool, caller: ToolCaller, suspension: Suspension<TextBlocks>, shown: array{path: string, original: string, created: bool, copy: string|null}|null}>
     */
    private array $queue = [];

    /** The last proposal's number: each is told apart by its own, a tab name being the session's to reuse. */
    private int $arrivals = 0;

    /** @var array<string, string> path => the text a kept change left in its tab: not the user's unsaved edits, for the next proposal */
    private array $kept = [];

    /** The watcher that waits for a kept change to be written before the next proposal for its file; null when none waits. */
    private ?string $settling = null;

    /** @param \Closure(): bool $sideBySide whether to offer the proposal to a side-by-side view too, read per proposal */
    public function __construct(
        private readonly PluginApi $api,
        private readonly Presence $presence,
        private readonly \Closure $sideBySide,
    ) {}

    /**
     * Show the proposal — once those before it are settled — and wait for the
     * user's verdict: the tool call suspends its fiber until then.
     *
     * @param array<string, mixed> $arguments
     */
    public function open(array $arguments, ToolCaller $caller): TextBlocks
    {
        $path = self::string($arguments, key: 'new_file_path') ?? self::string($arguments, key: 'old_file_path') ?? throw new \InvalidArgumentException('new_file_path is required');
        $sent = self::string($arguments, key: 'new_file_contents') ?? throw new \InvalidArgumentException('new_file_contents is required');
        $tab = self::string($arguments, key: 'tab_name') ?? $path;
        // A remote project's file may be a placeholder here, its content on
        // the server: fetched first, or the change is set against nothing —
        // and BEFORE this call takes its place: the fetch is waited for, and a
        // second call for the tab meanwhile must find the first, not race it.
        $fetched = $this->api->openBuffers()->here($path);
        $own = \array_filter($this->queue, static fn (array $proposal): bool => $proposal['caller']->id === $caller->id && $tab === $proposal['tab']);
        \array_map($this->withdraw(...), \array_keys($own));
        /** @var Suspension<TextBlocks> $suspension */
        $suspension = EventLoop::getSuspension();
        $this->queue[++$this->arrivals] = [
            'asked' => $path,
            // Its folder's real path, not its own: a proposal's file may be gone from disk while it waits.
            'real' => (string) \realpath(\dirname($path)).'/'.\basename($path),
            'tab' => $tab,
            'sent' => $sent,
            // Held as the buffer holds the file — no mark, `\n` breaks — or a CRLF
            // file differs on every line and its mark goes in as a character.
            'proposed' => DiskText::asHeld($sent),
            'fetched' => $fetched,
            'caller' => $caller,
            'suspension' => $suspension,
            'shown' => null,
        ];
        // Once this call waits: the answer, or why not, is handed to the waiting call.
        EventLoop::queue($this->advance(...));

        return $suspension->suspend();
    }

    /** Ask again about the proposal shown; false when none is. */
    public function review(): bool
    {
        $id = $this->shown();
        $path = $this->queue[$id ?? -1]['shown']['path'] ?? null;
        if (null === $id || null === $path) {
            return false;
        }
        $this->api->openFile($path);
        $this->ask($id);

        return true;
    }

    /** Settle the proposal shown — the keys' way; false when none is. */
    public function decideOldest(Verdict $verdict): bool
    {
        $id = $this->shown();
        if (null === $id) {
            return false;
        }
        $this->decide($id, $verdict);

        return true;
    }

    /**
     * Turn down what $caller proposed and still waits — that client went, or
     * asked for its tabs closed; how many there were. Only its own: with two
     * Claude Code sessions connected, one quitting put the other's proposal
     * back and answered it "rejected".
     */
    public function rejectFrom(ToolCaller $caller): int
    {
        $own = \array_filter($this->queue, static fn (array $proposal): bool => $proposal['caller']->id === $caller->id);
        // Those waiting first: the shown one's going shows the next — not one
        // of these, to be put back at once.
        \uasort($own, static fn (array $a, array $b): int => (null !== $a['shown']) <=> (null !== $b['shown']));
        foreach (\array_keys($own) as $id) {
            $this->withdraw($id);
        }

        return \count($own);
    }

    /** The proposal shown, if one is. */
    private function shown(): ?int
    {
        $id = \array_key_first($this->queue);

        return null !== $id && null !== $this->queue[$id]['shown'] ? $id : null;
    }

    /** Answer $id rejected: put back if shown, else just let go of. */
    private function withdraw(int $id): void
    {
        $proposal = $this->queue[$id];
        if (null !== $proposal['shown']) {
            $this->decide($id, Verdict::PutBack);

            return;
        }
        unset($this->queue[$id]);
        $proposal['suspension']->resume(new TextBlocks(['DIFF_REJECTED', $proposal['tab']]));
    }

    /**
     * Show the next proposal, unless one is shown or the last kept change is
     * still being written; one that cannot be shown is answered, and the one
     * after it tried.
     */
    private function advance(): void
    {
        while (null === $this->settling && null === $this->shown()) {
            $id = \array_key_first($this->queue);
            if (null === $id) {
                return;
            }
            $suspension = $this->queue[$id]['suspension'];
            try {
                $refused = $this->present($id);
            } catch (\RuntimeException $failure) {
                unset($this->queue[$id]);
                $suspension->throw($failure);

                continue;
            }
            if (null !== $refused) {
                unset($this->queue[$id]);
                $suspension->resume($refused);
            }
        }
    }

    /**
     * Show proposal $id in its file and ask; null once it is, else the answer
     * it gets instead.
     *
     * @throws \RuntimeException when its file can be neither fetched nor made
     */
    // @noinspection MultipleReturnStatementsInspection -- Turn a proposal down before anything is shown: one exit would nest the whole proposal.
    private function present(int $id): ?TextBlocks
    {
        $proposal = $this->queue[$id];
        $buffers = $this->api->openBuffers();
        // Read now, after what came before: one that created the file and
        // was put back removed it.
        $created = !\is_file($proposal['asked']);
        if (!$proposal['fetched'] && !$created) {
            throw new \RuntimeException(\sprintf('%s could not be fetched from the server', $proposal['asked']));
        }
        if ($created) {
            $why = $buffers->create($proposal['asked']);
            if (null !== $why) {
                throw new \RuntimeException($why);
            }
        }
        $path = (string) \realpath($proposal['asked']);
        $left = $this->kept[$path] ?? null;
        unset($this->kept[$path]);
        if (\in_array(['path' => $path, 'dirty' => true], $buffers->files(), strict: true) && $left !== $buffers->text($path)) {
            return $this->turnedDown($proposal['tab'], $this->api->trans('Claude proposed a change to %file%, which has unsaved edits here — save or discard them, then ask again', [
                '%file%' => \basename($path),
            ]));
        }
        $this->api->openFile($path);
        $original = (string) $buffers->text($path);
        // Seen as any agent's edit is: the file as it was, kept for recovery;
        // the agent's caret and mark where it changes the text.
        $this->presence->before($proposal['caller'], $path, $original);
        $first = $this->replace($path, $original, $proposal['proposed']);
        $this->spell($path, $proposal['tab'], $original, $proposal['proposed']);
        $this->api->jumpTo($first);
        $this->presence->editing($proposal['caller'], $path, $first);
        // Set beside the file on disk, so in its shape: in the one Claude
        // sent, a CRLF file's every line differed and the edit hid.
        $copy = $this->offer($path, DiskText::inShapeOf($proposal['proposed'], Files::read($path)));
        $this->queue[$id]['shown'] = ['path' => $path, 'original' => $original, 'created' => $created, 'copy' => $copy];
        // Shown side by side, the question would sit over the comparison and
        // keep it from scrolling: it is asked by keys instead, from anywhere.
        null === $copy ? $this->ask($id) : $this->announce($id);

        return null;
    }

    /** A proposal turned down, $why said: nothing was shown. */
    private function turnedDown(string $tab, string $why): TextBlocks
    {
        $this->api->notify($why, ToastSeverity::Warn, seconds: 6.0);

        return new TextBlocks(['DIFF_REJECTED', $tab]);
    }

    private function decide(int $id, Verdict $verdict): void
    {
        $proposal = $this->queue[$id] ?? null;
        $shown = $proposal['shown'] ?? null;
        if (null === $proposal || null === $shown) {
            return; // decided already, or never asked
        }
        unset($this->queue[$id]);
        $this->api->updateList(self::LIST, []);
        $path = $shown['path'];
        $file = \basename($path);
        $buffers = $this->api->openBuffers();
        // Kept with its tab gone — closed, edits and all — there is no text to
        // hand back, and the CLI writes what it is handed: an empty answer
        // emptied the file. Turned down, the file stays as it is on disk.
        $held = $buffers->text($path);
        if (null === $held) {
            $verdict = Verdict::PutBack;
        }
        $this->api->notify(
            Verdict::Keep === $verdict ? $this->api->trans('Kept Claude\'s change to %file%', ['%file%' => $file]) : $this->api->trans('Put %file% back as it was', ['%file%' => $file]),
            Verdict::Keep === $verdict ? ToastSeverity::Success : ToastSeverity::Info,
            seconds: 3.0,
            slot: self::SLOT,
        );
        if (null !== $shown['copy']) {
            \unlink($shown['copy']);
            \rmdir(\dirname($shown['copy']));
        }
        if (Verdict::Keep === $verdict) {
            if ($shown['created']) {
                // Held on disk only while it waited: the CLI writes a new
                // file only where none is, and this one it never read.
                \unlink($path);
            }
            $this->kept[$path] = (string) $held;
            // The CLI writes what it is handed: in the shape it sent, not the buffer's.
            $proposal['suspension']->resume(new TextBlocks(['FILE_SAVED', DiskText::inShapeOf((string) $held, $proposal['sent'])]));
            $this->settle($path);

            return;
        }
        if (null !== $held) {
            $this->replace($path, $held, $shown['original']);
        }
        if ($shown['created']) {
            $buffers->delete($path);
        }
        $proposal['suspension']->resume(new TextBlocks(['DIFF_REJECTED', $proposal['tab']]));
        $this->advance();
    }

    /**
     * After a change to $path was kept: the next proposal, if it is for the
     * same file, once the CLI's write has landed — its tab reads as saved —
     * or {@see SETTLE} seconds on, whichever is first.
     */
    private function settle(string $path): void
    {
        $next = \array_key_first($this->queue);
        if (null === $next || $path !== $this->queue[$next]['real']) {
            $this->advance();

            return;
        }
        $deadline = \microtime(true) + self::SETTLE;
        $this->settling = EventLoop::repeat(0.1, function (string $watcher) use ($path, $deadline): void {
            $unwritten = \in_array(['path' => $path, 'dirty' => true], $this->api->openBuffers()->files(), strict: true);
            if ($unwritten && \microtime(true) < $deadline) {
                return;
            }
            EventLoop::cancel($watcher);
            $this->settling = null;
            $this->advance();
        });
    }

    /** Say a proposal waits, and how to settle it, for as long as it does. */
    private function announce(int $id): void
    {
        $this->api->notify(
            $this->api->trans('Claude proposes changes to %file% — Ctrl+Alt+Y keep · Ctrl+Alt+U put back', ['%file%' => \basename($this->queue[$id]['asked'])]),
            ToastSeverity::Info,
            seconds: 3600.0,
            slot: self::SLOT,
        );
    }

    private function ask(int $id): void
    {
        $file = \basename($this->queue[$id]['asked']);
        $this->api->pick(
            $this->api->trans('Claude proposes changes to %file%', ['%file%' => $file]),
            [
                'accept' => $this->api->trans('Accept — keep and save'),
                'reject' => $this->api->trans('Reject — put the old text back'),
            ],
            fn (string $choice) => $this->decide($id, 'accept' === $choice ? Verdict::Keep : Verdict::PutBack),
        );
    }

    /**
     * Hand the proposal to whatever shows two texts side by side
     * ({@see ChangeProposed}): a copy under the file's own name, in a folder
     * of its own, so the comparison is titled with it. The copy, or null
     * when side by side is off or the copy cannot be written.
     */
    private function offer(string $path, string $proposed): ?string
    {
        return ($this->sideBySide)() ? $this->copy($path, $proposed) : null;
    }

    /** {@see offer()}, side by side being on. */
    private function copy(string $path, string $proposed): ?string
    {
        $folder = \sys_get_temp_dir().'/porta-proposal-'.\bin2hex(\random_bytes(6));
        $copy = $folder.'/'.\basename($path);
        // An unwritable temp dir means no comparison: the question is asked instead.
        if (!Files::ensureDir($folder, permissions: 0o700) || false === \file_put_contents($copy, $proposed)) {
            // an unwritable temp dir is environmental: the folder's name is fresh
            // @codeCoverageIgnoreStart
            return null;

            // @codeCoverageIgnoreEnd
        }
        $this->api->emit(new ChangeProposed($path, $copy));

        return $copy;
    }

    /**
     * The change as a unified hunk in the dock — the lines it takes out,
     * which the file in front no longer shows, then the ones it puts in, with
     * a little of what is around — each row a way to the line it is about.
     */
    private function spell(string $path, string $tab, string $from, string $to): void
    {
        $change = LineChange::between($from, $to);
        $rows = [['path' => '', 'line' => 0, 'text' => $tab]];
        if (null === $change) {
            $rows[] = ['path' => '', 'line' => 0, 'text' => $this->api->trans('No difference: the proposal is the text as it is')];
            $this->api->showList(self::LIST, $rows);

            return;
        }
        $old = \explode("\n", $from);
        $new = \explode("\n", $to);
        $head = $change->first;
        $row = static fn (int $line, string $mark, string $text): array => ['path' => $path, 'line' => $line, 'text' => $mark.' '.$text];
        for ($line = \max(0, $head - self::CONTEXT); $line < $head; ++$line) {
            $rows[] = $row($line, mark: ' ', text: $old[$line]);
        }
        foreach ($change->removed as $text) {
            $rows[] = $row($head, mark: '-', text: $text);
        }
        foreach ($change->added as $offset => $text) {
            $rows[] = $row($head + $offset, mark: '+', text: $text);
        }
        $after = $head + \count($change->added);
        for ($line = $after; $line < \min(\count($new), $after + self::CONTEXT); ++$line) {
            $rows[] = $row($line, mark: ' ', text: $new[$line]);
        }
        $this->api->showList(self::LIST, $rows);
    }

    /** Make $path's text $to as ONE edit over the lines that differ; the first of them (0-based). */
    private function replace(string $path, string $from, string $to): int
    {
        $change = LineChange::between($from, $to);
        if (null === $change) {
            return 0;
        }
        $this->api->openBuffers()->edit($path, $change->start[0], $change->start[1], $change->end[0], $change->end[1], $change->text);

        return $change->first;
    }

    /** @param array<string, mixed> $arguments */
    private static function string(array $arguments, string $key): ?string
    {
        return \is_string($arguments[$key] ?? null) ? $arguments[$key] : null;
    }
}
