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
 * A file with unsaved edits here is not the text the CLI proposed against,
 * so its proposal is turned down at once rather than laid over the user's
 * work, as is one for a file another Claude session's proposal waits on.
 * The question can be dismissed; {@see review()} asks it again. A new
 * proposal under a pending one's tab, or for the file of one the same
 * session made, rejects what is pending, as the client going and its
 * `closeAllDiffTabs` reject what it proposed.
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

    /** @var array<string, array{path: string, original: string, sent: string, created: bool, copy: string|null, suspension: Suspension<TextBlocks>, caller: string}> tab name => the proposal waiting for the user, and who proposed it */
    private array $pending = [];

    /** @param \Closure(): bool $sideBySide whether to offer the proposal to a side-by-side view too, read per proposal */
    public function __construct(
        private readonly PluginApi $api,
        private readonly Presence $presence,
        private readonly \Closure $sideBySide,
    ) {}

    /**
     * Show the proposal and wait for the user's verdict — the tool call
     * suspends its fiber until then.
     *
     * @param array<string, mixed> $arguments
     */
    // @noinspection MultipleReturnStatementsInspection -- Turn a proposal down before anything is shown: one exit would nest the whole proposal.
    public function open(array $arguments, ToolCaller $caller): TextBlocks
    {
        $path = self::string($arguments, key: 'new_file_path') ?? self::string($arguments, key: 'old_file_path') ?? throw new \InvalidArgumentException('new_file_path is required');
        $sent = self::string($arguments, key: 'new_file_contents') ?? throw new \InvalidArgumentException('new_file_contents is required');
        // Held as the buffer holds the file — no mark, `\n` breaks — or a CRLF
        // file differs on every line and its mark goes in as a character.
        $proposed = DiskText::asHeld($sent);
        $tab = self::string($arguments, key: 'tab_name') ?? $path;
        $buffers = $this->api->openBuffers();
        // A remote project's file may be a placeholder here, its content on
        // the server: fetched first, or the change is set against nothing —
        // and BEFORE this call claims its tab: the fetch is waited for, and a
        // second call for the tab meanwhile must find the claim, not race it.
        $fetched = $buffers->here($path);
        // What waits for this file is set on the same text: putting it back
        // would undo this one's change, or delete the file it made. Another
        // session's — under whatever tab: Claude Code names it after the
        // file — waits for the user, and turns this one down, as another
        // session's under this tab does; this session's is replaced by it.
        // Its folder's real path, not its own: a proposal's file may be gone from disk while it waits.
        $real = (string) \realpath(\dirname($path)).'/'.\basename($path); // a folder that is not: matches no proposal
        $sameFile = \array_filter($this->pending, static fn (array $proposal): bool => $real === $proposal['path']);
        $replaced = $sameFile + \array_intersect_key($this->pending, [$tab => true]);
        if (\array_any($replaced, static fn (array $proposal): bool => $proposal['caller'] !== $caller->id)) {
            return $this->turnedDown($tab, $this->api->trans('Claude proposed a change to %file%, which another Claude session\'s proposal waits on — settle that one, then ask again', [
                '%file%' => \basename($path),
            ]));
        }
        foreach (\array_keys($sameFile) as $waiting) {
            $this->decide($waiting, Verdict::PutBack);
        }
        if (\array_key_exists($tab, $this->pending)) {
            $this->decide($tab, Verdict::PutBack);
        }
        // Read after the put-back: one that created the file removed it.
        $created = !\is_file($path);
        if (!$fetched && !$created) {
            throw new \RuntimeException(\sprintf('%s could not be fetched from the server', $path));
        }
        if ($created) {
            $why = $buffers->create($path);
            if (null !== $why) {
                throw new \RuntimeException($why);
            }
        }
        $path = (string) \realpath($path);
        if (\in_array(['path' => $path, 'dirty' => true], $buffers->files(), strict: true)) {
            return $this->turnedDown($tab, $this->api->trans('Claude proposed a change to %file%, which has unsaved edits here — save or discard them, then ask again', [
                '%file%' => \basename($path),
            ]));
        }
        $this->api->openFile($path);
        $original = (string) $buffers->text($path);
        // Seen as any agent's edit is: the file as it was, kept for recovery;
        // the agent's caret and mark where it changes the text.
        $this->presence->before($caller, $path, $original);
        $first = $this->replace($path, $original, $proposed);
        $this->spell($path, $tab, $original, $proposed);
        $this->api->jumpTo($first);
        $this->presence->editing($caller, $path, $first);
        /** @var Suspension<TextBlocks> $suspension */
        $suspension = EventLoop::getSuspension();
        // Set beside the file on disk, so in its shape: in the one Claude
        // sent, a CRLF file's every line differed and the edit hid.
        $copy = $this->offer($path, DiskText::inShapeOf($proposed, Files::read($path)));
        $this->pending[$tab] = ['path' => $path, 'original' => $original, 'sent' => $sent, 'created' => $created, 'copy' => $copy, 'suspension' => $suspension, 'caller' => $caller->id];
        // Shown side by side, the question would sit over the comparison and
        // keep it from scrolling: it is asked by keys instead, from anywhere.
        null === $copy ? $this->ask($tab) : $this->announce($tab);

        return $suspension->suspend();
    }

    /** A proposal turned down at once, $why said: nothing was shown, nothing waits. */
    private function turnedDown(string $tab, string $why): TextBlocks
    {
        $this->api->notify($why, ToastSeverity::Warn, seconds: 6.0);

        return new TextBlocks(['DIFF_REJECTED', $tab]);
    }

    /** Ask again about the oldest proposal still waiting; false when none is. */
    public function review(): bool
    {
        $tab = \array_key_first($this->pending);
        if (null === $tab) {
            return false;
        }
        $this->api->openFile($this->pending[$tab]['path']);
        $this->ask($tab);

        return true;
    }

    /** Settle the oldest proposal still waiting — the keys' way; false when none is. */
    public function decideOldest(Verdict $verdict): bool
    {
        $tab = \array_key_first($this->pending);
        if (null === $tab) {
            return false;
        }
        $this->decide($tab, $verdict);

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
        $own = \array_filter($this->pending, static fn (array $proposal): bool => $proposal['caller'] === $caller->id);
        foreach (\array_keys($own) as $tab) {
            $this->decide($tab, Verdict::PutBack);
        }

        return \count($own);
    }

    private function decide(string $tab, Verdict $verdict): void
    {
        $proposal = $this->pending[$tab] ?? null;
        if (null === $proposal) {
            return; // decided already, or never asked
        }
        unset($this->pending[$tab]);
        $this->api->updateList(self::LIST, []);
        $file = \basename($proposal['path']);
        $buffers = $this->api->openBuffers();
        // Kept with its tab gone — closed, edits and all — there is no text to
        // hand back, and the CLI writes what it is handed: an empty answer
        // emptied the file. Turned down, the file stays as it is on disk.
        $held = $buffers->text($proposal['path']);
        if (null === $held) {
            $verdict = Verdict::PutBack;
        }
        $this->api->notify(
            Verdict::Keep === $verdict ? $this->api->trans('Kept Claude\'s change to %file%', ['%file%' => $file]) : $this->api->trans('Put %file% back as it was', ['%file%' => $file]),
            Verdict::Keep === $verdict ? ToastSeverity::Success : ToastSeverity::Info,
            seconds: 3.0,
            slot: self::SLOT,
        );
        if (null !== $proposal['copy']) {
            \unlink($proposal['copy']);
            \rmdir(\dirname($proposal['copy']));
        }
        $path = $proposal['path'];
        if (Verdict::Keep === $verdict) {
            if ($proposal['created']) {
                // Held on disk only while it waited: the CLI writes a new
                // file only where none is, and this one it never read.
                \unlink($path);
            }
            // The CLI writes what it is handed: in the shape it sent, not the buffer's.
            $proposal['suspension']->resume(new TextBlocks(['FILE_SAVED', DiskText::inShapeOf((string) $held, $proposal['sent'])]));

            return;
        }
        if (null !== $held) {
            $this->replace($path, $held, $proposal['original']);
        }
        if ($proposal['created']) {
            $buffers->delete($path);
        }
        $proposal['suspension']->resume(new TextBlocks(['DIFF_REJECTED', $tab]));
    }

    /** Say a proposal waits, and how to settle it, for as long as it does. */
    private function announce(string $tab): void
    {
        $this->api->notify(
            $this->api->trans('Claude proposes changes to %file% — Ctrl+Alt+Y keep · Ctrl+Alt+U put back', ['%file%' => \basename($this->pending[$tab]['path'])]),
            ToastSeverity::Info,
            seconds: 3600.0,
            slot: self::SLOT,
        );
    }

    private function ask(string $tab): void
    {
        $file = \basename($this->pending[$tab]['path']);
        $this->api->pick(
            $this->api->trans('Claude proposes changes to %file%', ['%file%' => $file]),
            [
                'accept' => $this->api->trans('Accept — keep and save'),
                'reject' => $this->api->trans('Reject — put the old text back'),
            ],
            fn (string $choice) => $this->decide($tab, 'accept' === $choice ? Verdict::Keep : Verdict::PutBack),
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
