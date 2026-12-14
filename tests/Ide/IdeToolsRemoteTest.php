<?php

declare(strict_types=1);

namespace Porta\McpPlugin\Tests\Ide;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Porta\McpPlugin\Ide\DiffReview;
use Porta\McpPlugin\Ide\IdeTools;
use Porta\McpPlugin\Ide\SelectionFeed;
use Porta\McpPlugin\Ide\Verdict;
use Porta\McpPlugin\Tools\Presence;
use Porta\Plugin\Api\ToolCaller;
use Porta\Plugin\Runtime\PluginManager;
use Porta\Plugin\Runtime\PluginSettings;
use Porta\Tests\Support\FakeRemoteTransport;
use Porta\Tests\Support\Probe;
use Porta\Tests\Support\PumpsLoop;
use Porta\Tests\Support\StatusReads;
use Porta\Tests\Support\TempProject;
use Porta\Tests\Support\TestPluginRuntime;
use Porta\Widget\CodeEditorWidget;
use Porta\Widget\StatusBarWidget;
use Revolt\EventLoop;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Claude Code's openFile and openDiff on a remote project: a file the
 * server's grep found is a placeholder here until it is fetched — opened, or
 * set a change against, only once it is.
 */
final class IdeToolsRemoteTest extends TestCase
{
    use PumpsLoop;
    use StatusReads;

    /** Held for the test's length: dropped, a TempProject deletes its tree. */
    private TempProject $server;
    private StatusBarWidget $status;
    private CodeEditorWidget $editor;

    public function testAPlaceholderIsFetchedBeforeItIsOpenedOrDiffedAgainst(): void
    {
        [$cache, $transport, $diffs, $tools] = $this->rig();
        $transport->fail['src/B.php'] = 'permission denied';
        $transport->fail['src/C.php'] = 'permission denied';

        $this->assertSame(
            ['opened', $cache->path('src/B.php').' could not be fetched from the server', 'Could not fetch '.\realpath($cache->path('src/C.php')).' from the server'],
            [
                $this->outcome(static fn (): mixed => $tools['openFile'](['filePath' => $cache->path('src/A.php')], new ToolCaller('t', 'test'))),
                $this->outcome(static fn (): mixed => $diffs->open(['new_file_path' => $cache->path('src/B.php'), 'new_file_contents' => "<?php // new\n"], new ToolCaller('t', 'test'))),
                $this->outcome(static fn (): mixed => $tools['openFile'](['filePath' => $cache->path('src/C.php')], new ToolCaller('t', 'test'))),
            ],
        );
        $this->assertSame("<?php\n", \file_get_contents($cache->path('src/A.php')), 'fetched before it was opened');
    }

    /**
     * The fetch is waited for BEFORE a call claims its tab: a second proposal
     * for the tab meanwhile puts the first back, never leaves it unanswered.
     */
    public function testASecondDiffForATabWhileItsFileIsFetchedPutsTheFirstBack(): void
    {
        [$cache, $transport, $diffs] = $this->rig();
        $transport->hold = true;
        $answers = [];
        foreach (['first', 'second'] as $which) {
            EventLoop::queue(static function () use ($diffs, $cache, $which, &$answers): void {
                $answers[$which] = $diffs->open(['new_file_path' => $cache->path('src/A.php'), 'new_file_contents' => "<?php // {$which}\n", 'tab_name' => 'A'], new ToolCaller('same', 'same'));
            });
        }
        $this->await(static fn (): bool => [] !== $transport->held, what: 'the fetch to be asked');

        $transport->release();
        $this->await(static function () use (&$answers): bool {
            return \array_key_exists('first', $answers);
        }, what: 'the first proposal to be answered');

        $this->assertSame(1, $diffs->rejectFrom(new ToolCaller('same', 'same')), 'the second waits for its verdict');
    }

    /** A second proposal for a NEW file on its tab: the first's put-back removed the file, which this one makes again. */
    public function testASecondDiffForANewFileOnItsTabMakesItAgain(): void
    {
        [$cache, , $diffs] = $this->rig();
        $path = \realpath($cache->dir).'/src/New.php'; // as a client names it: the project's real path
        $answers = [];
        foreach (['first', 'second'] as $which) {
            EventLoop::queue(static function () use ($diffs, $path, $which, &$answers): void {
                $answers[$which] = $diffs->open(['new_file_path' => $path, 'new_file_contents' => "<?php // {$which}\n", 'tab_name' => 'New'], new ToolCaller('same', 'same'));
            });
            $this->await(static fn (): bool => \is_file($path), what: "the {$which} proposal's file");
        }
        $this->await(static function () use (&$answers): bool {
            return \array_key_exists('first', $answers);
        }, what: 'the first proposal to be answered');

        $this->assertFileExists($path, 'made again for the second');
        $this->assertSame(1, $diffs->rejectFrom(new ToolCaller('same', 'same')));
    }

    /**
     * Proposals wait their turn, one shown at a time, whichever session sent
     * them and whatever their tab — none answered until the user decides, but
     * a session's own under a tab it proposes under again, which that
     * replaces: rejected, its file untouched while it waited.
     */
    public function testProposalsWaitTheirTurnAndOnlyTheUserRejectsThem(): void
    {
        [$cache, , $diffs] = $this->rig();
        $path = \realpath($cache->dir).'/src/New.php';
        $unrelated = \realpath($cache->dir).'/src/Unrelated.php';
        $answers = [];
        $propose = static function (string $file, string $tab, string $caller, string $as) use ($diffs, &$answers): void {
            EventLoop::queue(static function () use ($diffs, $file, $tab, $caller, $as, &$answers): void {
                $answers[$as] = $diffs->open(['new_file_path' => $file, 'new_file_contents' => "<?php // {$as}\n", 'tab_name' => $tab], new ToolCaller($caller, $caller))->texts;
            });
        };
        $propose($unrelated, tab: 'unrelated', caller: 'other', as: 'unrelated');
        $this->await(static fn (): bool => \is_file($unrelated), what: 'the first proposal shown');
        $propose($path, tab: 'first', caller: 'same', as: 'first');
        $propose($path, tab: 'second', caller: 'same', as: 'second');
        $propose($path, tab: 'theirs', caller: 'other', as: 'theirs');
        $this->pump(0.3);
        $this->assertFileDoesNotExist($path, 'waiting: not shown');
        $propose($path, tab: 'first', caller: 'same', as: 'first again');
        $this->await(static function () use (&$answers): bool {
            return \array_key_exists('first', $answers);
        }, what: 'the replaced one answered');
        $this->assertSame(['first' => ['DIFF_REJECTED', 'first']], $answers, 'only the one its session replaced');

        $this->assertTrue($diffs->decideOldest(Verdict::PutBack));
        $this->await(static function () use (&$answers): bool {
            return \array_key_exists('unrelated', $answers);
        }, what: 'the unrelated one answered');
        $this->assertFileExists($path, 'the next shown: its file made');
        $this->assertTrue($diffs->decideOldest(Verdict::PutBack));
        $this->await(static function () use (&$answers): bool {
            return \count($answers) > 2;
        }, what: 'the next answered');
        $this->assertSame(['DIFF_REJECTED', 'first'], $answers['first again'] ?? null, 'the first again, in the first\'s turn — before the second');
        $this->assertFileExists($path, 'made again for the second');
        $this->assertSame(1, $diffs->rejectFrom(new ToolCaller('other', 'other')), 'theirs, waiting');
        $this->assertFileExists($path, 'the second shown still');
        $this->assertSame(1, $diffs->rejectFrom(new ToolCaller('same', 'same')));
        $this->assertFileDoesNotExist($path, 'its put-back removes it');
        $this->assertFalse($diffs->decideOldest(Verdict::Keep), 'none left');
    }

    /**
     * A proposal is set against the file as Claude read it: one whose file
     * changed while it waited is turned down when its turn comes — shown, it
     * would undo the change — and said.
     */
    public function testAProposalWhoseFileChangedWhileItWaitedIsTurnedDown(): void
    {
        [$cache, , $diffs] = $this->rig();
        $a = (string) \realpath($cache->path('src/A.php'));
        $answers = [];
        foreach (['shown', 'waiting'] as $which) {
            EventLoop::queue(static function () use ($diffs, $a, $which, &$answers): void {
                $answers[$which] = $diffs->open(['new_file_path' => $a, 'new_file_contents' => "<?php // {$which}\n", 'tab_name' => $which], new ToolCaller($which, $which))->texts;
            });
        }
        $this->await(static fn (): bool => \is_file($a) && "<?php\n" === \file_get_contents($a), what: 'fetched, and the first shown');
        $this->pump(0.2);
        \file_put_contents($a, data: "<?php // changed meanwhile\n");

        $this->assertTrue($diffs->decideOldest(Verdict::PutBack));
        $this->await(static function () use (&$answers): bool {
            return 2 === \count($answers);
        }, what: 'both answered');

        $this->assertSame(['DIFF_REJECTED', 'waiting'], $answers['waiting']);
        $this->assertSame('Claude proposed a change to A.php, which changed while it waited — ask again', $this->flashText($this->status));
        $this->assertFalse($diffs->decideOldest(Verdict::Keep), 'not shown');
    }

    /**
     * Esc in the CLI while it asks sends close_tab for the proposal's tab, and
     * nothing else: that session's proposal under it is turned down — shown,
     * put back; waiting, dropped — or it stays on screen with nobody to answer.
     * Another session's tab of the same name is not its to close.
     */
    public function testClosingItsTabTurnsDownThatSessionsProposal(): void
    {
        [$cache, , $diffs, $tools] = $this->rig();
        $root = (string) \realpath($cache->dir);
        $answers = [];
        foreach (['One' => 'same', 'Two' => 'same', 'Three' => 'other'] as $file => $caller) {
            EventLoop::queue(static function () use ($diffs, $root, $file, $caller, &$answers): void {
                $answers[$file] = $diffs->open(['new_file_path' => "{$root}/src/{$file}.php", 'new_file_contents' => "<?php\n", 'tab_name' => 'tab '.$file], new ToolCaller($caller, $caller))->texts;
            });
        }
        $this->await(static fn (): bool => \is_file("{$root}/src/One.php"), what: 'the first shown');
        $this->assertSame('Claude proposes changes to One.php', $this->asked());
        $overlay = Probe::get(Probe::object($this->editor, 'overlayHost'), 'overlay');
        $pick = \is_array($overlay) ? $overlay['onPick'] ?? null : null;
        $this->assertInstanceOf(\Closure::class, $pick);

        $this->assertSame('TAB_CLOSED', $tools['close_tab'](['tab_name' => 'tab Two'], new ToolCaller('other', 'other')));
        $this->pump(0.2);
        $this->assertSame([], $answers, 'not its tab to close');
        $this->assertSame('TAB_CLOSED', $tools['close_tab'](['tab_name' => 'tab Two'], new ToolCaller('same', 'same')));
        $this->assertSame('TAB_CLOSED', $tools['close_tab'](['tab_name' => 'tab One'], new ToolCaller('same', 'same')));
        $this->await(static function () use (&$answers): bool {
            return 2 === \count($answers);
        }, what: 'both of its own answered');

        $this->assertSame(['Two' => ['DIFF_REJECTED', 'tab Two'], 'One' => ['DIFF_REJECTED', 'tab One']], $answers, 'as closed');
        $this->assertFileDoesNotExist("{$root}/src/One.php", 'what it showed put back');
        $pick('accept'); // a pick come late, for what is answered: nothing
        $this->assertFileDoesNotExist("{$root}/src/One.php");
        $this->await(static fn (): bool => \is_file("{$root}/src/Three.php"), what: 'the other session\'s shown next');
        $this->assertSame(1, $diffs->rejectFrom(new ToolCaller('other', 'other')));
        $this->assertNull($this->asked(), 'turned down, no longer asked about');
    }

    /**
     * Its tab closed, or all its tabs — its session gone, or a turn started —
     * while its file is fetched — before
     * it took its place — it is turned down once the fetch is in, never shown,
     * and counted with what the session had waiting. Another session's fetch
     * under a tab of the same name — a session whose name starts as this
     * one's — is not its to take.
     */
    #[DataProvider('meanwhile')]
    public function testClosingItsTabWhileItsFileIsFetchedTurnsItDown(string $meanwhile): void
    {
        [$cache, $transport, $diffs, $tools] = $this->rig();
        $transport->hold = true;
        $answers = [];
        foreach (['same' => 'A', 'same2' => 'B'] as $caller => $file) {
            EventLoop::queue(static function () use ($diffs, $cache, $caller, $file, &$answers): void {
                $answers[$caller] = $diffs->open(
                    ['new_file_path' => $cache->path("src/{$file}.php"), 'new_file_contents' => "<?php // {$caller}\n", 'tab_name' => 'A'],
                    new ToolCaller($caller, $caller),
                )->texts;
            });
        }
        $this->await(static fn (): bool => 2 === \count($transport->held), what: 'both fetches to be asked');

        $closed = 'tab closed' === $meanwhile
            ? $tools['close_tab'](['tab_name' => 'A'], new ToolCaller('same', 'same'))
            : $tools['closeAllDiffTabs']([], new ToolCaller('same', 'same'));
        $transport->release();
        $this->await(static function () use (&$answers): bool {
            return [] !== $answers;
        }, what: 'its proposal answered');
        $this->await(fn (): bool => null !== $this->asked(), what: 'the other session\'s shown');

        $this->assertSame('tab closed' === $meanwhile ? 'TAB_CLOSED' : 'CLOSED_1_DIFF_TABS', $closed);
        $this->assertSame(['same' => ['DIFF_REJECTED', 'A']], $answers);
        $this->assertSame('Claude proposes changes to B.php', $this->asked(), 'the other session\'s, still waited for');
        $this->assertSame(1, $diffs->rejectFrom(new ToolCaller('same2', 'same2')));
    }

    /** A session going before its first proposal was shown takes them all: none is shown to be put back. */
    public function testASessionGoingBeforeItsProposalsWereShownShowsNone(): void
    {
        [$cache, , $diffs] = $this->rig();
        $root = (string) \realpath($cache->dir);
        $answers = [];
        $gone = null;
        foreach (['One.php', 'Two.php'] as $file) {
            EventLoop::queue(static function () use ($diffs, $root, $file, &$answers): void {
                $answers[$file] = $diffs->open(['new_file_path' => "{$root}/src/{$file}", 'new_file_contents' => "<?php\n", 'tab_name' => $file], new ToolCaller('same', 'same'))->texts;
            });
        }
        EventLoop::queue(static function () use ($diffs, &$gone): void {
            $gone = $diffs->rejectFrom(new ToolCaller('same', 'same'));
        });

        $this->await(static function () use (&$answers): bool {
            return 2 === \count($answers);
        }, what: 'both answered');

        $this->assertSame(2, $gone);
        $this->assertSame(['One.php' => ['DIFF_REJECTED', 'One.php'], 'Two.php' => ['DIFF_REJECTED', 'Two.php']], $answers);
        $this->assertStringNotContainsString('back as it was', $this->flashText($this->status), 'neither shown');
        $this->assertFileDoesNotExist("{$root}/src/Two.php");
    }

    /** Whatever showing a proposal throws is its call's to answer: the queue goes on. */
    public function testWhatAProposalThrowsIsItsCallsAndTheNextIsShown(): void
    {
        [$cache, , $diffs] = $this->rig(sideBySide: static fn (): bool => throw new \LogicException('side by side broke'));
        $root = (string) \realpath($cache->dir);

        $this->assertSame(
            ['side by side broke', 'side by side broke'],
            [
                $this->outcome(static fn (): mixed => $diffs->open(['new_file_path' => "{$root}/src/One.php", 'new_file_contents' => "<?php\n"], new ToolCaller('t', 'test'))),
                $this->outcome(static fn (): mixed => $diffs->open(['new_file_path' => "{$root}/src/Two.php", 'new_file_contents' => "<?php\n"], new ToolCaller('t', 'test'))),
            ],
            'each answered, neither left waiting',
        );
        $this->assertFileDoesNotExist("{$root}/src/One.php", 'made for it, and gone with it');
        $this->assertFileDoesNotExist("{$root}/src/Two.php");
    }

    /** A session going takes its waiting proposals first: none is shown — its file made, the user asked — only to be put back. */
    public function testASessionGoingNeverShowsWhatItLeftWaiting(): void
    {
        [$cache, , $diffs] = $this->rig();
        $root = (string) \realpath($cache->dir);
        foreach (['One', 'Two'] as $which) {
            $path = "{$root}/src/{$which}.php";
            EventLoop::queue(static function () use ($diffs, $path, $which): void {
                $diffs->open(['new_file_path' => $path, 'new_file_contents' => "<?php\n", 'tab_name' => $which], new ToolCaller('going', 'going'));
            });
        }
        $this->await(static fn (): bool => \is_file("{$root}/src/One.php"), what: 'the first shown');
        $this->pump(0.2);

        $this->assertSame(2, $diffs->rejectFrom(new ToolCaller('going', 'going')));
        $this->pump(0.3);

        $this->assertSame('Put One.php back as it was', $this->flashText($this->status), 'the waiting one never shown, so never put back');
        $this->assertFileDoesNotExist("{$root}/src/Two.php");
    }

    /**
     * A tab is one proposal, whichever file the session's next one is for;
     * another session's under the tab is just another, waiting its turn.
     */
    public function testASecondDiffForAnotherFileUnderTheTabPutsTheFirstBack(): void
    {
        [$cache, , $diffs] = $this->rig();
        $answers = [];
        foreach ([['First', 'same'], ['Second', 'same'], ['Third', 'other']] as [$which, $caller]) {
            $path = \realpath($cache->dir)."/src/{$which}.php";
            EventLoop::queue(static function () use ($diffs, $path, $which, $caller, &$answers): void {
                $answers[$which] = $diffs->open(['new_file_path' => $path, 'new_file_contents' => "<?php\n", 'tab_name' => 'tab'], new ToolCaller($caller, $caller))->texts;
            });
            $this->await(static fn (): bool => \is_file($path) || 'Third' === $which, what: "the {$which} proposal");
        }
        $this->pump(0.3);

        $this->assertSame(['First' => ['DIFF_REJECTED', 'tab']], $answers);
        $this->assertFileDoesNotExist(\realpath($cache->dir).'/src/First.php', 'put back: made for it, unmade');
        $this->assertFileDoesNotExist(\realpath($cache->dir).'/src/Third.php', 'waiting: not made yet');
        $this->assertSame(1, $diffs->rejectFrom(new ToolCaller('same', 'same')), 'the second');
        $this->assertFileExists(\realpath($cache->dir).'/src/Third.php', 'its turn');
        $this->assertSame(1, $diffs->rejectFrom(new ToolCaller('other', 'other')));
    }

    /**
     * A remote project with three files the server's grep found, each a placeholder here.
     *
     * @param (\Closure(): bool)|null $sideBySide the setting, read per proposal — off by default
     *
     * @return array{TempProject, FakeRemoteTransport, DiffReview, array<string, \Closure>}
     */
    private function rig(?\Closure $sideBySide = null): array
    {
        $server = new TempProject(['src/A.php' => "<?php\n", 'src/B.php' => "<?php\n", 'src/C.php' => "<?php\n"]);
        $cache = new TempProject();
        $transport = new FakeRemoteTransport($server->dir);
        $remote = $transport->filesystem($cache->dir);
        $remote->found(['src/A.php', 'src/B.php', 'src/C.php'], asked: 0);
        $manager = new PluginManager(new EventDispatcher(), new PluginSettings($cache->dir, []));
        $manager->wireRuntime(TestPluginRuntime::create($this->editor = new CodeEditorWidget(), $this->status = new StatusBarWidget(), remote: $remote, root: (string) \realpath($cache->dir)));
        $api = $manager->api('mcp', $cache->dir, new PluginSettings($cache->dir, []));
        $api->registerListTool(DiffReview::LIST, title: 'Proposed');
        $manager->commit($api);
        $presence = new Presence($api, static fn (): bool => false, static fn (): bool => false, static fn (): float => 10.0);
        $diffs = new DiffReview($api, $presence, $sideBySide ?? static fn (): bool => false);
        $this->server = $server;

        return [$cache, $transport, $diffs, \array_column(new IdeTools($api, new SelectionFeed($api), $cache->dir, $diffs, $presence)->rows(), 'handler', 'id')];
    }

    /** @return iterable<string, array{string}> */
    public static function meanwhile(): iterable
    {
        yield 'its tab closed' => ['tab closed'];
        yield 'all its tabs closed, as when its session goes' => ['all closed'];
    }

    /** The title of the list the editor asks with; null when none is open. */
    private function asked(): ?string
    {
        $overlay = Probe::get(Probe::object($this->editor, 'overlayHost'), 'overlay');

        return \is_array($overlay) && \is_string($overlay['title'] ?? null) ? $overlay['title'] : null;
    }

    /** What $call did, run in a fiber of its own as a tool's handler is. */
    private function outcome(\Closure $call): string
    {
        $outcome = null;
        EventLoop::queue(static function () use ($call, &$outcome): void {
            try {
                $call();
                $outcome = 'opened';
            } catch (\RuntimeException|\LogicException $e) {
                $outcome = $e->getMessage();
            }
        });
        $this->await(static function () use (&$outcome): bool {
            return null !== $outcome;
        }, what: 'the tool');

        return (string) $outcome;
    }
}
