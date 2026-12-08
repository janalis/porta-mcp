<?php

declare(strict_types=1);

namespace Porta\McpPlugin\Tests\Tools;

use PHPUnit\Framework\TestCase;
use Porta\McpPlugin\Tools\SearchTools;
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
 * On a remote project the tool searches the server, where every file is —
 * and says so when it could not, as Find in Files does: the copy here holds
 * only what was opened.
 */
final class SearchToolsTest extends TestCase
{
    use PumpsLoop;

    public function testARemoteProjectIsSearchedOnItsServerAndSaysWhenItWasNot(): void
    {
        $server = new TempProject(['src/A.php' => "<?php\n// needle\n"]);
        $cache = new TempProject(); // nothing opened here
        $transport = new FakeRemoteTransport($server->dir);
        $manager = new PluginManager(new EventDispatcher(), new PluginSettings($cache->dir, []));
        $manager->wireRuntime(TestPluginRuntime::create(new CodeEditorWidget(), new StatusBarWidget(), remote: $transport->filesystem($cache->dir)));
        $api = $manager->api('mcp', $cache->dir, new PluginSettings($cache->dir, []));
        new SearchTools($api)->register();
        $search = \array_last($api->contributions()->tools->all())['handler'];

        $found = $this->call($search, 'needle');
        $this->assertSame([\realpath($cache->dir).'/src/A.php'], \array_column($found['matches'], 'path'), 'found on the server');
        $this->assertSame([], $found['warnings']);

        $this->assertSame(
            ['matches' => [], 'warnings' => ['The server could not be searched: only the files opened here were.']],
            \array_intersect_key($this->call($search, "<?php\n// needle"), ['matches' => 0, 'warnings' => 0]),
            'across lines, grep cannot: the copy here is read, and the agent told',
        );

        $transport->dropsGrep = true;
        $this->assertSame(
            ['The search on the server may have stopped early: some matches may be missing.'],
            $this->call($search, 'needle')['warnings'],
        );
    }

    /**
     * @param \Closure(array<string, mixed>, ToolCaller): (string|array<array-key, mixed>) $search
     *
     * @return array<array-key, mixed>
     */
    private function call(\Closure $search, string $query): array
    {
        $answer = null;
        EventLoop::queue(static function () use ($search, $query, &$answer): void {
            $answer = $search(['query' => $query], new ToolCaller('t', 'test'));
        });
        $this->await(static function () use (&$answer): bool {
            return null !== $answer;
        }, what: 'the tool');

        return \is_array($answer) ? $answer : [];
    }
}
