<?php
declare(strict_types=1);

namespace ImpactGraph;

/** The command line of a tool: options, "diff" and "symbol", output and errors. A platform can add commands and options. */
abstract class Cli
{
    /** @var class-string<Project> */
    protected const PROJECT = Project::class;
    protected const USAGE = '';
    /** @var array<string, null> names of the options that only this platform has */
    protected const OPTIONS = [];

    /** @var list<string> the command and what follows it */
    protected array $arguments = [];
    /** @var array<string, ?string> */
    protected array $options = [];
    protected bool $useIndex = true;

    /** @param list<string> $argv */
    public function run(array $argv): int
    {
        ini_set('memory_limit', '2G');
        ini_set('display_errors', 'stderr');
        $this->options = ['path' => Project::currentDirectory(), 'depth' => (string)Analyzer::DEFAULT_DEPTH, 'format' => 'text', 'output' => null,
            'editor' => 'phpstorm', 'editor-path' => null] + static::OPTIONS;
        foreach (array_slice($argv, 1) as $argument) {
            if (preg_match('/^--([\w-]+)=(.*)$/', $argument, $m) && array_key_exists($m[1], $this->options)) {
                $this->options[$m[1]] = $m[2];
            } elseif ($argument === '--no-index') {
                $this->useIndex = false;
            } elseif (in_array($argument, ['-h', '--help'], true)) {
                fwrite(STDERR, static::USAGE);
                return 0;
            } elseif (str_starts_with($argument, '-')) {
                return $this->misuse("Unknown option, or a value is missing: $argument");
            } else {
                $this->arguments[] = $argument;
            }
        }
        foreach (['editor' => 'phpstorm|none', 'format' => 'text|json|html|markdown', 'depth' => '\d+'] as $option => $values) {
            if (!preg_match("/^($values)$/D", (string)$this->options[$option])) {
                return $this->misuse("Wrong value: --$option={$this->options[$option]}");
            }
        }
        if (!$this->isValid($this->arguments[0] ?? '')) {
            return $this->misuse($this->arguments ? 'Unknown or incomplete command: ' . implode(' ', array_slice($argv, 1)) : '');
        }
        try {
            $this->execute();
            return 0;
        } catch (\Throwable $e) {
            fwrite(STDERR, $e->getMessage() . "\n");
            return 1;
        }
    }

    /** The reason comes last: the help is long, and the terminal shows its end. */
    private function misuse(string $reason): int
    {
        fwrite(STDERR, static::USAGE . ($reason === '' ? '' : "\n$reason\n"));
        return 2;
    }

    /** Does the command exist, and does it have what it needs? */
    protected function isValid(string $command): bool
    {
        return $command === 'diff' || ($command === 'symbol' && isset($this->arguments[1]));
    }

    protected function execute(): void
    {
        $root = static::PROJECT::find((string)$this->options['path']);
        $graph = $this->graph($root);
        $result = match ($this->options['format']) {
            'json' => json_encode($graph->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n",
            'html' => (new HtmlRenderer())->render($graph, $this->options['editor'] === 'none' ? null : rtrim($this->options['editor-path'] ?? $root, '/'),
                $this->network()),
            'markdown' => (new MarkdownRenderer())->render($graph),
            default => $this->text($graph),
        };
        if ($this->options['output'] === null) {
            echo $result;
        } elseif (@file_put_contents($this->options['output'], $result) === false) {
            throw new \RuntimeException("Cannot write {$this->options['output']}");
        }
    }

    protected function graph(string $root): Graph
    {
        return $this->arguments[0] === 'diff' ? $this->diff($root, $this->arguments[1] ?? 'HEAD', $this->options['path'])
            : $this->analyzer($root, $this->options['path'])->symbol($this->arguments[1], $this->depth(), $this->coverage());
    }

    /** @param string|null $start see Analyzer */
    protected function diff(string $root, string $base, ?string $start = null): Graph
    {
        return $this->analyzer($root, $start)->diff($base, $this->depth(), $this->coverage());
    }

    /** A more detailed graph for the network view of the page. */
    protected function network(): ?Graph
    {
        return null;
    }

    protected function text(Graph $graph): string
    {
        return (new TextRenderer())->render($graph);
    }

    private function analyzer(string $root, ?string $start): Analyzer
    {
        return new Analyzer(new (static::PROJECT)($root, $this->useIndex), $start);
    }

    private function depth(): int
    {
        return max(1, (int)$this->options['depth']);
    }

    private function coverage(): ?CoverageReport
    {
        return isset($this->options['coverage']) ? new CoverageReport($this->options['coverage']) : null;
    }
}
