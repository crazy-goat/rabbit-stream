<?php

declare(strict_types=1);

// Fails when a class name is written inline with its full name, in src/, tests/, examples/ or bin/.
// PHP-CS-Fixer imports most of them (`bin/lint.sh --fix`). This check finds the rest: a name whose
// short name is taken in the file, which needs `use ... as Alias`.
// Functions, constants, strings and comments (docblocks too) are not checked.
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;

require __DIR__ . '/../vendor/autoload.php';

$root = realpath($argv[1] ?? dirname(__DIR__));
if ($root === false || !is_dir($root . '/src')) {
    fwrite(STDERR, "Usage: php bin/check-inline-class-names.php [repository-root]\n");
    exit(2);
}

$finder = new class extends NodeVisitorAbstract {
    /** @var list<array{int, string}> */
    public array $found = [];

    private bool $namespaced = false;

    /** @var array<string, true> */
    private array $aliases = [];

    public function beforeTraverse(array $nodes): ?array
    {
        $this->found = [];
        $this->namespaced = false;
        $this->aliases = [];

        return null;
    }

    public function enterNode(Node $node): ?int
    {
        if ($node instanceof Node\Stmt\Namespace_) {
            $this->namespaced = $node->name instanceof Name;
            $this->aliases = [];

            return null;
        }

        if ($node instanceof Node\Stmt\Use_ || $node instanceof Node\Stmt\GroupUse) {
            foreach ($node->uses as $use) {
                $this->aliases[strtolower($use->getAlias()->name)] = true;
            }

            return NodeTraverser::DONT_TRAVERSE_CHILDREN;
        }

        // A function or constant name is allowed. Mark it before the traverser reaches it.
        if (
            ($node instanceof Node\Expr\FuncCall || $node instanceof Node\Expr\ConstFetch)
            && $node->name instanceof Name
        ) {
            $node->name->setAttribute('notAClass', true);
        }

        if ($node instanceof Name && $node->getAttribute('notAClass') !== true && $this->isInlineFullName($node)) {
            $this->found[] = [$node->getStartLine(), $node->toCodeString()];
        }

        return null;
    }

    private function isInlineFullName(Name $name): bool
    {
        if ($name->isFullyQualified()) {
            return true;
        }

        // Without a namespace, `Foo\Bar` is a full name too, unless `Foo` is an import.
        return !$this->namespaced
            && $name->isQualified()
            && !isset($this->aliases[strtolower($name->getFirst())]);
    }
};

$parser = (new ParserFactory())->createForNewestSupportedVersion();
$traverser = new NodeTraverser();
$traverser->addVisitor($finder);
$errors = [];

foreach (['src', 'tests', 'examples', 'bin'] as $directory) {
    if (!is_dir($root . '/' . $directory)) {
        continue;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS)
    );

    foreach ($iterator as $file) {
        if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
            continue;
        }

        $path = substr($file->getPathname(), strlen($root) + 1);

        try {
            $traverser->traverse($parser->parse((string) file_get_contents($file->getPathname())) ?? []);
        } catch (Error $e) {
            $errors[] = sprintf('%s: cannot parse: %s', $path, $e->getMessage());
            continue;
        }

        foreach ($finder->found as [$line, $name]) {
            $errors[] = sprintf('%s:%d: inline class name %s', $path, $line, $name);
        }
    }
}

if ($errors !== []) {
    sort($errors, SORT_NATURAL);
    fwrite(STDERR, "Import these classes with `use` (add an alias on a name clash):\n" . implode("\n", $errors) . "\n");
    exit(1);
}

echo "No inline class names found in src/, tests/, examples/ or bin/.\n";
exit(0);
