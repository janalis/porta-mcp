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

    public function testAPlaceholderIsFetchedBeforeItIsOpenedOrDiffedAgainst(): void
    {
        $server = new TempProject(['src/A.php' => "<?php\n", 'src/B.php' => "<?php\n"]);
        $cache = new TempProject();
        $transport = new FakeRemoteTransport($server->dir);
        $remote = $transport->filesystem($cache->dir);
        $remote->found(['src/A.php', 'src/B.php']);
        $manager = new PluginManager(new EventDispatcher(), new PluginSettings($cache->dir, []));
        $manager->wireRuntime(TestPluginRuntime::create(new CodeEditorWidget(), new StatusBarWidget(), remote: $remote));
        $api = $manager->api('mcp', $cache->dir, new PluginSettings($cache->dir, []));
        $presence = new Presence($api, static fn (): bool => false, static fn (): bool => false, static fn (): float => 10.0);
        $diffs = new DiffReview($api, $presence, static fn (): bool => false);
        $tools = \array_column(new IdeTools($api, new SelectionFeed($api), $cache->dir, $diffs, $presence)->rows(), 'handler', 'id');
        $transport->fail['src/B.php'] = 'permission denied';

        $this->assertSame(
            ['opened', $cache->path('src/B.php').' could not be fetched from the server'],
            [
                $this->outcome(static fn (): mixed => $tools['openFile'](['filePath' => $cache->path('src/A.php')], new ToolCaller('t', 'test'))),
                $this->outcome(static fn (): mixed => $diffs->open(['new_file_path' => $cache->path('src/B.php'), 'new_file_contents' => "<?php // new\n"], new ToolCaller('t', 'test'))),
            ],
        );
        $this->assertSame("<?php\n", \file_get_contents($cache->path('src/A.php')), 'fetched before it was opened');
    }

    /** What $call did, run in a fiber of its own as a tool's handler is. */
    private function outcome(\Closure $call): string
    {
        $outcome = null;
        EventLoop::queue(static function () use ($call, &$outcome): void {
            try {
                $call();
                $outcome = 'opened';
            } catch (\RuntimeException $e) {
                $outcome = $e->getMessage();
            }
        });
        $this->await(static function () use (&$outcome): bool {
            return null !== $outcome;
        }, what: 'the tool');

        return (string) $outcome;
    }
}
