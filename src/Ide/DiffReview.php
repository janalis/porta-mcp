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
 * for another's coming.
 *
 * What a proposal is set against is the file as Claude read it: when its
 * turn comes, a file changed since — another's change to it kept — or one
 * with unsaved edits here is not that text, and the proposal is turned down
 * rather than laid over it: shown, it would undo what was kept, and the CLI
 * refuses to write over a file changed since it read it anyway. The
 * question can be dismissed; {@see review()} asks it again. A session's new
 * proposal under a tab of its own that waits takes its place, which is
 * answered rejected, as the client going and its `closeAllDiffTabs` reject
 * what it proposed, and its `close_tab` the proposal under that tab — the
 * one word the CLI says when Esc there drops the question.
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

    /**
     * Every proposal not yet answered, in the order they came: the first may
     * be shown — what it changed with it — the rest wait their turn.
     *
     * @var array<int, array{asked: string, base: string|null, tab: string, sent: string, proposed: string, fetched: bool, caller: ToolCaller, suspension: Suspension<TextBlocks>, shown: array{path: string, original: string, created: bool, copy: string|null}|null}>
     */
    private array $queue = [];

    /** The last proposal's number: each is told apart by its own, a tab name being the session's to reuse. */
    private int $arrivals = 0;

    /**
     * @var array<string, array{was: string|null, text: string, caller: string}> path => a kept change: the file before it, and
     *                                                         the text it left in its tab — until the file or the tab
     *                                                         changes: the CLI's write of it landed, or another's —
     *                                                         or its session goes
     */
    private array $kept = [];

    /** @var array<int, \Closure(): void> a proposal's question still open, by its suspension: what withdraws it */
    private array $asking = [];

    /** @var array<int, string> each call whose file is fetched, before its proposal takes its place: its session's tab — gone when that is closed meanwhile */
    private array $fetching = [];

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
        $fetching = ++$this->arrivals;
        $this->fetching[$fetching] = $caller->id."\0".$tab;
        $fetched = $this->api->openBuffers()->here($path);
        // Its tab closed meanwhile — Esc in the CLI: nobody waits for it.
        if (!\array_key_exists($fetching, $this->fetching)) {
            return new TextBlocks(['DIFF_REJECTED', $tab]);
        }
        unset($this->fetching[$fetching]);
        // The session's own under this tab is replaced: this one takes its
        // turn — let go first, so what it showed is put back before this one
        // reads what it is set against.
        $own = \array_key_first(\array_filter($this->queue, static fn (array $proposal): bool => $proposal['caller']->id === $caller->id && $tab === $proposal['tab']));
        \array_map(fn (int $replaced) => $this->letGo($this->queue[$replaced]), \array_filter([$own], \is_int(...)));
        /** @var Suspension<TextBlocks> $suspension */
        $suspension = EventLoop::getSuspension();
        $this->queue[$own ?? ++$this->arrivals] = [
            'asked' => $path,
            'base' => $this->textOf($path),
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
        // What it kept and has not written, it never will: no longer waited for.
        // The CLI asks this as each of its turns starts — never between a
        // keep and its write, which follows the answer at once (measured).
        $this->kept = \array_filter($this->kept, static fn (array $kept): bool => $kept['caller'] !== $caller->id);
        // Nor what it asked whose file is still fetched: nobody waits for that
        // either — turned down when the fetch is in, and counted now.
        $fetching = \count($this->fetching);
        $this->fetching = \array_filter($this->fetching, static fn (string $tab): bool => !\str_starts_with($tab, $caller->id."\0"));

        return $fetching - \count($this->fetching) + $this->turnDown(static fn (array $proposal): bool => $proposal['caller']->id === $caller->id);
    }

    /**
     * Turn down $caller's proposal under $tab: Esc in the CLI while it asks
     * closes the tab, and says nothing else — no cancellation comes (measured).
     * Answered already, it is gone, and this is the close after a verdict —
     * which finds nothing: the CLI names each call's tab anew (measured: a
     * fresh hex suffix every time), so no later proposal sits under it.
     */
    public function closeTab(string $tab, ToolCaller $caller): void
    {
        $this->fetching = \array_diff($this->fetching, [$caller->id."\0".$tab]);
        $this->turnDown(static fn (array $proposal): bool => $proposal['caller']->id === $caller->id && $tab === $proposal['tab']);
    }

    /**
     * Turn down the proposals $which picks, waiting or shown; how many.
     *
     * @param \Closure(array{caller: ToolCaller, tab: string, ...}): bool $which
     */
    private function turnDown(\Closure $which): int
    {
        $own = \array_filter($this->queue, $which);
        // All gone before the next is shown: shown between, one of these was
        // shown to be put back at once.
        $this->queue = \array_diff_key($this->queue, $own);
        \array_map($this->letGo(...), $own);
        $this->advance();

        return \count($own);
    }

    /** The proposal shown, if one is. */
    private function shown(): ?int
    {
        $id = \array_key_first($this->queue);

        return null !== $id && null !== $this->queue[$id]['shown'] ? $id : null;
    }

    /**
     * Answer $proposal rejected: what it showed put back first.
     *
     * @param array{asked: string, base: string|null, tab: string, sent: string, proposed: string, fetched: bool, caller: ToolCaller, suspension: Suspension<TextBlocks>, shown: array{path: string, original: string, created: bool, copy: string|null}|null} $proposal
     */
    private function letGo(array $proposal): void
    {
        if (null !== $proposal['shown']) {
            $this->answer($proposal, $proposal['shown'], Verdict::PutBack);

            return;
        }
        $proposal['suspension']->resume(new TextBlocks(['DIFF_REJECTED', $proposal['tab']]));
    }

    /**
     * $path's text as Claude reads it — the disk's, as a tab holds it: a tab
     * may hold the user's unsaved edits — but, while a proposal for it is
     * shown, what that one was set against; null when there is no file.
     */
    private function textOf(string $path): ?string
    {
        $real = self::real($path);
        $shown = \array_first(\array_filter(\array_column($this->queue, 'shown'), static fn (?array $one): bool => $real === ($one['path'] ?? null)));
        if (null !== $shown) {
            return $shown['created'] ? null : $shown['original'];
        }

        return self::disk($path);
    }

    /** $path on disk, as a tab holds it; null when there is no file. */
    private static function disk(string $path): ?string
    {
        $disk = Files::tryRead($path);

        return null === $disk ? null : DiskText::asHeld($disk);
    }

    /**
     * Whether a change kept to $path is not written yet: the file's bytes as
     * they were before, its tab holding the change — anything else and it is
     * over.
     */
    private function unwritten(string $path): bool
    {
        $real = self::real($path);
        $kept = $this->kept[$real] ?? null;
        $pending = null !== $kept && Files::tryRead($path) === $kept['was'] && $this->api->openBuffers()->text($path) === $kept['text'];
        if (!$pending) {
            unset($this->kept[$real]);
        }

        return $pending;
    }

    /** $path as a proposal's is told apart: its real path — a link's target — or, gone, its folder's. */
    private static function real(string $path): string
    {
        $real = \realpath($path);

        return false === $real ? (string) \realpath(\dirname($path)).'/'.\basename($path) : $real;
    }

    /**
     * Show the next proposal, unless one is shown; one that cannot be shown
     * is answered — what went wrong handed to its call — and the one after
     * it tried.
     */
    private function advance(): void
    {
        while (null === $this->shown()) {
            $id = \array_key_first($this->queue);
            if (null === $id) {
                return;
            }
            $suspension = $this->queue[$id]['suspension'];
            try {
                $refused = $this->present($id);
            } catch (\Throwable $failure) {
                // Any: thrown here it reached the loop, and the call never
                // answered, nor any proposal after it shown. What it showed
                // before it failed is put back: nothing would, after.
                $shown = $this->queue[$id]['shown'];
                unset($this->queue[$id]);
                try {
                    \array_map($this->restore(...), \array_filter([$shown]));
                } finally {
                    $suspension->throw($failure); // whatever putting back throws: the call is answered
                }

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
        $now = $this->textOf($proposal['asked']);
        // Set against the file before a change to it was kept — the CLI's
        // write of that still to come, it would land under this one.
        if ($this->unwritten($proposal['asked'])) {
            return $this->changedWhileItWaited($proposal);
        }
        // Edits of the user's: a tab unsaved, holding other than the file —
        // a change kept, its write landed but not seen yet, is not theirs.
        $held = $buffers->text($proposal['asked']);
        if (\in_array(['path' => self::real($proposal['asked']), 'dirty' => true], $buffers->files(), strict: true) && $now !== $held) {
            return $this->turnedDown($proposal['tab'], $this->api->trans('Claude proposed a change to %file%, which has unsaved edits here — save or discard them, then ask again', [
                '%file%' => \basename($proposal['asked']),
            ]));
        }
        if ($now !== $proposal['base']) {
            return $this->changedWhileItWaited($proposal);
        }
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
        $this->api->openFile($path);
        $original = (string) $buffers->text($path);
        // Shown from here: what a failure after this applied is put back.
        $this->queue[$id]['shown'] = ['path' => $path, 'original' => $original, 'created' => $created, 'copy' => null];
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

    /**
     * $proposal turned down: its file changed since Claude read it.
     *
     * @param array{asked: string, tab: string, ...} $proposal
     */
    private function changedWhileItWaited(array $proposal): TextBlocks
    {
        return $this->turnedDown($proposal['tab'], $this->api->trans('Claude proposed a change to %file%, which changed while it waited — ask again', [
            '%file%' => \basename($proposal['asked']),
        ]));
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
        $this->answer($proposal, $shown, $verdict);
        $this->advance();
    }

    /**
     * Settle shown $proposal by $verdict: kept, the text handed back; put
     * back, the old text back — and said either way.
     *
     * @param array{asked: string, base: string|null, tab: string, sent: string, proposed: string, fetched: bool, caller: ToolCaller, suspension: Suspension<TextBlocks>, shown: mixed} $proposal
     * @param array{path: string, original: string, created: bool, copy: string|null}                                                                                                   $shown
     */
    private function answer(array $proposal, array $shown, Verdict $verdict): void
    {
        $this->api->updateList(self::LIST, []);
        // Answered whichever way — the question's, or its session's: no longer asked.
        $asked = \spl_object_id($proposal['suspension']);
        \array_map(static fn (\Closure $withdraw) => $withdraw(), \array_intersect_key($this->asking, [$asked => true]));
        unset($this->asking[$asked]);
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
        // Kept as the text it was proposed against, when Claude proposed
        // otherwise — edited back here, a new file emptied: the CLI takes
        // that for its change turned down, and writes nothing (measured, Edit
        // and Write alike). Said so here too. That text is the file when the
        // CLI asked, which is what Claude proposed against even when it read
        // an older one: the CLI sets an Edit against the file as it is then,
        // and refuses a Write to a file changed since it was read before ever
        // asking (both measured).
        $before = $proposal['base'] ?? '';
        if ($held === $before && $proposal['proposed'] !== $before) {
            $verdict = Verdict::PutBack;
        }
        $this->api->notify(
            Verdict::Keep === $verdict ? $this->api->trans('Kept Claude\'s change to %file%', ['%file%' => $file]) : $this->api->trans('Put %file% back as it was', ['%file%' => $file]),
            Verdict::Keep === $verdict ? ToastSeverity::Success : ToastSeverity::Info,
            seconds: 3.0,
            slot: self::SLOT,
        );
        if (Verdict::Keep === $verdict) {
            $this->dropCopy($shown['copy']);
            if ($shown['created']) {
                // Held on disk only while it waited: the CLI writes a new
                // file only where none is, and this one it never read.
                \unlink($path);
            }
            // Handed back in the shape it sent, not the buffer's.
            $written = DiskText::inShapeOf((string) $held, $proposal['sent']);
            // Waited for until written — unless what is handed back is the
            // very bytes there, and no write changes them. The CLI's Write
            // writes those bytes, and its Edit puts back the file's own line
            // endings, but an Edit always changes the text (measured): either
            // way, bytes that differ are a write that will land, under
            // whatever is shown next if it is not waited for. Nor when the
            // file is no longer what Claude read — saved here meanwhile: the
            // CLI refuses to write over it, and no write is coming.
            $read = $proposal['base'];
            $kept = ['was' => Files::tryRead($path), 'text' => (string) $held, 'caller' => $proposal['caller']->id];
            $this->kept = [
                ...$this->kept,
                ...\array_filter([$path => $kept], static fn (array $one): bool => $one['was'] !== $written && (null === $one['was'] ? null : DiskText::asHeld($one['was'])) === $read),
            ];
            $proposal['suspension']->resume(new TextBlocks(['FILE_SAVED', $written]));

            return;
        }
        $this->restore($shown);
        $proposal['suspension']->resume(new TextBlocks(['DIFF_REJECTED', $proposal['tab']]));
    }

    /**
     * Put back what a proposal showed: its file as it was — made for it, gone
     * again — and its side-by-side copy gone.
     *
     * @param array{path: string, original: string, created: bool, copy: string|null} $shown
     */
    private function restore(array $shown): void
    {
        $this->api->updateList(self::LIST, []);
        $this->dropCopy($shown['copy']);
        $buffers = $this->api->openBuffers();
        $held = $buffers->text($shown['path']);
        if (null !== $held) {
            $this->replace($shown['path'], $held, $shown['original']);
        }
        if ($shown['created']) {
            $buffers->delete($shown['path']);
        }
    }

    /** A proposal's side-by-side copy gone, with its folder; null when there is none. */
    private function dropCopy(?string $copy): void
    {
        if (null === $copy) {
            return;
        }
        \unlink($copy);
        \rmdir(\dirname($copy));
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
        $this->asking[\spl_object_id($this->queue[$id]['suspension'])] = $this->api->pick(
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
