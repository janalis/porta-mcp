<?php

declare(strict_types=1);

namespace Porta\McpPlugin\Tests\Ide;

use PHPUnit\Framework\TestCase;
use Porta\McpPlugin\Ide\DiffReview;
use Porta\McpPlugin\Ide\IdeTools;
use Porta\McpPlugin\Ide\SelectionFeed;
use Porta\McpPlugin\Tools\Presence;
use Porta\Plugin\Api\ToolCaller;
use Porta\Plugin\Runtime\PluginManager;
use Porta\Plugin\Runtime\PluginSettings;
use Porta\Tests\Support\FakeRemoteTransport;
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
     * A session's second proposal for the same file under ANOTHER tab puts
     * its first back too: both set on one text, the first's put-back deleted
     * the file the second had made, and undid the second's change. Another
     * session's waits for the user — under whatever tab, its own name too:
     * that one's is turned down at once.
     */
    public function testASecondDiffForTheSameFileUnderAnotherTabPutsTheFirstBack(): void
    {
        [$cache, , $diffs] = $this->rig();
        $path = \realpath($cache->dir).'/src/New.php';
        $unrelated = \realpath($cache->dir).'/src/Unrelated.php';
        $answers = [];
        $propose = static function (string $file, string $tab, string $caller) use ($diffs, &$answers): void {
            EventLoop::queue(static function () use ($diffs, $file, $tab, $caller, &$answers): void {
                $answers["{$tab} by {$caller}"] = $diffs->open(['new_file_path' => $file, 'new_file_contents' => "<?php // {$tab}\n", 'tab_name' => $tab], new ToolCaller($caller, $caller))->texts;
            });
        };
        $answered = function (string $which) use (&$answers): void {
            $this->await(static function () use (&$answers, $which): bool {
                return \array_key_exists($which, $answers);
            }, what: "{$which} to be answered");
        };
        $propose($unrelated, 'unrelated', 'other');
        $this->await(static fn (): bool => \is_file($unrelated), what: 'the unrelated proposal\'s file');
        $propose($path, 'first', 'same');
        $this->await(static fn (): bool => \is_file($path), what: 'the first proposal\'s file');
        $propose($path, 'second', 'same');
        $answered('first by same');
        $propose($path, 'theirs', 'other');
        $answered('theirs by other');
        $said = $this->flashText($this->status);
        $propose($path, 'second', 'other');
        $answered('second by other');
        \unlink($path); // gone from disk while the second waits
        $propose($path, 'gone', 'other');
        $answered('gone by other');
        \file_put_contents($path, data: '');

        $this->assertSame(
            [
                'first by same' => ['DIFF_REJECTED', 'first'], // put back
                'theirs by other' => ['DIFF_REJECTED', 'theirs'], // turned down: the second waits for the user
                'second by other' => ['DIFF_REJECTED', 'second'], // under its tab too
                'gone by other' => ['DIFF_REJECTED', 'gone'], // its file gone from disk meanwhile
            ],
            $answers,
        );
        $this->assertSame('Claude proposed a change to New.php, which another Claude session\'s proposal waits on — settle that one, then ask again', $said);
        $this->assertFileExists($path, 'made again for the second');
        $this->assertSame(1, $diffs->rejectFrom(new ToolCaller('other', 'other')), 'the unrelated one, only');
        $this->assertFileExists($path, 'the second still waits');
        $this->assertSame(1, $diffs->rejectFrom(new ToolCaller('same', 'same')));
        $this->assertFileDoesNotExist($path, 'the second made it: its put-back removes it');
    }

    /**
     * A tab is one proposal, whichever file the session's next one is for;
     * another session's under the tab waits for the user, and turns its down.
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
            $this->await(static function () use (&$answers, $path): bool {
                return \is_file($path) || \array_key_exists('Third', $answers);
            }, what: "the {$which} proposal");
        }
        $this->await(static function () use (&$answers): bool {
            return \array_key_exists('First', $answers);
        }, what: 'the first proposal to be answered');

        $this->assertSame(['First' => ['DIFF_REJECTED', 'tab'], 'Third' => ['DIFF_REJECTED', 'tab']], $answers);
        $this->assertFileDoesNotExist(\realpath($cache->dir).'/src/Third.php', 'turned down before it was made');
        $this->assertSame(1, $diffs->rejectFrom(new ToolCaller('same', 'same')), 'the second waits');
    }

    /**
     * A remote project with three files the server's grep found, each a placeholder here.
     *
     * @return array{TempProject, FakeRemoteTransport, DiffReview, array<string, \Closure>}
     */
    private function rig(): array
    {
        $server = new TempProject(['src/A.php' => "<?php\n", 'src/B.php' => "<?php\n", 'src/C.php' => "<?php\n"]);
        $cache = new TempProject();
        $transport = new FakeRemoteTransport($server->dir);
        $remote = $transport->filesystem($cache->dir);
        $remote->found(['src/A.php', 'src/B.php', 'src/C.php'], asked: 0);
        $manager = new PluginManager(new EventDispatcher(), new PluginSettings($cache->dir, []));
        $manager->wireRuntime(TestPluginRuntime::create(new CodeEditorWidget(), $this->status = new StatusBarWidget(), remote: $remote, root: (string) \realpath($cache->dir)));
        $api = $manager->api('mcp', $cache->dir, new PluginSettings($cache->dir, []));
        $api->registerListTool(DiffReview::LIST, title: 'Proposed');
        $manager->commit($api);
        $presence = new Presence($api, static fn (): bool => false, static fn (): bool => false, static fn (): float => 10.0);
        $diffs = new DiffReview($api, $presence, static fn (): bool => false);
        $this->server = $server;

        return [$cache, $transport, $diffs, \array_column(new IdeTools($api, new SelectionFeed($api), $cache->dir, $diffs, $presence)->rows(), 'handler', 'id')];
    }

    /** What $call did, run in a fiber of its own as a tool's handler is. */
    private function outcome(\Closure $call): string
    {
        $outcome = null;
        EventLoop::queue(static function () use ($call, &$outcome): void {
            try {
                $call();
                $outcome = 'opened';
            } catch (\RuntimeException|\InvalidArgumentException $e) {
                $outcome = $e->getMessage();
            }
        });
        $this->await(static function () use (&$outcome): bool {
            return null !== $outcome;
        }, what: 'the tool');

        return (string) $outcome;
    }
}
