<?php
declare(strict_types=1);

namespace ImpactGraph;

/** Knows where code lives in a project. Never executes project code. */
abstract class Project
{
    /** Name of the platform for messages. */
    public const NAME = '';
    /** Folders, from the root, that can be links to code elsewhere. */
    protected const LINKS = '';

    /** @var array<string, list<string>> namespace prefix => directories, longest prefix first */
    private array $psr4 = [];
    /** @var array<string, string>|null */
    private ?array $links = null;
    /** @var array<string, array> directory => package as Composer installed it */
    protected readonly array $packages;

    public readonly string $root;

    /** @param bool $useIndex read and write the index in var/impact-graph */
    public function __construct(string $root, public readonly bool $useIndex = true)
    {
        // One spelling of every path, also when the project is reached through a symlink.
        $this->root = $root = realpath($root) ?: $root;
        $this->addPsr4($this->json("$root/composer.json")['autoload']['psr-4'] ?? [], $root);
        $installed = $this->json("$root/vendor/composer/installed.json");
        $packages = [];
        // Composer 1 has the list of packages at the top level and no paths.
        foreach ($installed['packages'] ?? $installed as $package) {
            $dir = "$root/vendor/composer/" . ($package['install-path'] ?? "../{$package['name']}");
            $packages[$dir] = $package;
            $this->addPsr4($package['autoload']['psr-4'] ?? [], $dir);
        }
        $this->packages = $packages;
    }

    /** Is a folder the root of a project of this platform? */
    abstract public static function isRoot(string $directory): bool;

    /** The root of the nearest project of this platform at or above a folder. */
    public static function find(string $directory): string
    {
        // A module can be a link to a folder outside the project: the path as written comes before the real one.
        foreach (array_filter([self::absolute($directory), realpath($directory)]) as $start) {
            for ($d = $start; ; $d = dirname($d)) {
                if (static::isRoot($d)) {
                    return realpath($d) ?: $d;
                }
                if ($d === dirname($d)) {
                    break;
                }
            }
        }
        throw new \InvalidArgumentException('No ' . static::NAME . " project found at or above: $directory");
    }

    /** The current directory as the shell names it: getcwd() has already followed the links. */
    public static function currentDirectory(): string
    {
        $named = (string)getenv('PWD');
        return str_starts_with($named, '/') && realpath($named) === realpath('.') ? $named : (string)getcwd();
    }

    /** Like realpath(), but links stay as they are written. */
    private static function absolute(string $path): string
    {
        $parts = [];
        foreach (explode('/', str_starts_with($path, '/') ? $path : self::currentDirectory() . "/$path") as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '' && $part !== '.') {
                $parts[] = $part;
            }
        }
        return '/' . implode('/', $parts);
    }

    public function locate(string $class): ?string
    {
        foreach ($this->psr4 as $prefix => $dirs) {
            if ($prefix !== '' && !str_starts_with($class, $prefix)) {
                continue;
            }
            $relative = str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            foreach ($dirs as $dir) {
                if (is_file("$dir/$relative")) {
                    return realpath("$dir/$relative") ?: null;
                }
            }
        }
        return null;
    }

    /** @return list<string> every file that can have code or declarations, tests included */
    abstract public function files(): array;

    /** @param list<array> $changes see ChangeDetector::detect() */
    abstract public function rules(ClassRepository $classes, Graph $graph, array $changes): Rules;

    /** Can a file connect code outside PHP? Asked before the file is read. */
    abstract public function hasDeclarations(string $path): bool;

    /** @return array<string, array> what a file connects outside PHP, keyed so that two versions of the file can be compared */
    abstract public function declarations(string $path, string $content): array;

    /** What the tool does not follow in a changed file, also when the file has changed methods. */
    public function notFollowed(string $path): ?string
    {
        return null;
    }

    /** @return array{string, ?string} kind of test and the command that runs it from the root */
    abstract public function testCommand(string $file): array;

    /** Modules that are symlinks: they are known by their place in the project. @return array<string, string> real directory => link */
    protected function links(): array
    {
        if ($this->links === null) {
            $this->links = [];
            foreach (glob("$this->root/{" . static::LINKS . '}', GLOB_BRACE | GLOB_ONLYDIR) ?: [] as $directory) {
                if (is_link($directory) && ($real = realpath($directory))) {
                    $this->links[$real] = $directory;
                }
            }
        }
        return $this->links;
    }

    public function relative(string $file): string
    {
        $root = $this->root . '/';
        foreach ($this->links() as $real => $link) {
            if (str_starts_with($file, "$real/")) {
                $file = $link . substr($file, strlen($real));
                break;
            }
        }
        return str_starts_with($file, $root) ? substr($file, strlen($root)) : $file;
    }

    /** The git repository that tracks a folder or a file of the project: that of the root, or of an extension that has its own. */
    public function git(string $path): Git
    {
        $real = realpath(self::absolute($path)) ?: realpath($path);
        if ($real === false) {
            throw new \InvalidArgumentException("Not found: $path");
        }
        $folder = $this->tracked($real)
            ?? throw new \RuntimeException("$path leads out of the project through a link that is not followed. Start in $this->root to compare the project.");
        return new Git($folder, $this->relative("$folder/"));
    }

    /** @return list<string> extensions whose changes the git of the root does not have */
    public function trackedApart(): array
    {
        $result = [];
        foreach (glob("$this->root/{" . static::LINKS . '}', GLOB_BRACE | GLOB_ONLYDIR) ?: [] as $directory) {
            $folder = $this->tracked((string)realpath($directory));
            if ($folder !== null && $folder !== $this->root && self::repository($folder) !== null) {
                $result[$folder] = rtrim($this->relative("$folder/"), '/');
            }
        }
        if (!$result) {
            return [];
        }
        try {
            $files = explode("\0", (new Git($this->root))->run('ls-files', '-z', '--', ...array_values($result)));
        } catch (\RuntimeException) {
            $files = [];
        }
        // An extension can have files in both. For a submodule the root knows only the folder.
        $result = array_filter($result, static fn($folder) => !array_filter($files, static fn($file) => str_starts_with($file, "$folder/")));
        sort($result);
        return $result;
    }

    /**
     * Only the part of a repository that is in the project: the root, or a linked extension, can be a folder in a larger one.
     *
     * @return string|null null for a folder outside the project
     */
    private function tracked(string $real): ?string
    {
        foreach ([$this->root, ...array_keys($this->links())] as $part) {
            if (str_starts_with("$real/", "$part/")) {
                $repository = self::repository($real);
                return $repository !== null && str_starts_with("$repository/", "$part/") ? $repository : $part;
            }
        }
        return null;
    }

    /** The nearest folder at or above another one that is a git repository. A worktree and a submodule have a file ".git". */
    private static function repository(string $directory): ?string
    {
        for ($d = $directory; ; $d = dirname($d)) {
            if (is_file("$d/.git") || is_file("$d/.git/HEAD")) {
                return $d;
            }
            if ($d === dirname($d)) {
                return null;
            }
        }
    }

    public static function isTest(string $file): bool
    {
        return (bool)preg_match('~(^|/)(dev/tests|tests?)/~i', $file);
    }

    protected function addPsr4(array $map, string $base): void
    {
        foreach ($map as $prefix => $dirs) {
            foreach ((array)$dirs as $dir) {
                $this->psr4[$prefix][] = rtrim("$base/$dir", '/');
            }
        }
        uksort($this->psr4, static fn($a, $b) => strlen($b) <=> strlen($a));
    }

    /**
     * @param list<string> $directories
     * @param list<string> $extensions
     * @param list<string> $without names of folders
     * @return list<string> sorted: file systems list files in different orders, the result must be the same on every machine
     */
    protected function filesIn(array $directories, array $extensions, array $without): array
    {
        $files = [];
        foreach ($directories as $directory) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                static fn($f) => !$f->isDir() || !in_array($f->getFilename(), $without, true)
            ));
            foreach ($iterator as $file) {
                if (in_array($file->getExtension(), $extensions, true)) {
                    $files[$file->getPathname()] = true;
                }
            }
        }
        ksort($files, SORT_STRING);
        return array_keys($files);
    }

    protected function json(string $file): array
    {
        return is_file($file) ? (json_decode((string)file_get_contents($file), true) ?: []) : [];
    }
}
