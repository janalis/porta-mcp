<?php

declare(strict_types=1);

namespace Porta\McpPlugin\Tests\Tools;

use PHPUnit\Framework\TestCase;
use Porta\McpPlugin\Tools\CoreTools;
use Porta\McpPlugin\Tools\Opener;
use Porta\McpPlugin\Tools\Presence;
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
        $server = new TempProject(['src/A.php' => "<?php\n// needle\n", 'src/B.php' => "<?php\n// needle\n"]);
        $cache = new TempProject(); // nothing opened here
        $transport = new FakeRemoteTransport($server->dir);
        $manager = new PluginManager(new EventDispatcher(), new PluginSettings($cache->dir, []));
        $manager->wireRuntime(TestPluginRuntime::create(new CodeEditorWidget(), new StatusBarWidget(), remote: $transport->filesystem($cache->dir)));
        $api = $manager->api('mcp', $cache->dir, new PluginSettings($cache->dir, []));
        new SearchTools($api)->register();
        $opener = new Opener($api, static fn (): bool => false);
        new CoreTools($api, $opener, new Presence($api, static fn (): bool => false, static fn (): bool => false, static fn (): float => 10.0))->register();
        $tools = \array_column($api->contributions()->tools->all(), 'handler', 'id');
        $search = static fn (array $arguments, ToolCaller $by): mixed => $tools['search']($arguments, $by);

        $found = $this->call($search, 'needle');
        $root = \realpath($cache->dir);
        $this->assertIsString($root);
        $hit = $root.'/src/A.php';
        $this->assertSame([$hit, $root.'/src/B.php'], \array_column($found['matches'], 'path'), 'found on the server');
        $this->assertSame([], $found['warnings']);
        $this->assertStringStartsWith('Files on the remote server: a file listed may not be fetched here yet', $found['note']);
        $this->assertSame('', \file_get_contents($hit), 'in a folder never listed here: a placeholder now');

        $this->assertSame(
            [
                'matches' => [],
                'warnings' => ['Only the files opened here were searched: the server could not take this query, or could not be reached.'],
                'note' => 'Files on disk: a file with unsaved edits in the editor may differ — read_buffer shows it as it is.',
            ],
            \array_intersect_key($this->call($search, "<?php\n// needle"), ['matches' => 0, 'warnings' => 0, 'note' => 0]),
            'across lines, grep cannot: the copy here is read, and the agent told',
        );

        $transport->dropsGrep = true;
        $this->assertSame(
            ['The search on the server may not have read everything (a file or folder it could not open, or an early stop): some matches may be missing.'],
            $this->call($search, 'needle')['warnings'],
        );

        $transport->dropsGrep = false;

        // A hit is the agent's to edit and open: fetched first, as any placeholder is.
        $this->assertSame('is a file', $this->refusal(static fn (): string => $opener->open($hit)), "this runtime's opener opens no tab, so an edit goes no further");
        $this->assertSame("<?php\n// needle\n", \file_get_contents($hit), 'but its file was fetched');
        $this->assertSame('Opened '.$hit, $this->answer(static fn (): mixed => $tools['open_file'](['path' => $hit], new ToolCaller('t', 'test'))));
        $this->assertSame(
            ['nowhere.php is not a file', 'src is not a file'],
            [
                $this->refusal(static fn (): mixed => $tools['open_file'](['path' => $cache->path('nowhere.php')], new ToolCaller('t', 'test'))),
                $this->refusal(static fn (): mixed => $tools['open_file'](['path' => $cache->path('src')], new ToolCaller('t', 'test'))),
            ],
            'what is on no side, or a folder, is no file',
        );
        $refused = static fn (\Closure $call): \Closure => static function () use ($transport, $call): mixed {
            $transport->fail['src/B.php'] = 'permission denied'; // the fake refuses once

            return $call();
        };
        $this->assertSame(
            ['Could not fetch B.php from the server', 'Could not fetch B.php from the server'],
            [
                $this->refusal($refused(static fn (): mixed => $tools['open_file'](['path' => $root.'/src/B.php'], new ToolCaller('t', 'test')))),
                $this->refusal($refused(static fn (): string => $opener->open($root.'/src/B.php'))),
            ],
            'a file there that could not be fetched is not said to be missing',
        );
    }

    /**
     * @param \Closure(array<string, mixed>, ToolCaller): mixed $search
     *
     * @return array<array-key, mixed>
     */
    private function call(\Closure $search, string $query): array
    {
        $answer = $this->answer(static fn (): mixed => $search(['query' => $query], new ToolCaller('t', 'test')));

        return \is_array($answer) ? $answer : [];
    }

    /** Whether $call, run as a tool's handler, refused its path as no file. */
    private function refusal(\Closure $call): string
    {
        return (string) $this->answer(static function () use ($call): string {
            try {
                $call();
            } catch (\InvalidArgumentException $e) {
                return (string) \preg_replace('#/\S+/#', replacement: '', subject: $e->getMessage()); // its path, the name kept
            } catch (\RuntimeException) {
                return 'is a file';
            }

            return 'opened';
        });
    }

    /** What $call answers, run in a fiber of its own as a tool's handler is. */
    private function answer(\Closure $call): mixed
    {
        $answer = null;
        EventLoop::queue(static function () use ($call, &$answer): void {
            $answer = $call();
        });
        $this->await(static function () use (&$answer): bool {
            return null !== $answer;
        }, what: 'the tool');

        return $answer;
    }
}
