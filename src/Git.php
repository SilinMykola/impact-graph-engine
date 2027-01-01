<?php
declare(strict_types=1);

namespace ImpactGraph;

/** Access to git. The methods with a name only read; the command "pr" also writes, in its own copy. */
final class Git
{
    public const MISSING = 'The program "git" was not found';

    /** @param string $prefix place of the folder in the project, with a slash at the end; empty for the root. Paths go in and out with it. */
    public function __construct(private readonly string $root, public readonly string $prefix = '')
    {
    }

    /** The commit the current work branched from. */
    public function mergeBase(string $base): string
    {
        if (str_starts_with($base, '-')) {
            throw new \InvalidArgumentException("Invalid base: $base");
        }
        try {
            return trim($this->run('merge-base', $base, 'HEAD'));
        } catch (\RuntimeException) {
            throw new \RuntimeException(match (true) {
                !$this->succeeds('--version') => self::MISSING,
                !$this->succeeds('rev-parse', '--git-dir') => $this->hasRepository()
                    ? "Git does not open the repository of $this->root. Run \"git status\" there to see the reason: often the folder belongs to another user, for example in a container."
                    : "Not a git repository: $this->root",
                !$this->succeeds('rev-parse', '--verify', 'HEAD^{commit}') => "The git repository has no commit yet: $this->root",
                !$this->succeeds('rev-parse', '--verify', "$base^{commit}") => "Git does not know the branch or commit $base",
                default => "Git finds no common commit of $base and HEAD. If this is a shallow clone, fetch more commits.",
            });
        }
    }

    /** @return list<string> files that are neither committed, nor added, nor ignored */
    public function untracked(): array
    {
        $files = array_filter(explode("\0", $this->run('ls-files', '--others', '--exclude-standard', '-z')), 'strlen');
        return array_map(fn(string $file) => $this->prefix . $file, array_values($files));
    }

    private function hasRepository(): bool
    {
        for ($directory = $this->root; !file_exists("$directory/.git"); $directory = dirname($directory)) {
            if ($directory === dirname($directory)) {
                return false;
            }
        }
        return true;
    }

    private function succeeds(string ...$args): bool
    {
        try {
            $this->run(...$args);
            return true;
        } catch (\RuntimeException) {
            return false;
        }
    }

    /**
     * Differences between a commit and the working tree.
     *
     * @return array<string, array{old: ?string, hunks: list<array{int,int,int,int}>}> new path (old path if deleted) => changes
     */
    public function changes(string $commit): array
    {
        $diff = $this->run('diff', '--unified=0', '--no-color', '--no-ext-diff', '--no-textconv', '--find-renames', '--relative',
            '--src-prefix=a/', '--dst-prefix=b/', $commit, '--');
        $changes = [];
        $old = $key = null;
        foreach (explode("\n", $diff) as $line) {
            if (str_starts_with($line, 'diff --git ')) {
                $old = $key = null;
            } elseif ($key === null && preg_match('~^rename (from|to) (.*)$~', $line, $m)) {
                // A file that only moved has no other lines, but in Magento its folder can mean an area.
                if ($m[1] === 'from') {
                    $old = $this->prefix . $m[2];
                } else {
                    $changes[$this->prefix . $m[2]] = ['old' => $old, 'hunks' => []];
                }
            // Git ends a name that has a space with a tab.
            } elseif ($key === null && preg_match('~^--- (?:a/(.*?)|/dev/null)\t?$~', $line, $m)) {
                $old = isset($m[1]) ? $this->prefix . $m[1] : null;
            } elseif ($key === null && preg_match('~^\+\+\+ (?:b/(.*?)|/dev/null)\t?$~', $line, $m)) {
                $key = isset($m[1]) ? $this->prefix . $m[1] : $old;
                $changes[$key] = ['old' => $old, 'hunks' => []];
            } elseif ($key !== null && preg_match('/^@@ -(\d+)(?:,(\d+))? \+(\d+)(?:,(\d+))? @@/', $line, $m)) {
                $changes[$key]['hunks'][] = [
                    (int)$m[1], ($m[2] ?? '') === '' ? 1 : (int)$m[2],
                    (int)$m[3], ($m[4] ?? '') === '' ? 1 : (int)$m[4],
                ];
            }
        }
        return $changes;
    }

    public function show(string $commit, string $path): string
    {
        return $this->run('show', '--no-textconv', "$commit:./" . $this->own($path));
    }

    /**
     * @return array{string, bool}|null date of the last commit that changed a file, and is it known: a shallow clone ends with a commit
     *     that seems to have written every file; null if git does not know the file, or not any more
     */
    public function lastChange(string $commit, string $path): ?array
    {
        try {
            [$found, $status] = explode("\n", $this->run('log', '-1', '--format=%cI %P', '--name-status', $commit, '--', $this->own($path)), 2) + ['', ''];
            [$date, $parents] = explode(' ', $found, 2) + [1 => ''];
            return $date === '' || str_starts_with(ltrim($status), "D\t") ? null : [$date, $parents !== '' || $this->run('rev-parse', '--is-shallow-repository') !== "true\n"];
        } catch (\RuntimeException) {
            return null;
        }
    }

    private function own(string $path): string
    {
        return substr($path, strlen($this->prefix));
    }

    public function run(string ...$args): string
    {
        // A hook of another repository sets them, and git would then ignore the folder.
        $environment = $this->prefix === '' ? null
            : array_diff_key(getenv(), array_flip(['GIT_DIR', 'GIT_WORK_TREE', 'GIT_INDEX_FILE', 'GIT_COMMON_DIR', 'GIT_OBJECT_DIRECTORY', 'GIT_PREFIX']));
        $process = @proc_open(['git', '-C', $this->root, '-c', 'core.quotePath=false', ...$args], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $environment);
        if ($process === false) {
            throw new \RuntimeException(self::MISSING);
        }
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $code = proc_close($process);
        // Some systems start a process before they look for the program.
        if ($code === 127) {
            throw new \RuntimeException(self::MISSING);
        }
        if ($code !== 0) {
            throw new \RuntimeException('git ' . implode(' ', array_slice($args, 0, 1)) . ' failed (' . end($args) . ')');
        }
        return (string)$output;
    }
}
