<?php
declare(strict_types=1);

namespace ImpactGraph\Tests;

use ImpactGraph\Analyzer;
use ImpactGraph\ClassRepository;
use ImpactGraph\CoverageReport;
use ImpactGraph\EndToEndTests;
use ImpactGraph\Git;
use ImpactGraph\Graph;
use PHPUnit\Framework\Attributes\BeforeClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** An extension that has its own git repository inside a shop. */
final class OwnGitTest extends TestCase
{
    private const APART = 'Git tracks these folders apart from the project, their changes are not in this report: ';

    private string $directory;
    private string $shop;

    /** Git sets these for a hook. With them the tests would commit into the repository of the hook. */
    #[BeforeClass]
    public static function forgetTheRepositoryOfAHook(): void
    {
        array_map(putenv(...), ['GIT_DIR', 'GIT_WORK_TREE', 'GIT_INDEX_FILE', 'GIT_COMMON_DIR', 'GIT_OBJECT_DIRECTORY', 'GIT_ALTERNATE_OBJECT_DIRECTORIES', 'GIT_PREFIX']);
    }

    protected function setUp(): void
    {
        $this->directory = realpath(sys_get_temp_dir()) . '/impact graph ' . bin2hex(random_bytes(6));
        $this->shop = "$this->directory/shop";
        $this->write('shop/root', '');
        $this->write('shop/composer.json', '{"autoload": {"psr-4": {"Shop\\\\": "src/", "Acme\\\\": "code/Acme/src/"}}}');
        $this->write('shop/.gitignore', "/code/\n/vendor/\n/var/\n");
        $this->write('shop/src/Caller.php', "<?php\nnamespace Shop;\nclass Caller\n{\n"
            . "    public function run(\\Acme\\Service \$service)\n    {\n        return \$service->start();\n    }\n}\n");
        $this->write('shop/code/Acme/src/Service.php', "<?php\nnamespace Acme;\nclass Service\n{\n"
            . "    public function start()\n    {\n        return 1;\n    }\n\n    public function stop()\n    {\n        return 0;\n    }\n}\n");
        $this->write('shop/code/Acme/src/Old.php', "<?php\nnamespace Acme;\nclass Old\n{\n    public function gone()\n    {\n    }\n}\n");
        $this->write('shop/code/Acme/wiring.xml', 'Acme\Service');
        $this->write('shop/code/Plain/readme.txt', '');
        $this->commit('shop');
        $this->commit('shop/code/Acme');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->directory));
    }

    #[DataProvider('places')]
    public function testTheGitNearestToTheStartIsCompared(string $start): void
    {
        $this->changeBoth();
        $graph = $this->diff($start);
        self::assertSame(['Acme\Service::start'], $this->changed($graph));
        self::assertSame('code/Acme/src/Service.php', $graph->nodes['Acme\Service::start']['file']);
        self::assertSame('src/Caller.php', $graph->nodes['Shop\Caller::run']['file']);
        self::assertStringStartsWith('Changes in code/Acme since ', $graph->title);
        self::assertSame([], $this->apart($graph));
    }

    /** @return array<string, array{string}> */
    public static function places(): array
    {
        return ['the extension' => ['shop/code/Acme'], 'with a slash' => ['shop/code/Acme/'], 'a folder in it' => ['shop/code/Acme/src'],
            'a file in it' => ['shop/code/Acme/src/Service.php'], 'a way with dots' => ['shop/src/../code/Acme/src/..']];
    }

    #[DataProvider('shopPlaces')]
    public function testFromTheShopTheReportIsThatOfTheShopAndNamesTheExtension(string $start): void
    {
        $this->changeBoth();
        $graph = $this->diff($start);
        self::assertSame(['Shop\Caller::run'], $this->changed($graph));
        self::assertStringStartsWith('Changes since ', $graph->title);
        self::assertSame([self::APART . 'code/Acme. Start in one of them to see its changes.'], $this->apart($graph));
    }

    /** @return array<string, array{string}> */
    public static function shopPlaces(): array
    {
        return ['the root' => ['shop'], 'a folder' => ['shop/src'], 'the folder of all extensions' => ['shop/code'],
            'an extension without its own git' => ['shop/code/Plain']];
    }

    public function testNothingIsNamedWhenTheShopTracksEverything(): void
    {
        exec('rm -rf ' . escapeshellarg("$this->shop/code/Acme/.git"));
        // Something with this name is not a repository.
        mkdir("$this->shop/code/Plain/.git");
        self::assertSame([], $this->apart($this->diff('shop')));
        self::assertStringStartsWith('Changes since ', $this->diff('shop/code/Plain')->title);
    }

    public function testAnExtensionThatTheShopTracksTooIsInItsReport(): void
    {
        $this->write('shop/.gitignore', "/vendor/\n");
        exec('mv ' . escapeshellarg("$this->shop/code/Acme/.git") . ' ' . escapeshellarg("$this->directory/git"));
        $this->commit('shop');
        rename("$this->directory/git", "$this->shop/code/Acme/.git");
        // A submodule: the shop knows only its commit.
        $this->write('shop/code/Sub/a.txt', '');
        $this->commit('shop/code/Sub');
        $this->git('shop', '-c', 'advice.addEmbeddedRepo=false', 'add', 'code/Sub');
        $this->changeBoth();
        self::assertSame(['Acme\Service::start', 'Shop\Caller::run'], $this->changed($graph = $this->diff('shop')));
        self::assertSame([self::APART . 'code/Sub. Start in one of them to see its changes.'], $this->apart($graph));
        self::assertSame(['Acme\Service::start'], $this->changed($this->diff('shop/code/Acme')));
    }

    public function testManyExtensionsAreShortened(): void
    {
        foreach (range(1, 6) as $i) {
            $this->write("shop/code/Z$i/a.txt", '');
            $this->commit("shop/code/Z$i");
        }
        self::assertSame([self::APART . 'code/Acme, code/Z1, code/Z2, code/Z3, code/Z4 and 2 more. Start in one of them to see its changes.'],
            $this->apart($this->diff('shop')));
    }

    public function testAnExtensionIsNamedOnceAlsoWithASecondNameInTheShop(): void
    {
        mkdir("$this->shop/vendor/acme", 0777, true);
        symlink("$this->shop/code/Acme", "$this->shop/vendor/acme/acme");
        self::assertCount(1, $this->apart($graph = $this->diff('shop')));
        self::assertSame(1, substr_count($this->apart($graph)[0], '/Acme') + substr_count($this->apart($graph)[0], '/acme/acme'));
    }

    public function testTheGitOfAllExtensionsTogether(): void
    {
        exec('rm -rf ' . escapeshellarg("$this->shop/code/Acme/.git"));
        $this->commit('shop/code');
        $this->changeBoth();
        self::assertSame(['Acme\Service::start'], $this->changed($graph = $this->diff('shop/code/Acme/src')));
        self::assertStringStartsWith('Changes in code since ', $graph->title);
        self::assertSame([self::APART . 'code. Start in one of them to see its changes.'], $this->apart($this->diff('shop')));
    }

    /** Git writes a file and not a folder ".git" for them. */
    public function testAWorktreeOrASubmodule(): void
    {
        rename("$this->shop/code/Acme/.git", "$this->directory/git of acme");
        $this->write('shop/code/Acme/.git', "gitdir: $this->directory/git of acme\n");
        $this->changeBoth();
        self::assertSame(['Acme\Service::start'], $this->changed($this->diff('shop/code/Acme')));
        self::assertCount(1, $this->apart($this->diff('shop')));
    }

    /** @param string $repository folder with ".git", $extension folder that the shop has as a link */
    #[DataProvider('linked')]
    public function testAnExtensionBehindALink(string $repository, string $extension, string $start): void
    {
        mkdir(dirname("$this->directory/$extension"), 0777, true);
        rename("$this->shop/code/Acme", "$this->directory/$extension");
        exec('rm -rf ' . escapeshellarg("$this->directory/$extension/.git"));
        symlink("$this->directory/$extension", "$this->shop/code/Acme");
        $this->write("$repository/other/Other.php", "<?php\nclass Other\n{\n    public function run()\n    {\n    }\n}\n");
        $this->commit($repository);
        $this->write("$repository/other/Other.php", "<?php\nclass Other\n{\n    public function run()\n    {\n        return 1;\n    }\n}\n");
        $this->changeBoth();
        $graph = $this->diff($start);
        self::assertContains('Acme\Service::start', $this->changed($graph));
        self::assertNotContains('Shop\Caller::run', $this->changed($graph));
        self::assertSame('code/Acme/src/Service.php', $graph->nodes['Acme\Service::start']['file']);
        self::assertArrayHasKey('Acme\Service::start|Shop\Caller::run|called by', $graph->edges);
        self::assertStringStartsWith('Changes in code/Acme since ', $graph->title);
        self::assertSame($repository === $extension, in_array('Other::run', $this->changed($graph), true), 'Only the extension belongs to the shop');
        self::assertSame([self::APART . 'code/Acme. Start in one of them to see its changes.'], $this->apart($this->diff('shop')));
    }

    /** @return array<string, array{string, string, string}> */
    public static function linked(): array
    {
        return [
            'its own repository' => ['mine/acme', 'mine/acme', 'shop/code/Acme'],
            'a folder in it' => ['mine/acme', 'mine/acme', 'shop/code/Acme/src'],
            'one of several in a repository' => ['mine', 'mine/acme', 'shop/code/Acme/src'],
        ];
    }

    public function testALinkedExtensionInTheRepositoryOfTheShop(): void
    {
        // Shop and extensions are folders of one repository.
        exec('rm -rf ' . escapeshellarg("$this->shop/.git") . ' ' . escapeshellarg("$this->shop/code/Acme/.git"));
        rename("$this->shop/code/Acme", "$this->directory/acme");
        symlink("$this->directory/acme", "$this->shop/code/Acme");
        $this->commit('');
        $this->changeBoth();
        self::assertSame(['Acme\Service::start'], $this->changed($this->diff('shop/code/Acme')));
        self::assertSame(['Shop\Caller::run'], $this->changed($this->diff('shop')));
        self::assertCount(1, $this->apart($this->diff('shop')));
    }

    public function testALinkedExtensionWithoutGitIsNotComparedWithTheShop(): void
    {
        exec('rm -rf ' . escapeshellarg("$this->shop/code/Acme/.git"));
        rename("$this->shop/code/Acme", "$this->directory/acme");
        symlink("$this->directory/acme", "$this->shop/code/Acme");
        self::assertSame("Not a git repository: $this->directory/acme\nStart in $this->shop to compare the project and not code/Acme.", $this->reason('shop/code/Acme'));
        self::assertSame([], $this->apart($this->diff('shop')));
    }

    /** All extensions are one link here. The tool names files by the links to single extensions. */
    public function testALinkThatTheToolDoesNotFollowIsNotComparedWithTheShop(): void
    {
        rename("$this->shop/code", "$this->directory/all");
        symlink("$this->directory/all", "$this->shop/code");
        self::assertSame("$this->directory/shop/code/Acme/src leads out of the project through a link that is not followed. "
            . "Start in $this->shop to compare the project.", $this->reason('shop/code/Acme/src'));
        self::assertStringStartsWith('Changes since ', $this->diff('shop')->title);
        // A symbol is not compared, it needs git only for uncommitted changes.
        foreach (['shop/code/Acme/src', 'shop/code/Acne'] as $start) {
            $graph = (new Analyzer(new FakeShop($this->shop, false), "$this->directory/$start"))->symbol('Shop\Caller::run', 1, $this->coverage('2099-01-01'));
            self::assertSame(['starts'], array_column($graph->check['e2e']['tests'], 'title'));
        }
    }

    public function testWithoutGitNoOtherFolderIsSuggested(): void
    {
        $path = getenv('PATH');
        putenv("PATH=$this->directory");
        try {
            self::assertSame('The program "git" was not found', $this->reason('shop'));
            self::assertSame('The program "git" was not found', $this->reason('shop/code/Acme'));
        } finally {
            putenv("PATH=$path");
        }
    }

    public function testABranchThatOnlyTheExtensionHas(): void
    {
        $this->git('shop/code/Acme', 'branch', 'base');
        $this->changeBoth();
        $this->commit('shop/code/Acme');
        self::assertSame(['Acme\Service::start'], $this->changed($this->diff('shop/code/Acme', 'base')));
        self::assertSame([], $this->changed($this->diff('shop/code/Acme')));
        self::assertSame("Git does not know the branch or commit base\n" . self::APART . 'code/Acme. Start in one of them to see its changes.',
            $this->reason('shop', 'base'));
    }

    public function testABranchThatOnlyTheShopHas(): void
    {
        $this->git('shop', 'branch', 'base');
        self::assertSame("Git does not know the branch or commit base\nStart in $this->shop to compare the project and not code/Acme.", $this->reason('shop/code/Acme', 'base'));
    }

    /** Git names the repository of a hook to every program that the hook starts. */
    public function testAHookOfTheShop(): void
    {
        $this->changeBoth();
        $names = ['GIT_DIR' => "$this->shop/.git", 'GIT_WORK_TREE' => $this->shop, 'GIT_INDEX_FILE' => "$this->shop/.git/index"];
        foreach ($names as $name => $value) {
            putenv("$name=$value");
        }
        try {
            $extension = $this->diff('shop/code/Acme/src');
            $shop = $this->diff('shop');
        } finally {
            array_map(putenv(...), array_keys($names));
        }
        self::assertSame(['Acme\Service::start'], $this->changed($extension));
        self::assertSame(['Shop\Caller::run'], $this->changed($shop));
    }

    public function testTheShopItselfIsNotInGit(): void
    {
        exec('rm -rf ' . escapeshellarg("$this->shop/.git"));
        $this->changeBoth();
        self::assertSame(['Acme\Service::start'], $this->changed($this->diff('shop/code/Acme')));
        self::assertSame("Not a git repository: $this->shop\n" . self::APART . 'code/Acme. Start in one of them to see its changes.', $this->reason('shop'));
    }

    public function testAFolderThatDoesNotExistIsNotTheShop(): void
    {
        self::assertSame("Not found: $this->directory/shop/code/Acne", $this->reason('shop/code/Acne'));
    }

    public function testRemovedMovedAndDeclaredFilesAreReadFromTheGitOfTheExtension(): void
    {
        unlink("$this->shop/code/Acme/src/Old.php");
        rename("$this->shop/code/Acme/src/Service.php", "$this->shop/code/Acme/src/Moved.php");
        $this->write('shop/code/Acme/wiring.xml', 'Acme\Other');
        $this->write('shop/code/Acme/readme.md', 'x');
        $this->git('shop/code/Acme', 'add', '-A');
        $graph = $this->diff('shop/code/Acme');
        self::assertSame(['Acme\Old::gone', 'changed code/Acme/wiring.xml'], $this->changed($graph));
        self::assertSame('removed', $graph->nodes['Acme\Old::gone']['change']);
        self::assertSame(['code/Acme/readme.md: file type is not analysed', 'code/Acme/src/Moved.php: moved, the code is the same'], $graph->skipped);
    }

    public function testANewFileWithoutGitAdd(): void
    {
        $this->write('shop/code/Acme/src/Neu.php', '<?php');
        $this->write('shop/src/InTheShop.php', '<?php');
        self::assertSame(['New files that git does not know yet are not in this report: code/Acme/src/Neu.php. Run "git add" to include them.'],
            $this->warnings($this->diff('shop/code/Acme'), 'New files'));
    }

    public function testTheTestsThatRanTheExtension(): void
    {
        $this->changeBoth();
        $graph = $this->diff('shop/code/Acme', 'HEAD', $this->coverage('2099-01-01'));
        self::assertSame(['starts'], array_column($graph->check['e2e']['tests'], 'title'));
        self::assertSame([], $graph->check['e2e']['changedAfterRun']);
        $graph = $this->diff('shop/code/Acme', 'HEAD', $this->coverage('2001-01-01'));
        self::assertSame(['code/Acme/src/Service.php'], $graph->check['e2e']['changedAfterRun']);
        // The caller is in the git of the shop, which does not have the commit of the extension.
        self::assertTrue($graph->nodes['Shop\Caller::run']['coverage']['changedAfterRun']);
    }

    #[DataProvider('repositoriesOfTheExtension')]
    public function testFromTheShopTheGitOfTheExtensionTellsWhatChangedAfterTheRun(bool $isLinked): void
    {
        $this->useAToolOfTheShop();
        if ($isLinked) {
            rename("$this->shop/code/Acme", "$this->directory/elsewhere");
            symlink("$this->directory/elsewhere", "$this->shop/code/Acme");
        }
        $this->write('shop/src/Tool.php', str_replace('return 1', 'return 2', (string)file_get_contents("$this->shop/src/Tool.php")));
        foreach (['2001-01-01' => ['code/Acme/src/Service.php'], '2099-01-01' => []] as $run => $changed) {
            $shop = new Analyzer(new FakeShop($this->shop, false), $this->shop);
            foreach ([$shop->diff('HEAD', 2, $this->coverage($run)), $shop->symbol('Shop\Tool::work', 2, $this->coverage($run))] as $graph) {
                self::assertSame(['starts'], array_column($graph->check['e2e']['tests'], 'title'));
                self::assertSame($changed, $graph->check['e2e']['changedAfterRun']);
                self::assertSame((bool)$changed, $graph->nodes['Acme\Service::start']['coverage']['changedAfterRun']);
            }
        }
    }

    /** @return array<string, array{bool}> */
    public static function repositoriesOfTheExtension(): array
    {
        return ['in the shop' => [false], 'behind a link' => [true]];
    }

    /** In a shallow clone the oldest commit seems to have written every file. */
    public function testAShallowCloneDoesNotTellWhatChangedAfterTheRun(): void
    {
        $this->write('shop/readme.md', 'x');
        $this->commit('shop');
        $this->write('shop/src/Caller.php', str_replace('$service->start()', '(int)$service->start()', (string)file_get_contents("$this->shop/src/Caller.php")));
        $this->commit('shop');
        $note = ['This clone is shallow: git cannot tell whether the code changed after the run of the E2E tests. "git fetch --unshallow" loads the history.'];
        $changedAfterRun = function (int $depth, string $run) use ($note): array {
            $this->git('', 'clone', '-q', "--depth=$depth", "file://$this->shop", "$this->directory/depth $depth $run");
            $shop = "$this->directory/depth $depth $run";
            file_put_contents("$shop/src/Caller.php", str_replace('return', 'return 1 +', (string)file_get_contents("$shop/src/Caller.php")));
            $graph = (new Analyzer(new FakeShop($shop, false), $shop))->diff('HEAD', 1, $this->coverage($run));
            self::assertSame(['starts'], array_column($graph->check['e2e']['tests'], 'title'));
            return [$graph->check['e2e']['changedAfterRun'], $this->warnings($graph, 'This clone is shallow')];
        };
        self::assertSame([[], $note], $changedAfterRun(1, '2001-01-01'));
        self::assertSame([['src/Caller.php'], []], $changedAfterRun(2, '2001-01-01'), 'The commit before the last change is in the clone');
        self::assertSame([['src/Caller.php'], []], $changedAfterRun(9, '2001-01-01'), 'The whole history');
        self::assertSame([[], []], $changedAfterRun(1, '2099-01-01'), 'Older than the run in any case');
    }

    /** The report has the lines before the change, so they come from the git of the class, wherever the user is. */
    #[DataProvider('movedSymbols')]
    public function testTheTestsOfASymbolThatHasMoved(string $start, string $file, string $symbol): void
    {
        $this->write("shop/$file", (string)preg_replace('/^class /m', "// One\n// Two\n// Three\n// Four\n// Five\nclass ",
            (string)file_get_contents("$this->shop/$file")));
        $graph = (new Analyzer(new FakeShop($this->shop, false), "$this->directory/$start"))->symbol($symbol, 1, $this->coverage('2099-01-01'));
        self::assertSame([$symbol], $graph->check['e2e']['tests'][0]['methods'] ?? null);
        self::assertTrue($graph->check['e2e']['tests'][0]['exact']);
    }

    /** @return array<string, array{string, string, string}> */
    public static function movedSymbols(): array
    {
        $extension = ['code/Acme/src/Service.php', 'Acme\Service::start'];
        $shop = ['src/Caller.php', 'Shop\Caller::run'];
        return ['of the extension, from there' => ['shop/code/Acme', ...$extension], 'of the extension, from the shop' => ['shop', ...$extension],
            'of the shop, from there' => ['shop', ...$shop], 'of the shop, from the extension' => ['shop/code/Acme', ...$shop]];
    }

    /** The caller is in the other repository, and its lines have moved too. */
    #[DataProvider('starts')]
    public function testTheTestsOfACallerThatHasMoved(string $start, string $symbol, string $caller, string $file): void
    {
        $this->useAToolOfTheShop();
        $this->write("shop/$file", (string)preg_replace('/^class /m', "// One\n// Two\n// Three\n// Four\n// Five\nclass ",
            (string)file_get_contents("$this->shop/$file")));
        $graph = (new Analyzer(new FakeShop($this->shop, false), "$this->directory/$start"))->symbol($symbol, 1, $this->coverage('2099-01-01'));
        self::assertSame(1, $graph->nodes[$caller]['coverage']['tests'] ?? null);
    }

    /** @return array<string, array{string, string, string, string}> */
    public static function starts(): array
    {
        return ['from the shop' => ['shop', 'Acme\Service::start', 'Shop\Caller::run', 'src/Caller.php'],
            'from the extension' => ['shop/code/Acme', 'Shop\Tool::work', 'Acme\Service::start', 'code/Acme/src/Service.php']];
    }

    /** The last commit of the shop for these files is the one that removed them. */
    public function testTheShopTrackedTheExtensionBefore(): void
    {
        $this->useAToolOfTheShop();
        rename("$this->shop/code/Acme/.git", "$this->directory/git");
        $this->git('shop', 'add', '-f', 'code/Acme/src');
        $this->git('shop', 'commit', '-qm', 'x');
        rename("$this->directory/git", "$this->shop/code/Acme/.git");
        $this->git('shop', 'rm', '-rq', '--cached', 'code/Acme/src');
        putenv('GIT_COMMITTER_DATE=2010-01-01T00:00:00Z');
        try {
            $this->git('shop', 'commit', '-qm', 'x');
        } finally {
            putenv('GIT_COMMITTER_DATE');
        }
        $graph = (new Analyzer(new FakeShop($this->shop, false), $this->shop))->symbol('Shop\Tool::work', 1, $this->coverage('2020-01-01'));
        self::assertTrue($graph->nodes['Acme\Service::start']['coverage']['changedAfterRun'] ?? null);
    }

    /** For example without the network in a clone that loads its objects only when it needs them. */
    public function testAFileThatIsGoneAndThatGitCannotTellAbout(): void
    {
        $project = new FakeShop($this->shop, false);
        $classes = new ClassRepository($project);
        $graph = (new Analyzer($project, $this->shop))->symbol('Shop\Caller::run', 1);
        $before = ['src/Gone.php' => ['path' => 'src/Gone.php', 'classes' => $classes->inFile("$this->shop/src/Caller.php")]];
        (new EndToEndTests($this->coverage('2001-01-01', 'src/Gone.php'), $classes, $project, new Git($this->shop), $before, str_repeat('0', 40)))->addTo($graph);
        self::assertSame(['starts'], array_column($graph->check['e2e']['tests'], 'title'));
        self::assertSame([], $graph->check['e2e']['changedAfterRun']);
    }

    public function testTheTestsOfATemplateBehindALinkThatIsNotFollowed(): void
    {
        rename("$this->shop/src", "$this->directory/src");
        symlink("$this->directory/src", "$this->shop/src");
        $this->write('src/view.phtml', "<?php\n/** @var \\Acme\\Service \$service */\n\n\n\n\necho \$service->start();\n");
        $this->changeBoth();
        $graph = $this->diff('shop/code/Acme', 'HEAD', $this->coverage('2001-01-01', 'src/view.phtml'));
        self::assertSame(1, $graph->nodes['src/view.phtml']['coverage']['tests']);
        self::assertFalse($graph->nodes['src/view.phtml']['coverage']['changedAfterRun']);
    }

    public function testARelativePathInsideALink(): void
    {
        rename("$this->shop/code/Acme", "$this->directory/acme");
        symlink("$this->directory/acme", "$this->shop/code/Acme");
        [$directory, $named] = [(string)getcwd(), getenv('PWD')];
        // The shell keeps the name of the link, so ".." is the folder in the shop.
        chdir("$this->shop/code/Acme/src");
        putenv("PWD=$this->shop/code/Acme/src");
        try {
            $project = new FakeShop($this->shop, false);
            self::assertSame('code/Acme/', $project->git('..')->prefix);
            self::assertSame('', $project->git('../..')->prefix);
        } finally {
            chdir($directory);
            putenv($named === false ? 'PWD' : "PWD=$named");
        }
    }

    /** The code that a tool of an older version runs. */
    public function testWithoutAStartTheRootIsCompared(): void
    {
        $this->changeBoth();
        $graph = (new Analyzer(new FakeShop($this->shop, false)))->diff('HEAD');
        self::assertSame(['Shop\Caller::run'], $this->changed($graph));
        self::assertSame([], $this->apart($graph));
    }

    public function testTheCommandUsesItsPath(): void
    {
        $this->changeBoth();
        ob_start();
        $code = (new FakeCli())->run(['impact-graph', 'diff', "--path=$this->shop/code/Acme", '--no-index']);
        $report = (string)ob_get_clean();
        self::assertSame(0, $code);
        self::assertStringContainsString('# Changes in code/Acme since ', $report);
        self::assertStringContainsString('## Changed: Acme\Service::start', $report);
        self::assertStringNotContainsString('## Changed: Shop\Caller::run', $report);
    }

    private function useAToolOfTheShop(): void
    {
        $this->write('shop/src/Tool.php', "<?php\nnamespace Shop;\nclass Tool\n{\n    public function work()\n    {\n        return 1;\n    }\n}\n");
        $this->commit('shop');
        $this->write('shop/code/Acme/src/Service.php', str_replace('return 1', 'return (new \Shop\Tool())->work()',
            (string)file_get_contents("$this->shop/code/Acme/src/Service.php")));
        $this->commit('shop/code/Acme');
    }

    private function changeBoth(): void
    {
        foreach (['shop/code/Acme/src/Service.php' => ['return 1;', 'return 2;'], 'shop/src/Caller.php' => ['return $service', 'return (int)$service']] as $file => [$from, $to]) {
            $code = str_replace($from, $to, (string)file_get_contents("$this->directory/$file"), $count);
            self::assertSame(1, $count);
            file_put_contents("$this->directory/$file", $code);
        }
    }

    private function diff(string $start, string $base = 'HEAD', ?CoverageReport $coverage = null): Graph
    {
        return (new Analyzer(new FakeShop($this->shop, false), "$this->directory/$start"))->diff($base, 2, $coverage);
    }

    private function reason(string $start, string $base = 'HEAD'): string
    {
        try {
            $this->diff($start, $base);
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            return $e->getMessage();
        }
        self::fail('No error');
    }

    /** @return list<string> */
    private function changed(Graph $graph): array
    {
        return array_keys(array_filter($graph->nodes, static fn($n) => $n['level'] === 0));
    }

    /** @return list<string> */
    private function apart(Graph $graph): array
    {
        return $this->warnings($graph, 'Git tracks');
    }

    /** @return list<string> */
    private function warnings(Graph $graph, string $start): array
    {
        return array_values(array_filter($graph->warnings, static fn(string $warning) => str_starts_with($warning, $start)));
    }

    /** One test ran line 7 of the service, before any change, and line 7 of its caller. */
    private function coverage(string $date, string $caller = 'src/Caller.php'): CoverageReport
    {
        $files = ['code/Acme/src/Service.php', $caller];
        $this->write('coverage/attribution/index.json', (string)json_encode(['schemaVersion' => 1, 'run' => 'a', 'attempts' => [['runner' => 'cypress', 'spec' => 'a.cy.js',
            'test' => ['starts'], 'project' => null, 'startedAt' => "{$date}T00:00:00.000Z"]]]));
        $this->write('coverage/attribution/php.json', (string)json_encode(['schemaVersion' => 1, 'run' => 'a',
            'files' => array_fill_keys($files, ['7' => ['0' => 1]])]));
        $this->write('coverage/php/line-coverage.json', (string)json_encode(array_fill_keys($files, ['7' => 1, '12' => 0])));
        return new CoverageReport("$this->directory/coverage");
    }

    private function write(string $path, string $content): void
    {
        @mkdir(dirname("$this->directory/$path"), 0777, true);
        file_put_contents("$this->directory/$path", $content);
    }

    /** Commits everything in a folder. The folder becomes a repository if it is none. */
    private function commit(string $folder): void
    {
        if (!file_exists("$this->directory/$folder/.git")) {
            $this->git($folder, 'init', '-q');
        }
        $this->git($folder, 'add', '-A');
        $this->git($folder, 'commit', '-qm', 'x', '--allow-empty');
    }

    private function git(string $folder, string ...$arguments): void
    {
        exec(implode(' ', array_map('escapeshellarg', ['git', '-C', "$this->directory/$folder", '-c', 'user.name=Test', '-c', 'user.email=test@example.com',
            '-c', 'commit.gpgsign=false', ...$arguments])) . ' 2>&1', $output, $code);
        self::assertSame(0, $code, implode("\n", $output));
    }
}
