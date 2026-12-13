<?php

declare(strict_types=1);

namespace Porta\McpPlugin\Tests;

use PHPUnit\Framework\TestCase;
use Porta\Config\CommandRegistry;
use Porta\Editor\Buffer;
use Porta\Editor\BufferManager;
use Porta\Editor\BufferService;
use Porta\Editor\DiagnosticSeverity;
use Porta\Editor\OpenFocus;
use Porta\Event\AgentEditing;
use Porta\Event\AgentLeft;
use Porta\Event\ChangeProposed;
use Porta\Ide;
use Porta\Lsp\Uri;
use Porta\McpPlugin\Ide\WebSocketFrames;
use Porta\McpPlugin\Tests\Support\TalksClaudeCode;
use Porta\Plugin\Lifecycle\PluginLifecycle;
use Porta\Plugin\Runtime\PluginSettings;
use Porta\Tests\Support\ClearsPortaLsp;
use Porta\Tests\Support\GitBinary;
use Porta\Tests\Support\PreservesPath;
use Porta\Tests\Support\Probe;
use Porta\Tests\Support\RunsIde;
use Porta\Tests\Support\Services;
use Porta\Tests\Support\TempProject;
use Porta\Tests\Support\Toasts;
use Porta\Tests\Support\UsesBundledPlugins;
use Porta\Tests\Support\Widgets;
use Porta\Ui\Glyphs;
use Porta\Widget\CodeEditorWidget;
use Porta\Widget\ResultsPanelWidget;
use Porta\Workbench\View\ViewRegistry;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;

/**
 * Porta as the IDE a Claude Code CLI connects to: announced in the CLI's
 * config directory, upgraded only with the token, telling the CLI which file
 * is open and what is selected, answering the CLI's own IDE tools.
 */
final class McpClaudeCodeE2eTest extends TestCase
{
    use ClearsPortaLsp;
    use GitBinary;
    use PreservesPath;
    use RunsIde;
    use TalksClaudeCode;
    use UsesBundledPlugins;

    private TempProject $config;

    private string|false $previous;

    #[\Override]
    protected function setUp(): void
    {
        $this->config = new TempProject();
        $this->previous = \getenv('CLAUDE_CONFIG_DIR');
        \putenv('CLAUDE_CONFIG_DIR='.$this->config->dir);
    }

    #[\Override]
    protected function tearDown(): void
    {
        \putenv(false === $this->previous ? 'CLAUDE_CONFIG_DIR' : 'CLAUDE_CONFIG_DIR='.$this->previous);
    }

    // @mago-expect lint:no-boolean-flag-parameter -- the one setting the saveDocument tests turn on
    private static function project(bool $allowSave = false): TempProject
    {
        return new TempProject([
            'src/A.php' => "<?php\né // a\necho 'a';\n",
            'src/B.php' => "<?php\n// second\n",
            '.porta.json' => $allowSave ? '{"enabledPlugins":["mcp"],"plugins":{"mcp":{"allowSave":true}}}' : '{"enabledPlugins":["mcp"]}',
        ]);
    }

    /** @param array<string, mixed> $message */
    private static function isSelection(array $message, string $file): bool
    {
        /** @var array{filePath?: string} $params */
        $params = $message['params'] ?? [];

        return 'selection_changed' === ($message['method'] ?? null) && \str_ends_with($params['filePath'] ?? '', $file);
    }

    public function testTheCliSeesTheOpenFileAndSelectionAndOpensFilesHere(): void
    {
        $project = self::project(allowSave: true);
        $root = (string) \realpath($project->dir);
        $a = $root.'/src/A.php';

        $this->runIde($project, $project->path('src/A.php'), [
            100 => function (Tui $tui, $terminal, Ide $ide) use ($root, $a): void {
                $lock = $this->lock($this->config->dir);
                $this->assertSame([$root], $lock['folders']);
                $this->assertSame((string) $lock['port'], \getenv('CLAUDE_CODE_SSE_PORT'), 'a claude started in the terminal connects by itself');
                $this->assertSame('true', \getenv('ENABLE_IDE_INTEGRATION'));

                // @mago-expect lint:no-literal-password -- a test fixture value, named since mago 1.60
                [, $refused] = $this->upgrade($lock['port'], self::upgradeRequest($lock['port'], token: 'wrong'));
                $this->assertStringStartsWith('HTTP/1.1 401', $refused, 'no token, no connection');

                $answer = $this->connectCli($this->config->dir);
                $this->assertStringStartsWith('HTTP/1.1 101', $answer);
                $this->assertStringContainsString("Sec-WebSocket-Protocol: mcp\r\n", $answer, 'the subprotocol it asked for');

                $this->cliNotify('ide_connected', ['pid' => 1]);
                $selection = $this->cliAwait(static fn (array $m): bool => self::isSelection($m, file: 'src/A.php'), what: 'the open file');
                $this->assertSame(
                    [
                        'text' => '',
                        'filePath' => $a,
                        'fileUrl' => 'file://'.$a,
                        'selection' => ['start' => ['line' => 0, 'character' => 0], 'end' => ['line' => 0, 'character' => 0], 'isEmpty' => true],
                    ],
                    $selection['params'],
                );
                $this->cliAwait(static fn (array $m): bool => self::isSelection($m, file: 'src/A.php'), what: 'the same, said again on the heartbeat');

                $this->assertSame(
                    [['success' => true, 'folders' => [['name' => \basename($root), 'uri' => 'file://'.$root, 'path' => $root]], 'rootPath' => $root], false],
                    $this->cliCall('getWorkspaceFolders'),
                );
                $this->assertSame([['tabs' => [['uri' => 'file://'.$a, 'isActive' => true, 'label' => 'A.php', 'languageId' => 'php', 'isDirty' => false]]], false], $this->cliCall('getOpenEditors'));
                $this->assertTrue($this->cliCall('getCurrentSelection')[0]['success']);
                $this->assertSame($a, $this->cliCall('getLatestSelection')[0]['filePath']);
                $this->assertSame([['success' => true, 'filePath' => $a, 'isDirty' => false, 'isUntitled' => false], false], $this->cliCall('checkDocumentDirty', ['filePath' => $a]));
                $this->assertFalse($this->cliCall('checkDocumentDirty', ['filePath' => $root.'/src/B.php'])[0]['success'], 'not open');
                $this->assertTrue($this->cliCall('saveDocument', ['filePath' => $a])[0]['success'], 'nothing to save is saved');
                $this->assertFalse($this->cliCall('saveDocument', ['filePath' => $root.'/src/B.php'])[0]['success']);

                $this->assertSame([[], false], $this->cliCall('getDiagnostics', ['uri' => 'file://'.$a]));
                $this->assertArrayNotHasKey(
                    'structuredContent',
                    $this->cliRequest('tools/call', ['name' => 'getDiagnostics', 'arguments' => new \stdClass()])['result'],
                    'the CLI reads these answers itself, as VS Code sends them: text alone',
                );
                Services::resolve($ide, BufferService::class)->applyDiagnostics(
                    Uri::fromPath($a),
                    [
                        2 => [['severity' => DiagnosticSeverity::Warning, 'message' => 'Unused', 'col' => 5, 'endCol' => 8, 'source' => 'phpstan']],
                        0 => [['severity' => DiagnosticSeverity::Error, 'message' => 'Boom', 'col' => 0]],
                    ],
                    owner: 'test',
                );
                $this->assertSame(
                    [
                        [[
                            'uri' => 'file://'.$a,
                            'diagnostics' => [
                                [
                                    'message' => 'Unused',
                                    'severity' => 'Warning',
                                    'range' => ['start' => ['line' => 2, 'character' => 5], 'end' => ['line' => 2, 'character' => 8]],
                                    'source' => 'phpstan',
                                ],
                                ['message' => 'Boom', 'severity' => 'Error', 'range' => ['start' => ['line' => 0, 'character' => 0], 'end' => ['line' => 0, 'character' => 0]]],
                            ],
                        ]],
                        false,
                    ],
                    $this->cliCall('getDiagnostics'),
                    'every open file, as VS Code reports them',
                );
                $this->assertSame(['CLOSED_0_DIFF_TABS', false], $this->cliCall('closeAllDiffTabs'));
                $this->assertSame(['filePath is required', true], $this->cliCall('checkDocumentDirty'));
                $this->assertSame(['File not found: '.$root.'/nope.php', true], $this->cliCall('openFile', ['filePath' => $root.'/nope.php']));

                // The CLI opens a file here, at the text it names; the selection follows.
                $this->assertSame(['Opened file: '.$root.'/src/B.php', false], $this->cliCall('openFile', ['filePath' => $root.'/src/B.php', 'startText' => 'second']));
                $moved = $this->cliAwait(static fn (array $m): bool => self::isSelection($m, file: 'src/B.php'), what: 'the selection in the file just opened');
                $this->assertSame(1, $moved['params']['selection']['start']['line']);
                $this->cliCall('openFile', ['filePath' => $a]);
                $this->cliAwait(static fn (array $m): bool => self::isSelection($m, file: 'src/A.php'), what: 'back to A');
            },
            200 => function (Tui $tui, $terminal, Ide $ide) use ($a): void {
                $tui->handleInput("\x1b[1;2B"); // shift+down: the first line selected
                $selected = $this->cliAwait(static fn (array $m): bool => self::isSelection($m, file: 'src/A.php') && false === $m['params']['selection']['isEmpty'], what: 'the selection');
                $this->assertSame("<?php\n", $selected['params']['text']);
                $this->assertSame(['line' => 1, 'character' => 0], $selected['params']['selection']['end']);

                // "Send selection to Claude Code": an @ mention of those lines.
                Services::resolve($ide, CommandRegistry::class)->run('mcp:mention_in_claude');
                $mention = $this->cliAwait(static fn (array $m): bool => 'at_mentioned' === ($m['method'] ?? null), what: 'the mention');
                $this->assertSame(['filePath' => $a, 'lineStart' => 0, 'lineEnd' => 0], $mention['params'], 'the line it ends at the start of is not in it');
                $tui->handleInput("\x1b[1;2C"); // shift+right: into the second line
                Services::resolve($ide, CommandRegistry::class)->run('mcp:mention_in_claude');
                $mention = $this->cliAwait(static fn (array $m): bool => 'at_mentioned' === ($m['method'] ?? null), what: 'the mention, a character on');
                $this->assertSame(['filePath' => $a, 'lineStart' => 0, 'lineEnd' => 1], $mention['params']);
                $tui->handleInput("\x1b[B"); // the selection cleared
                $this->cliAwait(static fn (array $m): bool => self::isSelection($m, file: 'src/A.php') && true === $m['params']['selection']['isEmpty'], what: 'no selection');
                Services::resolve($ide, CommandRegistry::class)->run('mcp:mention_in_claude');
                $this->assertSame(['filePath' => $a], $this->cliAwait(static fn (array $m): bool => 'at_mentioned' === ($m['method'] ?? null), what: 'a mention of the file')['params']);

                // The transport's own frames.
                $this->cliWrite(self::clientFrame('beat', WebSocketFrames::PING));
                $this->assertSame('beat', $this->cliAwaitFrame(WebSocketFrames::PONG, what: 'the pong'));
                $this->cliWrite(self::clientFrame('ignored', WebSocketFrames::PONG).self::clientFrame("\x03\xE8bye", WebSocketFrames::CLOSE));
                $this->assertSame("\x03\xE8", $this->cliAwaitFrame(WebSocketFrames::CLOSE, what: 'the close answered'));
                $this->await($this->cliClosed(...), what: 'the hang-up');

                Services::resolve($ide, CommandRegistry::class)->run('mcp:mention_in_claude');
                $this->assertContains('No Claude Code is connected — run /ide in claude, or start claude in the terminal', Toasts::all($ide));
            },
        ]);

        $this->assertSame([], \glob($this->config->dir.'/ide/*.lock'), 'the lock file goes with the IDE');
        $this->assertFalse(\getenv('CLAUDE_CODE_SSE_PORT'));
    }

    public function testAClientThatMisbehavesIsHungUpOnAndTheSettingTurnsItOffAndOn(): void
    {
        $project = self::project();

        $this->runIde($project, file: null, steps: [
            100 => function (Tui $tui, $terminal, Ide $ide): void {
                $lock = $this->lock($this->config->dir);

                // A handshake in pieces, with a frame riding its last one.
                $request = self::upgradeRequest($lock['port'], $lock['token'], extra: '');
                $stream = \stream_socket_client('tcp://127.0.0.1:'.$lock['port'], timeout: 1.0);
                $this->assertNotFalse($stream);
                \stream_set_blocking($stream, enable: false);
                $this->cli = $stream;
                $this->cliFrames = new WebSocketFrames();
                $this->cliWrite(\substr($request, offset: 0, length: 40));
                $this->cliWrite(\substr($request, offset: 40).self::clientFrame('{"jsonrpc":"2.0","id":7,"method":"ping"}'));
                $head = '';
                $this->await(static function () use ($stream, &$head): bool {
                    $head .= \fread($stream, length: 8192);

                    return \str_contains($head, "\r\n\r\n");
                }, what: 'the split handshake answered');
                $this->assertStringStartsWith('HTTP/1.1 101', $head);
                $this->assertStringNotContainsString('Sec-WebSocket-Protocol', $head, 'not asked, not named');
                $this->cliInbox = $this->cliFrames->feed(\explode("\r\n\r\n", $head, limit: 2)[1]);
                $this->assertSame(7, $this->cliAwait(static fn (array $m): bool => 7 === ($m['id'] ?? null), what: 'the ping that rode the handshake')['id']);
                $this->assertSame([['success' => false, 'message' => 'No active editor found'], false], $this->cliCall('getCurrentSelection'), 'nothing open');
                $this->assertSame([['success' => false, 'message' => 'No active editor found'], false], $this->cliCall('getLatestSelection'));
                Services::resolve($ide, CommandRegistry::class)->run('mcp:mention_in_claude');
                $this->assertContains('No Claude Code is connected — run /ide in claude, or start claude in the terminal', Toasts::all($ide), 'no file in front: nothing is mentioned');

                // A frame past the cap: not a message this server is for.
                $this->cliWrite("\x81\xFF".\pack('J', 20_000_000).'mask');
                $this->await($this->cliClosed(...), what: 'the oversized frame hung up on');

                // Headers that never end.
                [$endless] = $this->upgrade($lock['port'], \str_repeat('X', times: 20_000));
                $this->cli = $endless;
                $this->await($this->cliClosed(...), what: 'the endless handshake hung up on');

                // Turned off live: unannounced, unlistened; on again: a new lock.
                $lifecycle = Services::resolve($ide, PluginLifecycle::class);
                $settings = Probe::get(Probe::get($lifecycle, property: 'plugins'), property: 'settings');
                $this->assertInstanceOf(PluginSettings::class, $settings);
                $settings->change('mcp', key: 'claudeCode', value: false);
                $lifecycle->onPluginSettingChanged('mcp', key: 'claudeCode', value: false);
                $this->assertSame([], \glob($this->config->dir.'/ide/*.lock'));
                $this->assertFalse(\getenv('CLAUDE_CODE_SSE_PORT'));
                $settings->change('mcp', key: 'claudeCode', value: true);
                $lifecycle->onPluginSettingChanged('mcp', key: 'claudeCode', value: true);
                $this->assertCount(1, (array) \glob($this->config->dir.'/ide/*.lock'));
            },
        ]);
    }

    public function testWhereItCannotBeAnnouncedTheUserIsTold(): void
    {
        \putenv('CLAUDE_CONFIG_DIR='.$this->config->write('not-a-dir', content: 'x'));
        $project = self::project();

        $this->runIde($project, $project->path('src/A.php'), [
            100 => function (Tui $tui, $terminal, Ide $ide): void {
                $this->assertContains('The Claude Code connection could not be announced: '.$this->config->dir.'/not-a-dir/ide could not be created', Toasts::all($ide));

                $lifecycle = Services::resolve($ide, PluginLifecycle::class);
                $settings = Probe::get(Probe::get($lifecycle, property: 'plugins'), property: 'settings');
                $this->assertInstanceOf(PluginSettings::class, $settings);
                $settings->change('mcp', key: 'claudeCode', value: false);
                $lifecycle->onPluginSettingChanged('mcp', key: 'claudeCode', value: false);
                $settings->change('mcp', key: 'claudeCode', value: true);
                $lifecycle->onPluginSettingChanged('mcp', key: 'claudeCode', value: true);
                $this->assertCount(2, \array_filter(Toasts::all($ide), static fn (string $toast): bool => \str_contains($toast, 'could not be announced')), 'turned on again, told again');
            },
        ]);
    }

    /**
     * Send an openDiff and wait until Porta asks the user about it; the
     * request's id, to read the verdict with.
     */
    private function propose(Tui $tui, VirtualTerminal $terminal, string $path, string $text, string $tab): int
    {
        $id = ++$this->cliId;
        $terminal->clearOutput();
        $this->cliWrite(self::clientFrame(\json_encode(
            [
                'jsonrpc' => '2.0',
                'id' => $id,
                'method' => 'tools/call',
                'params' => ['name' => 'openDiff', 'arguments' => ['old_file_path' => $path, 'new_file_path' => $path, 'new_file_contents' => $text, 'tab_name' => $tab]],
            ],
            \JSON_THROW_ON_ERROR,
        )));
        $this->awaitPainted($tui, $terminal, 'Claude proposes changes to '.\basename($path));

        return $id;
    }

    /** @return list<string> the verdict's text blocks */
    private function verdict(int $id): array
    {
        /** @var array{result: array{content: list<array{text: string}>}} $answer */
        $answer = $this->cliAwait(static fn (array $m): bool => $id === ($m['id'] ?? null), what: 'the verdict');

        return \array_column($answer['result']['content'], 'text');
    }

    public function testEachToolSaysWhatItTakes(): void
    {
        $project = self::project();

        $this->runIde($project, $project->path('src/A.php'), [
            100 => function (): void {
                $this->connectCli($this->config->dir);
                // What each tool takes, as the CLI reads it from tools/list.
                $file = ['type' => 'object', 'properties' => ['filePath' => ['type' => 'string']], 'required' => ['filePath']];
                $none = ['type' => 'object', 'properties' => []];
                $this->assertSame(
                    [
                        'openFile' => [
                            'type' => 'object',
                            'properties' => [
                                'filePath' => ['type' => 'string'],
                                'preview' => ['type' => 'boolean'],
                                'startText' => ['type' => 'string'],
                                'endText' => ['type' => 'string'],
                                'selectToEndOfLine' => ['type' => 'boolean'],
                                'makeFrontmost' => ['type' => 'boolean'],
                            ],
                            'required' => ['filePath'],
                        ],
                        'getCurrentSelection' => $none,
                        'getLatestSelection' => $none,
                        'getOpenEditors' => $none,
                        'getWorkspaceFolders' => $none,
                        'getDiagnostics' => ['type' => 'object', 'properties' => ['uri' => ['type' => 'string']]],
                        'checkDocumentDirty' => $file,
                        'saveDocument' => $file,
                        'openDiff' => [
                            'type' => 'object',
                            'properties' => [
                                'old_file_path' => ['type' => 'string'],
                                'new_file_path' => ['type' => 'string'],
                                'new_file_contents' => ['type' => 'string'],
                                'tab_name' => ['type' => 'string'],
                            ],
                            'required' => ['old_file_path', 'new_file_path', 'new_file_contents', 'tab_name'],
                        ],
                        'close_tab' => ['type' => 'object', 'properties' => ['tab_name' => ['type' => 'string']]],
                        'closeAllDiffTabs' => $none,
                    ],
                    \array_column($this->cliRequest('tools/list')['result']['tools'], 'inputSchema', 'name'),
                );
            },
        ]);
    }

    public function testASelectionCountsUtf16UnitsAndAnOpenWithNoTextKeepsTheCaret(): void
    {
        $project = self::project();
        $root = (string) \realpath($project->dir);

        $this->runIde($project, $project->path('src/A.php'), [
            100 => function (Tui $tui, $terminal, Ide $ide) use ($root): void {
                $this->connectCli($this->config->dir);
                $tui->handleInput("\x1b[1;2B"); // shift+down, then shift+right: past the é
                $tui->handleInput("\x1b[1;2C");
                $across = $this->cliAwait(
                    static fn (array $m): bool => self::isSelection($m, file: 'src/A.php') && 1 === ($m['params']['selection']['end']['line'] ?? null),
                    what: 'the selection past the é',
                );
                $this->assertSame(['line' => 1, 'character' => 1], $across['params']['selection']['end'], 'é is two bytes and one UTF-16 unit');
                $this->assertSame("<?php\né", $across['params']['text']);

                $this->cliCall('openFile', ['filePath' => $root.'/src/B.php', 'startText' => 'second']);
                $this->cliCall('openFile', ['filePath' => $root.'/src/B.php']);
                $this->assertSame(1, Services::resolve($ide, BufferManager::class)->get($root.'/src/B.php')?->document->cursorLine, 'no text named: the caret stays where it is');
            },
        ]);
    }

    /** "Let agents save files" off — the default — covers Claude Code's saveDocument as it does save_buffer. */
    public function testSaveDocumentObeysTheSaveSetting(): void
    {
        $project = self::project();
        $root = (string) \realpath($project->dir);
        $a = $root.'/src/A.php';

        $this->runIde($project, $project->path('src/A.php'), [
            100 => function (Tui $tui, $terminal, Ide $ide) use ($a): void {
                $this->connectCli($this->config->dir);
                Widgets::editor($tui)->getDocument()->insert('// unsaved ');

                $answer = $this->cliCall('saveDocument', ['filePath' => $a])[0];

                $this->assertSame([false, false], [$answer['success'], $answer['saved']]);
                $this->assertStringContainsString('Saving is off', (string) $answer['message']);
                $this->assertStringNotContainsString('// unsaved', (string) \file_get_contents($a), 'nothing written');
            },
        ]);
    }

    public function testDiagnosticsAreEveryFilesOrTheOneAskedAbout(): void
    {
        $project = self::project(allowSave: true);
        $root = (string) \realpath($project->dir);
        $a = $root.'/src/A.php';

        $this->runIde($project, $project->path('src/A.php'), [
            100 => function (Tui $tui, $terminal, Ide $ide) use ($root, $a): void {
                $this->connectCli($this->config->dir);
                $this->assertSame(
                    [['success' => false, 'message' => 'Document not open: '.$root.'/src/B.php'], false],
                    $this->cliCall('checkDocumentDirty', ['filePath' => $root.'/src/B.php']),
                    'not open',
                );
                $this->assertSame(
                    [['success' => true, 'filePath' => $a, 'saved' => true, 'message' => 'Document saved successfully'], false],
                    $this->cliCall('saveDocument', ['filePath' => $a]),
                    'nothing to save is saved',
                );
                $unsaved = $this->cliCall('saveDocument', ['filePath' => $root.'/src/B.php'])[0];
                $this->assertSame([false, false], [$unsaved['success'], $unsaved['saved']]);
                Services::resolve($ide, BufferService::class)->applyDiagnostics(Uri::fromPath($a), [0 => [['severity' => DiagnosticSeverity::Error, 'message' => 'Boom', 'col' => 0]]], owner: 'test');
                Services::resolve($ide, BufferService::class)->openFile($root.'/src/B.php', OpenFocus::Background);
                Services::resolve($ide, BufferService::class)->applyDiagnostics(
                    Uri::fromPath($root.'/src/B.php'),
                    [1 => [['severity' => DiagnosticSeverity::Hint, 'message' => 'Note', 'col' => 0]]],
                    owner: 'test',
                );
                $this->assertSame(['file://'.$a, 'file://'.$root.'/src/B.php'], \array_column($this->cliCall('getDiagnostics')[0], 'uri'), 'each file with some');
                $this->assertSame(['file://'.$a], \array_column($this->cliCall('getDiagnostics', ['uri' => 'file://'.$a])[0], 'uri'), 'the one asked about, alone');
            },
        ]);
    }

    public function testAProposedChangeIsShownInTheFileAndWaitsForTheUsersVerdict(): void
    {
        $project = new TempProject([
            'src/A.php' => "<?php\n// one\n// two\n// three\n",
            'src/B.php' => "<?php\n",
            '.porta.json' => '{"enabledPlugins":["mcp"]}',
        ]);
        $root = (string) \realpath($project->dir);
        $a = $root.'/src/A.php';

        $this->runIde($project, $project->path('src/B.php'), [
            100 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($root, $a): void {
                $this->connectCli($this->config->dir);
                $buffers = Services::resolve($ide, BufferManager::class);
                $offered = [];
                Services::resolve($ide, EventDispatcherInterface::class)->addListener(ChangeProposed::class, static function (ChangeProposed $proposal) use (&$offered): void {
                    $offered[] = [$proposal->path, $proposal->proposedPath, (string) \file_get_contents($proposal->proposedPath)];
                });
                $this->assertSame(['new_file_path is required', true], $this->cliCall('openDiff'));
                $this->assertSame(['new_file_contents is required', true], $this->cliCall('openDiff', ['new_file_path' => $a]));
                $this->assertSame(['new_file_contents is required', true], $this->cliCall('openDiff', ['old_file_path' => $a]), 'the old path stands in for a missing new one');
                $this->assertTrue(
                    $this->cliCall('openDiff', ['new_file_path' => $a.'/inside/a/file.php', 'new_file_contents' => 'x', 'tab_name' => 'x'])[1],
                    'a file that cannot be made is the caller\'s error',
                );
                $this->assertSame(
                    ['src already exists', true],
                    $this->cliCall('openDiff', ['new_file_path' => $root.'/src', 'new_file_contents' => 'x', 'tab_name' => 'x']),
                    'a folder is not a file to propose',
                );

                // The same text proposed: shown, nothing to change, still the user's call.
                $id = $this->propose($tui, $terminal, $root.'/src/B.php', text: "<?php\n", tab: 'B.php (same)');
                $this->assertContains('Claude proposes changes to B.php — Ctrl+Alt+Y keep · Ctrl+Alt+U put back', Toasts::all($ide), 'shown side by side, it is settled by keys');
                $this->assertFalse($buffers->get($root.'/src/B.php')?->isDirty());
                $this->awaitPainted($tui, $terminal, needle: 'No difference: the proposal is the text as it is');
                $tui->handleInput("\x1b\x15"); // ctrl+alt+u: put back
                $this->assertSame(['DIFF_REJECTED', 'B.php (same)'], $this->verdict($id));
                $this->assertContains('Put B.php back as it was', Toasts::all($ide));

                // Accepted, after the user touched it up: answered as it stands, for the CLI to write.
                $id = $this->propose($tui, $terminal, $a, text: "<?php\n// one\n// TWO\n// three\n", tab: 'A.php (edit)');
                $this->assertSame($a, $buffers->active()?->path, 'brought forward to be read');
                $this->assertSame("<?php\n// one\n// TWO\n// three\n", $buffers->get($a)?->document->getText());
                $this->assertSame(2, $buffers->get($a)?->document->cursorLine, 'the caret on the change');
                $this->assertSame(
                    [2 => [['col' => 0, 'label' => Glyphs::AGENT.' Claude Code', 'slot' => 0]]],
                    Services::resolve($ide, CodeEditorWidget::class)->decorations->remoteCaretsIn($a),
                    'Claude Code shows at its change, as any agent does',
                );
                $this->assertSame([$root.'/src/B.php', $a], \array_column($offered, 0), 'each proposal offered side by side: the file as it is…');
                $this->assertSame(['A.php', "<?php\n// one\n// TWO\n// three\n"], [\basename($offered[1][1]), $offered[1][2]], '…and a copy of the proposal, under its name');
                $this->awaitPainted($tui, $terminal, needle: '- // two');
                $this->awaitPainted($tui, $terminal, needle: '+ // TWO');
                $this->assertStringContainsString('// one', \implode("\n", $this->screenGrid($tui, $terminal)), 'with the line before it');
                $buffers->get($a)?->document->insert('!');
                $tui->handleInput("\x1b\x19"); // ctrl+alt+y: keep
                $this->assertContains('Kept Claude\'s change to A.php', Toasts::all($ide));
                $this->assertSame(['FILE_SAVED', "<?php\n// one\n!// TWO\n// three\n"], $this->verdict($id));
                $this->assertSame("<?php\n// one\n// two\n// three\n", \file_get_contents($a), 'not saved: the CLI refuses to write a file changed since Claude read it');
                \file_put_contents($a, data: "<?php\n// one\n!// TWO\n// three\n"); // as the CLI then does
                \clearstatcache();
                $ide->pollFilesystem();
                $this->assertFalse($buffers->get($a)?->isDirty(), 'the buffer holds what was written: saved');
                $this->assertFileDoesNotExist($offered[1][1], 'the copy goes with the verdict');
                $this->assertDirectoryDoesNotExist(\dirname($offered[1][1]));

                // Rejected: the old text back.
                $id = $this->propose($tui, $terminal, $a, text: "<?php\n", tab: 'A.php (cut)');
                $this->assertSame("<?php\n", $buffers->get($a)?->document->getText(), 'lines at the end go, newline and all');
                $tui->handleInput("\x1b\x15"); // ctrl+alt+u
                $this->assertSame(['DIFF_REJECTED', 'A.php (cut)'], $this->verdict($id));
                $this->assertSame("<?php\n// one\n!// TWO\n// three\n", $buffers->get($a)?->document->getText());
                $this->assertFalse($buffers->get($a)?->isDirty(), 'back to what is on disk');

                // A second proposal under the same tab replaces the first.
                $first = $this->propose($tui, $terminal, $a, text: "<?php\n// first\n", tab: 'A.php');
                $second = $this->propose($tui, $terminal, $a, text: "<?php\n// second\n", tab: 'A.php');
                $this->assertSame(['DIFF_REJECTED', 'A.php'], $this->verdict($first));
                $this->assertSame("<?php\n// second\n", $buffers->get($a)?->document->getText(), 'shown from the file as it was');
                $terminal->clearOutput();
                Services::resolve($ide, CommandRegistry::class)->run('mcp:review_claude_change');
                $this->awaitPainted($tui, $terminal, needle: 'Accept — keep and save');
                $this->assertNotContains('No change from Claude is waiting', Toasts::all($ide), 'one was');
                $this->assertSame(['CLOSED_1_DIFF_TABS', false], $this->cliCall('closeAllDiffTabs'));
                $this->assertSame(['DIFF_REJECTED', 'A.php'], $this->verdict($second));
                $saved = \file_get_contents($a);
                $tui->handleInput("\r"); // Accept, on a question whose proposal is gone
                $this->assertSame($saved, \file_get_contents($a), 'a stale answer changes nothing');
                $this->assertSame(['TAB_CLOSED', false], $this->cliCall('close_tab', ['tab_name' => 'A.php']));
                Services::resolve($ide, CommandRegistry::class)->run('mcp:review_claude_change');
                $this->assertContains('No change from Claude is waiting', Toasts::all($ide));
                $nothing = static fn (): int => \count(\array_filter(Toasts::all($ide), static fn (string $toast): bool => 'No change from Claude is waiting' === $toast));
                $before = $nothing();
                $tui->handleInput("\x1b\x19"); // the keys, with nothing waiting
                $this->assertGreaterThan($before, $nothing(), 'keep says so');
                $before = $nothing();
                $tui->handleInput("\x1b\x15");
                $this->assertGreaterThan($before, $nothing(), 'and put back');

                // Unsaved edits here are not what the CLI proposed against.
                $buffers->get($a)?->document->insert('x');
                $this->cliWrite(self::clientFrame(\json_encode(
                    [
                        'jsonrpc' => '2.0',
                        'id' => 99,
                        'method' => 'tools/call',
                        'params' => ['name' => 'openDiff', 'arguments' => ['old_file_path' => $a, 'new_file_path' => $a, 'new_file_contents' => 'x', 'tab_name' => 'dirty']],
                    ],
                    \JSON_THROW_ON_ERROR,
                )));
                $this->assertSame(['DIFF_REJECTED', 'dirty'], $this->verdict(99));
                $this->assertContains('Claude proposed a change to A.php, which has unsaved edits here — save or discard them, then ask again', Toasts::all($ide));

                // Side by side turned off: the file and the dock alone.
                $lifecycle = Services::resolve($ide, PluginLifecycle::class);
                $settings = Probe::get(Probe::get($lifecycle, property: 'plugins'), property: 'settings');
                $this->assertInstanceOf(PluginSettings::class, $settings);
                $settings->change('mcp', key: 'claudeSideBySide', value: false);
                $before = \count($offered);
                $id = $this->propose($tui, $terminal, $root.'/src/B.php', text: "<?php\n// quiet\n", tab: 'B.php (quiet)');
                $tui->handleInput("\x1b[B");
                $tui->handleInput("\r");
                $this->assertSame(['DIFF_REJECTED', 'B.php (quiet)'], $this->verdict($id));
                $this->assertCount($before, $offered, 'nothing offered side by side');

                $this->goingTakesItsProposalAndItsMarks($tui, $terminal, $ide, $root);
            },
        ]);
    }

    /** The client going takes its pending proposal with it — and itself from among the agents at work. */
    private function goingTakesItsProposalAndItsMarks(Tui $tui, VirtualTerminal $terminal, Ide $ide, string $root): void
    {
        $buffers = Services::resolve($ide, BufferManager::class);
        $buffers->get($root.'/src/A.php')?->document->undo();
        $this->propose($tui, $terminal, $root.'/src/B.php', text: "<?php\n// gone\n", tab: 'B.php');
        $editor = Services::resolve($ide, CodeEditorWidget::class);
        $this->assertNotSame([], $editor->decorations->remoteCaretsIn($root.'/src/B.php'), 'Claude Code at its change');
        $left = [];
        Services::resolve($ide, EventDispatcherInterface::class)->addListener(AgentLeft::class, static function (AgentLeft $event) use (&$left): void {
            $left[] = $event->agent;
        });
        $this->assertIsResource($this->cli);
        \fclose($this->cli);
        $this->await(static fn (): bool => "<?php\n" === $buffers->get($root.'/src/B.php')?->document->getText(), what: 'the proposal withdrawn');
        $this->await(static fn (): bool => [] === $editor->decorations->remoteCaretsIn($root.'/src/B.php'), what: 'its marks gone with it');
        $this->await(static fn (): bool => [] !== $left, what: 'and it gone from among the agents at work');
    }

    public function testTheDockSpellsTheChangeLineByLineAndLetsItGoOnceSettled(): void
    {
        $project = new TempProject([
            'src/A.php' => "<?php\n// one\n// two\n// three\n",
            '.porta.json' => '{"enabledPlugins":["mcp"]}',
        ]);
        $a = (string) \realpath($project->path('src/A.php'));

        $this->runIde($project, $project->path('src/A.php'), [
            100 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($a): void {
                $this->connectCli($this->config->dir);
                $kept = [];
                Services::resolve($ide, EventDispatcherInterface::class)->addListener(AgentEditing::class, static function (AgentEditing $before) use (&$kept): void {
                    $kept[] = [$before->path, $before->previousText];
                });
                $dock = static fn (): array => \array_map(
                    static fn (array $row): array => [$row['path'], $row['line'], $row['text']],
                    Probe::get(Services::resolve($ide, ResultsPanelWidget::class), property: 'results'),
                );

                $id = $this->propose($tui, $terminal, $a, text: "<?php\n// one\n", tab: 'same');
                $tui->handleInput("\x1b\x15"); // put back
                $this->verdict($id);
                $id = $this->propose($tui, $terminal, $a, text: "<?php\n// one\n// two\n// three\n", tab: 'unchanged');
                $this->assertSame(
                    [
                        ['', 0, 'unchanged'],
                        ['', 0, 'No difference: the proposal is the text as it is'],
                    ],
                    $dock(),
                );
                $tui->handleInput("\x1b\x15");
                $this->verdict($id);

                $id = $this->propose($tui, $terminal, $a, text: "<?php\n// one\n// TWO\n// 2b\n// three\n", tab: 'edit');
                $this->assertSame(
                    [
                        ['',          0, 'edit'],
                        ['src/A.php', 0, '  <?php'],
                        ['src/A.php', 1, '  // one'],
                        ['src/A.php', 2, '- // two'],
                        ['src/A.php', 2, '+ // TWO'],
                        ['src/A.php', 3, '+ // 2b'],
                        ['src/A.php', 4, '  // three'],
                        ['src/A.php', 5, '  '],
                    ],
                    $dock(),
                    'the tab, two lines of context, what goes, what comes — each at its own line — and two more',
                );
                $this->assertSame([[$a, "<?php\n// one\n// two\n// three\n"]], $kept, 'the file as it was, handed on for recovery, once');
                $tui->handleInput("\x1b\x19"); // keep
                $this->assertSame('FILE_SAVED', $this->verdict($id)[0]);
                $this->assertSame([], $dock(), 'settled: the dock lets the change go');
                $this->assertSame("<?php\n// one\n// TWO\n// 2b\n// three\n", Services::resolve($ide, BufferManager::class)->get($a)?->document->getText(), 'kept is kept: nothing put back after');
            },
        ]);
    }

    /**
     * A CRLF file with a byte-order mark, proposed in its own shape — as the
     * CLI sends it, having read the file. The buffer holds neither, so the
     * proposal is held the same way before it is compared: compared raw, every
     * line differed, the mark went in as a character, and the text handed back
     * to be written was LF. Kept, it goes back in the shape it came.
     */
    public function testACrlfMarkedFileIsComparedAndHandedBackInItsOwnShape(): void
    {
        $project = new TempProject([
            'src/A.php' => "\u{FEFF}<?php\r\n// one\r\n// two\r\n",
            '.porta.json' => '{"enabledPlugins":["mcp"]}',
        ]);
        $a = (string) \realpath($project->path('src/A.php'));

        $this->runIde($project, $project->path('src/A.php'), [
            100 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($a): void {
                $this->connectCli($this->config->dir);
                $dock = static fn (): array => \array_column(Probe::get(Services::resolve($ide, ResultsPanelWidget::class), property: 'results'), column_key: 'text');

                $id = $this->propose($tui, $terminal, $a, text: "\u{FEFF}<?php\r\n// one\r\n// TWO\r\n", tab: 'crlf');

                $this->assertSame(['crlf', '  <?php', '  // one', '- // two', '+ // TWO', '  '], $dock(), 'one line changed, not all of them');
                $this->assertSame("<?php\n// one\n// TWO\n", Services::resolve($ide, BufferManager::class)->get($a)?->document->getText(), 'no mark, no CR in the text');
                $tui->handleInput("\x1b\x19"); // keep
                $this->assertSame(['FILE_SAVED', "\u{FEFF}<?php\r\n// one\r\n// TWO\r\n"], $this->verdict($id), 'handed back as the file is written');
            },
        ]);
    }

    /**
     * Kept as sent, LF, for a CRLF file — or CRLF for an LF one: the same
     * text, but the CLI's write of it rewrites every line ending — a write still to come, waited for. Shown
     * before it lands, the one after had it land under its tab, said as a
     * change on disk and remembered as one under the user's edits.
     */
    public function testAChangeKeptThatChangesOnlyLineEndingsIsWaitedFor(): void
    {
        $project = new TempProject(['src/A.php' => "<?php\r\n// one\r\n", '.porta.json' => '{"enabledPlugins":["mcp"]}']);
        $a = (string) \realpath($project->path('src/A.php'));

        $this->runIde($project, $project->path('src/A.php'), [
            100 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($a): void {
                $this->connectCli($this->config->dir);
                $buffers = Services::resolve($ide, BufferManager::class);
                $same = $this->propose($tui, $terminal, $a, text: "<?php\n// one\n", tab: 'same');
                $tui->handleInput("\x1b\x19"); // keep
                $this->assertSame(['FILE_SAVED', "<?php\n// one\n"], $this->verdict($same));
                $this->assertSame(['DIFF_REJECTED', 'early'], $this->proposeTurnedDown($a, text: "<?php\n// early\n", tab: 'early'), 'its write still to come');
                \file_put_contents($a, data: "<?php\n// one\n"); // as the CLI then does
                \clearstatcache();
                $ide->pollFilesystem();

                $next = $this->propose($tui, $terminal, $a, text: "<?php\n// next\n", tab: 'next');
                $tui->handleInput("\x1b\x15"); // put back
                $this->assertSame(['DIFF_REJECTED', 'next'], $this->verdict($next));
                $this->assertSame("<?php\n// one\n", \file_get_contents($a), 'as the CLI wrote it');
                $this->assertFalse($buffers->get($a)?->diskChangedUnderEdit, 'no change on disk under edits');
                $this->assertSame([], \array_filter(Toasts::all($ide), static fn (string $toast): bool => \str_contains($toast, 'disk')), 'nothing said of one');

                // And the other way: CRLF sent for what is LF now.
                $back = $this->propose($tui, $terminal, $a, text: "<?php\r\n// one\r\n", tab: 'back');
                $tui->handleInput("\x1b\x19");
                $this->assertSame(['FILE_SAVED', "<?php\r\n// one\r\n"], $this->verdict($back));
                $this->assertSame(['DIFF_REJECTED', 'late'], $this->proposeTurnedDown($a, text: "<?php\n// late\n", tab: 'late'), 'that write still to come too');
                \file_put_contents($a, data: "<?php\r\n// one\r\n");
                \clearstatcache();
                $ide->pollFilesystem();

                // Saved here before it was kept: the CLI refuses to write over a
                // file changed since it read it — no write is coming, none waited for.
                $saved = $this->propose($tui, $terminal, $a, text: "<?php\n// saved\n", tab: 'saved');
                $open = $buffers->get($a);
                $this->assertInstanceOf(Buffer::class, $open);
                $this->assertTrue(Services::resolve($ide, BufferService::class)->saveBuffer($open));
                $tui->handleInput("\x1b\x19");
                $this->assertSame(['FILE_SAVED', "<?php\n// saved\n"], $this->verdict($saved));
                $after = $this->propose($tui, $terminal, $a, text: "<?php\n// after\n", tab: 'after');
                $tui->handleInput("\x1b\x15");
                $this->assertSame(['DIFF_REJECTED', 'after'], $this->verdict($after), 'shown, not turned down');
            },
        ]);
    }

    /**
     * Kept as Claude read it, when it proposed otherwise — edited back here,
     * a new file emptied — the CLI denies its own Edit or Write and writes
     * nothing (measured): it is answered put back, and no write is waited for.
     */
    public function testAProposalEditedBackToItsFileIsPutBackNotKept(): void
    {
        $project = new TempProject(['src/A.php' => "<?php\r\n// one\r\n", '.porta.json' => '{"enabledPlugins":["mcp"]}']);
        $a = (string) \realpath($project->path('src/A.php'));

        $this->runIde($project, $project->path('src/A.php'), [
            100 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($a): void {
                $this->connectCli($this->config->dir);
                $two = $this->propose($tui, $terminal, $a, text: "<?php\n// two\n", tab: 'two');
                $open = Services::resolve($ide, BufferManager::class)->get($a);
                $this->assertInstanceOf(Buffer::class, $open);
                $open->document->selectAll();
                $open->document->insert("<?php\n// one\n");
                $tui->handleInput("\x1b\x19"); // keep
                $this->assertSame(['DIFF_REJECTED', 'two'], $this->verdict($two));
                $this->assertSame("<?php\r\n// one\r\n", \file_get_contents($a), 'the file as it was');
                $this->assertContains('Put A.php back as it was', Toasts::all($ide));

                $next = $this->propose($tui, $terminal, $a, text: "<?php\n// next\n", tab: 'next');
                $tui->handleInput("\x1b\x15");
                $this->assertSame(['DIFF_REJECTED', 'next'], $this->verdict($next), 'shown, not turned down');

                // A new file emptied: nothing, as before it — the CLI turns that down too (measured).
                $d = \dirname($a).'/D.php';
                $new = $this->propose($tui, $terminal, $d, text: "<?php\n// d\n", tab: 'new');
                $made = Services::resolve($ide, BufferManager::class)->get($d);
                $this->assertInstanceOf(Buffer::class, $made);
                $made->document->selectAll();
                $made->document->deleteSelection();
                $tui->handleInput("\x1b\x19");
                $this->assertSame(['DIFF_REJECTED', 'new'], $this->verdict($new));
                $this->assertFileDoesNotExist($d);
                $again = $this->propose($tui, $terminal, $d, text: "<?php\n// again\n", tab: 'again');
                $tui->handleInput("\x1b\x15");
                $this->assertSame(['DIFF_REJECTED', 'again'], $this->verdict($again), 'shown, not turned down');
            },
        ]);
    }

    /**
     * Proposed as LF with no mark, for a CRLF file that has one: the side-by-side
     * copy is set beside the file on disk, so it takes the file's shape — or
     * every line of the comparison differs, and the one real edit hides.
     */
    public function testTheSideBySideCopyTakesTheShapeOfTheFileItIsComparedWith(): void
    {
        $project = new TempProject([
            'src/A.php' => "\u{FEFF}<?php\r\n// one\r\n// two\r\n",
            '.porta.json' => '{"enabledPlugins":["mcp"]}',
        ]);
        $a = (string) \realpath($project->path('src/A.php'));

        $this->runIde($project, $project->path('src/A.php'), [
            100 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($a): void {
                $this->connectCli($this->config->dir);
                $copies = [];
                Services::resolve($ide, EventDispatcherInterface::class)->addListener(ChangeProposed::class, static function (ChangeProposed $proposal) use (&$copies): void {
                    $copies[] = (string) \file_get_contents($proposal->proposedPath);
                });

                $id = $this->propose($tui, $terminal, $a, text: "<?php\n// one\n// TWO\n", tab: 'lf');

                $this->assertSame(["\u{FEFF}<?php\r\n// one\r\n// TWO\r\n"], $copies);
                $tui->handleInput("\x1b\x15"); // put back
                $this->assertSame(['DIFF_REJECTED', 'lf'], $this->verdict($id));
            },
        ]);
    }

    /**
     * Kept after its tab was closed, a proposal has no buffer to hand back:
     * the answer was FILE_SAVED with an empty text, and the CLI, which writes
     * what it is handed, emptied the file. It is turned down instead — the
     * file stays as it is on disk.
     */
    public function testAProposalKeptAfterItsTabClosedIsTurnedDownNotEmptied(): void
    {
        $project = new TempProject(['src/A.php' => "<?php\n// one\n", '.porta.json' => '{"enabledPlugins":["mcp"]}']);
        $a = (string) \realpath($project->path('src/A.php'));

        $this->runIde($project, $project->path('src/A.php'), [
            100 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($a): void {
                $this->connectCli($this->config->dir);
                $id = $this->propose($tui, $terminal, $a, text: "<?php\n// TWO\n", tab: 'gone');
                Services::resolve($ide, BufferManager::class)->close($a); // the tab closed, edits and all

                $tui->handleInput("\x1b\x19"); // keep

                $this->assertSame(['DIFF_REJECTED', 'gone'], $this->verdict($id), 'nothing to hand back, so nothing for the CLI to write');
                $this->assertSame("<?php\n// one\n", \file_get_contents($a));
            },
        ]);
    }

    /**
     * A proposal waits its turn behind another for the same file — and is
     * set against the text Claude read: the one in front kept, it is turned
     * down, said; put back, it is shown. A new file's alike: made and kept
     * in front, the one behind is turned down, not failed.
     */
    public function testAProposalWaitsItsTurnAndIsTurnedDownWhenItsFileChangedMeanwhile(): void
    {
        $project = new TempProject(['src/A.php' => "<?php\n// one\n", 'src/B.php' => "<?php\n// b\n", 'lib/Real.php' => "<?php\n// real\n", '.porta.json' => '{"enabledPlugins":["mcp"]}']);
        $a = (string) \realpath($project->path('src/A.php'));
        $b = (string) \realpath($project->path('src/B.php'));
        $new = \dirname($a).'/New.php';
        $link = \dirname($a).'/Link.php';
        \symlink($project->path('lib/Real.php'), $link);

        $this->runIde($project, $project->path('src/A.php'), [
            100 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($a, $b, $new, $link): void {
                $this->connectCli($this->config->dir);
                $buffers = Services::resolve($ide, BufferManager::class);
                $first = $this->propose($tui, $terminal, $a, text: "<?php\n// first\n", tab: 'first');
                $second = $this->proposeBehind($a, text: "<?php\n// second\n", tab: 'second');
                $this->assertSame("<?php\n// first\n", $buffers->get($a)?->document->getText(), 'one shown at a time');

                $tui->handleInput("\x1b\x19"); // keep
                $this->assertSame(['FILE_SAVED', "<?php\n// first\n"], $this->verdict($first));
                $this->assertSame(['DIFF_REJECTED', 'second'], $this->verdict($second), 'set against the text before: turned down');
                $this->assertContains('Claude proposed a change to A.php, which changed while it waited — ask again', Toasts::all($ide));
                $this->assertSame("<?php\n// first\n", $buffers->get($a)?->document->getText(), 'what was kept stands');
                $early = $this->proposeTurnedDown($a, text: "<?php\n// early\n", tab: 'early'); // another session's, the CLI's write still to come
                $this->assertSame(['DIFF_REJECTED', 'early'], $early, 'set against the file before: shown, the write would land under it');
                \file_put_contents($a, data: "<?php\n// first\n"); // as the CLI then does
                \clearstatcache();
                $again = $this->propose($tui, $terminal, $a, text: "<?php\n// first, again\n", tab: 'again'); // the write not seen here yet
                $this->assertSame("<?php\n// first, again\n", $buffers->get($a)?->document->getText(), 'shown: the kept text, unsaved still, is not the user\'s edits');
                $tui->handleInput("\x1b\x15");
                $this->assertSame(['DIFF_REJECTED', 'again'], $this->verdict($again));
                $ide->pollFilesystem();

                $third = $this->propose($tui, $terminal, $a, text: "<?php\n// third\n", tab: 'third');
                $fourth = $this->proposeBehind($a, text: "<?php\n// fourth\n", tab: 'fourth');
                $tui->handleInput("\x1b\x15"); // put back
                $this->assertSame(['DIFF_REJECTED', 'third'], $this->verdict($third));
                $this->await(static fn (): bool => "<?php\n// fourth\n" === $buffers->get($a)?->document->getText(), what: 'the fourth shown: its file as it read it');
                $tui->handleInput("\x1b\x15");
                $this->assertSame(['DIFF_REJECTED', 'fourth'], $this->verdict($fourth));

                $unmade = $this->propose($tui, $terminal, $new, text: "<?php\n// unmade\n", tab: 'unmade');
                $after = $this->proposeBehind($new, text: "<?php\n// after\n", tab: 'after');
                $tui->handleInput("\x1b\x15"); // put back: the file unmade, as the one behind read it — none
                $this->assertSame(['DIFF_REJECTED', 'unmade'], $this->verdict($unmade));
                $this->await(static fn (): bool => "<?php\n// after\n" === $buffers->get($new)?->document->getText(), what: 'the one behind shown, the file made for it');
                $tui->handleInput("\x1b\x15");
                $this->assertSame(['DIFF_REJECTED', 'after'], $this->verdict($after));

                $made = $this->propose($tui, $terminal, $new, text: "<?php\n// made\n", tab: 'made');
                $behind = $this->proposeBehind($new, text: "<?php\n// behind\n", tab: 'behind');
                $tui->handleInput("\x1b\x19");
                $this->assertSame(['FILE_SAVED', "<?php\n// made\n"], $this->verdict($made));
                $this->assertSame(['DIFF_REJECTED', 'behind'], $this->verdict($behind), 'turned down, not failed as unfetched');
                $this->assertFileDoesNotExist($new, 'nor made again under the CLI\'s write of it, which makes it only where none is');

                // Through a link: the same file, whichever name it is asked by — what was kept of it too.
                $one = $this->propose($tui, $terminal, $link, text: "<?php\n// one link\n", tab: 'link one');
                $two = $this->proposeBehind($link, text: "<?php\n// two link\n", tab: 'link two');
                $tui->handleInput("\x1b\x19");
                $this->assertSame(['FILE_SAVED', "<?php\n// one link\n"], $this->verdict($one));
                $this->assertSame(['DIFF_REJECTED', 'link two'], $this->verdict($two), 'set against the file before what was kept');
                \file_put_contents($link, data: "<?php\n// one link\n");
                \clearstatcache();
                $ide->pollFilesystem();

                // What Claude read is the disk, not a tab's unsaved edits: saved while it waited, the file changed.
                $opened = $this->propose($tui, $terminal, $b, text: "<?php\n// b, kept\n", tab: 'keep b');
                $tui->handleInput("\x1b\x19");
                $this->assertSame(['FILE_SAVED', "<?php\n// b, kept\n"], $this->verdict($opened));
                \file_put_contents($b, data: "<?php\n// b, kept\n"); // written: what was kept is the file's again, not what Claude reads it as
                \clearstatcache();
                $ide->pollFilesystem();
                $buffers->get($b)?->document->insert('mine ');
                $over = $this->propose($tui, $terminal, $a, text: "<?php\n// over a\n", tab: 'over a');
                $read = $this->proposeBehind($b, text: "<?php\n// claude b\n", tab: 'read b');
                $open = $buffers->get($b);
                $this->assertInstanceOf(Buffer::class, $open);
                $this->assertTrue(Services::resolve($ide, BufferService::class)->saveBuffer($open));
                $tui->handleInput("\x1b\x15");
                $this->assertSame(['DIFF_REJECTED', 'over a'], $this->verdict($over));
                $this->assertSame(['DIFF_REJECTED', 'read b'], $this->verdict($read));
                $this->assertContains('Claude proposed a change to B.php, which changed while it waited — ask again', Toasts::all($ide));

                // Typed into while it waited: said as unsaved edits, not as a change.
                $over = $this->propose($tui, $terminal, $a, text: "<?php\n// over a\n", tab: 'over a');
                $typed = $this->proposeBehind($b, text: "<?php\n// claude b\n", tab: 'typed b');
                $buffers->get($b)?->document->insert('more ');
                $tui->handleInput("\x1b\x15");
                $this->assertSame(['DIFF_REJECTED', 'over a'], $this->verdict($over));
                $this->assertSame(['DIFF_REJECTED', 'typed b'], $this->verdict($typed));
                $this->assertContains('Claude proposed a change to B.php, which has unsaved edits here — save or discard them, then ask again', Toasts::all($ide));

                // A change kept that changes nothing has no write to wait for: what comes next is shown.
                $as = (string) \file_get_contents($a); // the tab's too: saved
                $same = $this->propose($tui, $terminal, $a, text: $as, tab: 'same');
                $tui->handleInput("\x1b\x19");
                $this->assertSame(['FILE_SAVED', $as], $this->verdict($same));
                $next = $this->propose($tui, $terminal, $a, text: "<?php\n// next\n", tab: 'next');
                $tui->handleInput("\x1b\x15");
                $this->assertSame(['DIFF_REJECTED', 'next'], $this->verdict($next));

                // Kept, and its session gone before writing it: no write is coming — the change is unsaved here, said so.
                $orphan = $this->propose($tui, $terminal, $a, text: "<?php\n// orphan\n", tab: 'orphan');
                $tui->handleInput("\x1b\x19");
                $this->assertSame(['FILE_SAVED', "<?php\n// orphan\n"], $this->verdict($orphan));
                $this->assertSame(['CLOSED_0_DIFF_TABS', false], $this->cliCall('closeAllDiffTabs'));
                $this->assertSame(['DIFF_REJECTED', 'after it'], $this->proposeTurnedDown($a, text: "<?php\n// after it\n", tab: 'after it'));
                $this->assertSame('Claude proposed a change to A.php, which has unsaved edits here — save or discard them, then ask again', $this->toastSaid(
                    $ide,
                    'Claude proposed a change to A.php',
                ));
            },
        ]);
    }

    /** The last toast said that starts with $start. */
    private function toastSaid(Ide $ide, string $start): string
    {
        return (string) \array_first(\array_filter(Toasts::all($ide), static fn (string $toast): bool => \str_starts_with($toast, $start))); // newest first
    }

    /** Send an openDiff that waits behind the one shown; its id, once Porta has read it. */
    private function proposeBehind(string $path, string $text, string $tab): int
    {
        $id = $this->send($path, $text, $tab);
        $this->cliRequest('tools/list'); // answered after it: it was read

        return $id;
    }

    /**
     * Send an openDiff answered at once, turned down: its answer — awaited
     * straight away, as one read past waiting for another is dropped.
     *
     * @return list<string>
     */
    private function proposeTurnedDown(string $path, string $text, string $tab): array
    {
        return $this->verdict($this->send($path, $text, $tab));
    }

    /** Send an openDiff; its id. */
    private function send(string $path, string $text, string $tab): int
    {
        $id = ++$this->cliId;
        $this->cliWrite(self::clientFrame(\json_encode(
            [
                'jsonrpc' => '2.0',
                'id' => $id,
                'method' => 'tools/call',
                'params' => ['name' => 'openDiff', 'arguments' => ['old_file_path' => $path, 'new_file_path' => $path, 'new_file_contents' => $text, 'tab_name' => $tab]],
            ],
            \JSON_THROW_ON_ERROR,
        )));

        return $id;
    }

    /**
     * Two Claude Code sessions connected, and one of them quits: only its own
     * proposals are turned down. Every one was, so the other session's change
     * went back and was answered "rejected" though nobody had said so.
     */
    public function testOneClientLeavingLeavesAnothersProposalWaiting(): void
    {
        $project = new TempProject(['src/A.php' => "<?php\n// one\n", '.porta.json' => '{"enabledPlugins":["mcp"]}']);
        $a = (string) \realpath($project->path('src/A.php'));

        $this->runIde($project, $project->path('src/A.php'), [
            100 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($a): void {
                $this->connectCli($this->config->dir);
                $id = $this->propose($tui, $terminal, $a, text: "<?php\n// TWO\n", tab: 'stays');
                [$cli, $frames, $inbox, $lastId] = [$this->cli, $this->cliFrames, $this->cliInbox, $this->cliId];

                $this->connectCli($this->config->dir); // a second session…
                $this->assertIsResource($this->cli);
                \fclose($this->cli); // …that quits
                [$this->cli, $this->cliFrames, $this->cliInbox, $this->cliId] = [$cli, $frames, $inbox, $lastId];
                // Two round trips on the first session: the second one's
                // hang-up was already waiting when they arrived.
                $this->cliRequest('tools/list');
                $this->cliRequest('tools/list');

                $tui->handleInput("\x1b\x19"); // keep
                $this->assertSame(['FILE_SAVED', "<?php\n// TWO\n"], $this->verdict($id), 'still waiting, and kept');
            },
        ]);
    }

    public function testANewFileIsOnDiskOnlyWhileItsProposalWaits(): void
    {
        $project = new TempProject(['src/B.php' => "<?php\n", '.porta.json' => '{"enabledPlugins":["mcp"]}']);
        $root = (string) \realpath($project->dir);

        $this->runIde($project, $project->path('src/B.php'), [
            100 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($root): void {
                $this->connectCli($this->config->dir);
                $buffers = Services::resolve($ide, BufferManager::class);
                // A new file: proposed, turned down, gone again.
                $c = $root.'/src/New/C.php';
                $id = $this->propose($tui, $terminal, $c, text: "<?php\n// new\n", tab: 'C.php');
                $this->assertFileExists($c);
                $this->assertTrue(Services::resolve($ide, CommandRegistry::class)->has('mcp:review_claude_change'));
                $terminal->clearOutput();
                Services::resolve($ide, CommandRegistry::class)->run('mcp:review_claude_change');
                $this->awaitPainted($tui, $terminal, needle: 'Claude proposes changes to C.php');
                $tui->handleInput("\x1b[B");
                $tui->handleInput("\r");
                $this->assertSame(['DIFF_REJECTED', 'C.php'], $this->verdict($id));
                $this->assertFileDoesNotExist($c);

                // A new file kept: left for the CLI to write, which it does only where no file is.
                $d = $root.'/src/D.php';
                $id = $this->propose($tui, $terminal, $d, text: "<?php\n// new\n", tab: 'D.php');
                $tui->handleInput("\x1b\x19"); // ctrl+alt+y
                $this->assertSame(['FILE_SAVED', "<?php\n// new\n"], $this->verdict($id));
                $this->assertFileDoesNotExist($d);
                \file_put_contents($d, data: "<?php\n// new\n");
                \clearstatcache();
                $ide->pollFilesystem();
                $this->assertFalse($buffers->get($d)?->isDirty(), 'still open, and saved once written');
            },
        ]);
    }

    public function testSideBySideTheVerdictIsGivenByKeysFromTheComparison(): void
    {
        $this->skipWithoutGit();
        \putenv('PATH='.\PORTA_TEST_PRISTINE_PATH); // the comparison runs git diff --no-index
        $project = new TempProject(['src/A.php' => "<?php\necho 'as it is';\n", '.porta.json' => '{"enabledPlugins":["mcp","diff","git"]}']);
        $project->initGit();
        $project->commitAll('init');
        $a = (string) \realpath($project->path('src/A.php'));

        $this->runIde($project, $project->path('src/A.php'), [
            100 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($a): void {
                $this->connectCli($this->config->dir);
                $id = $this->propose($tui, $terminal, $a, text: "<?php\necho 'as proposed';\n", tab: 'A.php');
                $view = Services::resolve($ide, ViewRegistry::class)->find('git');
                $this->await(static fn (): bool => true === $view?->isOpen(), what: 'the comparison');
                $this->awaitPainted($tui, $terminal, needle: "echo 'as it is';");
                $this->awaitPainted($tui, $terminal, needle: "echo 'as proposed';");

                $tui->handleInput("\x1b\x19"); // ctrl+alt+y, from inside the comparison
                $this->assertSame(['FILE_SAVED', "<?php\necho 'as proposed';\n"], $this->verdict($id));
                $this->assertSame("<?php\necho 'as it is';\n", \file_get_contents($a), 'the CLI writes it');
            },
        ]);
    }
}
