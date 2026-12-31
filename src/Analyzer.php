<?php
declare(strict_types=1);

namespace ImpactGraph;

/** Follows a change outwards, level by level. */
final class Analyzer
{
    public const DEFAULT_DEPTH = 2;
    /** Callers shown per method. More than this is reported, not hidden. */
    private const CALLER_LIMIT = 25;
    private const LIMITS = 'Static analysis: variable method names and event names '
        . 'built at runtime are not followed.';

    /** Names of files or folders shown in a warning. */
    private const NAMES = 5;

    private readonly ClassRepository $classes;
    private Graph $graph;

    /** @param string|null $start where the user is: changes are read from the git repository that is the nearest to it; null for that of the root */
    public function __construct(private readonly Project $project, private readonly ?string $start = null)
    {
        $this->classes = new ClassRepository($project);
    }

    public function diff(string $base, int $depth = self::DEFAULT_DEPTH, ?CoverageReport $coverage = null): Graph
    {
        $git = $this->git();
        $apart = $this->start !== null && $git->prefix === '' ? $this->project->trackedApart() : [];
        $note = $apart ? 'Git tracks these folders apart from the project, their changes are not in this report: '
            . self::names($apart) . '. Start in one of them to see its changes.' : null;
        try {
            $commit = $git->mergeBase($base);
        } catch (\RuntimeException $e) {
            $note ??= $git->prefix === '' ? null
                : "Start in {$this->project->root} to compare the project and not " . rtrim($git->prefix, '/') . '.';
            throw $note === null || $e->getMessage() === Git::MISSING ? $e : new \RuntimeException($e->getMessage() . "\n$note");
        }
        $detector = new ChangeDetector($this->project, $this->classes, $git);
        $changes = $detector->detect($commit);
        $graph = $this->analyze($changes, $depth, $detector->skipped);
        $graph->title = 'Changes ' . ($git->prefix === '' ? '' : 'in ' . rtrim($git->prefix, '/') . ' ') . 'since ' . substr($commit, 0, 10);
        if ($note !== null) {
            array_unshift($graph->warnings, $note);
        }
        $new = array_values(array_filter($git->untracked(),
            fn(string $path) => preg_match('/\.(php|phtml)$/', $path) || $this->project->hasDeclarations($path)));
        if ($new) {
            array_unshift($graph->warnings, 'New files that git does not know yet are not in this report: '
                . self::names($new) . '. Run "git add" to include them.');
        }
        if ($coverage) {
            (new EndToEndTests($coverage, $this->classes, $this->project, $git, $detector->before, $commit))->addTo($graph);
        }
        return $graph;
    }

    public function symbol(string $symbol, int $depth = self::DEFAULT_DEPTH, ?CoverageReport $coverage = null): Graph
    {
        [$class, $method] = explode('::', ltrim($symbol, '\\')) + [1 => null];
        $info = $this->classes->get($class) ?? throw new \InvalidArgumentException("Class not found: $class");
        $methods = array_map(static fn($m) => $m['name'], $info->methods);
        if ($method !== null) {
            $method = rtrim($method, '()');
            $methods = [$methods[strtolower($method)]
                ?? throw new \InvalidArgumentException("$class does not declare $method()")];
        }
        $changes = array_map(static fn($m) => ['type' => 'method', 'class' => $info->name, 'method' => $m, 'change' => 'changed'],
            array_filter(array_values($methods), static fn($m) => $method !== null || $m !== '__construct'));
        $graph = $this->analyze($changes, $depth);
        $graph->title = "Impact of $symbol";
        if ($coverage) {
            $git = new Git($this->project->root);
            $commit = null;
            $before = [];
            // The report has the lines as they were committed. The class can be in another repository than the one where the user is,
            // and its callers in either of them.
            foreach ([$this->git(...), fn(): Git => $this->project->git($info->file)] as $find) {
                try {
                    $found = $find();
                    if ($commit !== null && $found->prefix === $git->prefix) {
                        continue;
                    }
                    [$git, $commit] = [$found, $found->mergeBase('HEAD')];
                    $detector = new ChangeDetector($this->project, $this->classes, $git);
                    $detector->detect($commit);
                    $before = $detector->before + $before;
                } catch (\RuntimeException | \InvalidArgumentException) {
                    // Without git the current code is all there is.
                }
            }
            (new EndToEndTests($coverage, $this->classes, $this->project, $git, $before, $commit))->addTo($graph);
        }
        return $graph;
    }

    private function git(): Git
    {
        return $this->start === null ? new Git($this->project->root) : $this->project->git($this->start);
    }

    /** @param list<string> $names */
    private static function names(array $names): string
    {
        $more = count($names) - self::NAMES;
        return implode(', ', array_slice($names, 0, self::NAMES)) . ($more > 0 ? " and $more more" : '');
    }

    private function analyze(array $changes, int $depth, array $skipped = []): Graph
    {
        $this->graph = $graph = new Graph();
        $graph->skipped = $skipped;
        $rules = $this->project->rules($this->classes, $graph, $changes);
        $frontier = [];
        foreach ($changes as $change) {
            if ($change['type'] === 'method') {
                $id = $rules->method($change['class'], $change['method'], 0, $change['change']);
                $frontier[$id] = [$change['class'], $change['method']];
            } elseif ($change['type'] === 'template') {
                $this->template($change['file'], 0, 1, $change['change']);
                $templates = true;
            } else {
                $frontier = array_replace($frontier, $rules->declaration($change));
            }
        }
        foreach ($frontier as $id => [$class, $method]) {
            if ($graph->nodes[$id]['level'] === 0) {
                $rules->attached($id, $class, $method);
            }
        }
        $finder = new CallFinder($this->project, $this->classes, $rules);
        for ($level = 1; $level <= $depth && $frontier; $level++) {
            $next = [];
            foreach ($frontier as $id => [$class, $method]) {
                $next = array_replace($next, $rules->spreadsTo($id, $class, $method, $level));
            }
            // "new Foo" is not searched, so constructors have no callers except parent::__construct().
            $found = $finder->find($frontier);
            $shown = [];
            foreach ($found['calls'] as $call) {
                $test = Project::isTest($call['file']);
                $bucket = $call['target'] . ($test ? '|test' : '');
                $caller = $call['method'] === null ? $call['class'] : "{$call['class']}::{$call['method']}";
                if ($caller === $call['target']) {
                    continue;
                }
                if (!isset($shown[$bucket][$caller]) && count($shown[$bucket] ?? []) >= self::CALLER_LIMIT) {
                    $hidden[$bucket][$caller] = true;
                    continue;
                }
                $shown[$bucket][$caller] = true;
                if ($call['method'] === null) {
                    $this->template($caller, $level, $call['line']);
                } else {
                    $rules->method($call['class'], $call['method'], $level, null, $test ? 'test' : null);
                    if (!$test && $graph->nodes[$caller]['level'] === $level) {
                        $next[$caller] = [$call['class'], $call['method']];
                    }
                }
                $graph->edge($call['target'], $caller, 'called by',
                    ['file' => $call['file'], 'line' => $call['line'], 'via' => $call['via'], 'certain' => $call['certain']]);
            }
            foreach ($found['unresolved'] as $target => $places) {
                $graph->unresolved[$target] = array_values(array_unique($places));
            }
            $frontier = $next;
        }
        foreach ($hidden ?? [] as $bucket => $callers) {
            [$target, $test] = explode('|', $bucket) + [1 => ''];
            $graph->warnings[] = "$target: " . count($callers) . ' more ' . ($test ? 'tests' : 'callers') . ' not shown';
        }
        foreach ($this->classes->parseErrors + $rules->errors() as $file => $error) {
            $graph->warnings[] = "$file could not be read: $error";
        }
        if (isset($templates)) {
            $graph->warnings[] = 'The graph does not follow what renders a changed template.';
        }
        $graph->warnings[] = self::LIMITS;
        $graph->check = (new Checklist($this->project))->build($graph);
        return $graph;
    }

    private function template(string $file, int $level, int $line, ?string $change = null): void
    {
        $this->graph->node($file, $level, 'template', ['label' => basename($file), 'context' => dirname($file),
            'file' => $change === 'removed' ? null : $file, 'line' => $line, 'change' => $change]);
    }
}
