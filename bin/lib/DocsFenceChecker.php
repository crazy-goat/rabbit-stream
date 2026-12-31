<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Bin;

use PhpToken;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * Check constructor calls, and method calls on project classes, in one PHP docs fence.
 *
 * It never guesses: a call is checked only when the type of its receiver is known
 * from the fence itself. The limits are listed in bin/check-docs-symbols.php.
 *
 * A type is a pair: the class name, and whether the object is exactly of that
 * class (`new Foo()`) or can be a subclass or an implementation of it.
 *
 * @phpstan-type Type array{class-string, bool}
 */
final class DocsFenceChecker
{
    /** @var list<PhpToken> the code tokens, without whitespace and comments */
    private array $tokens = [];

    /** @var list<PhpToken> */
    private array $allTokens;

    /** @var array<int, int> index in $tokens => index in $allTokens */
    private array $positions = [];

    /** @var array<string, true> lower-case names of the classes the fence declares */
    private array $declared = [];

    /** @var array<int, string> index of a variable token => its scope and name */
    private array $keys = [];

    /** @var array<string, array{int, Type}> variable key => first binding position and type */
    private array $variables = [];

    /** @var list<string> */
    private array $errors = [];

    /** A namespace outside the project: there a bare name is not the project class. */
    private bool $foreignNamespace = false;

    private readonly int $lineOffset;

    /**
     * @param array<string, string>       $imports      lower-case alias => class name
     * @param array<string, ?class-string> $bareNames   lower-case name that needs no import => project class
     * @param list<class-string>          $projectTypes every loadable project class and interface
     */
    public function __construct(
        string $code,
        int $startLine,
        private readonly string $path,
        private readonly array $imports,
        private readonly array $bareNames,
        private readonly array $projectTypes,
        private readonly string $sourceNamespace,
    ) {
        $hasOpenTag = str_starts_with(ltrim($code), '<?');
        $this->lineOffset = $startLine - ($hasOpenTag ? 1 : 2);
        $this->allTokens = array_values(PhpToken::tokenize($hasOpenTag ? $code : "<?php\n" . $code));
        foreach ($this->allTokens as $position => $token) {
            if (!$token->isIgnorable()) {
                $this->positions[count($this->tokens)] = $position;
                $this->tokens[] = $token;
            }
        }
        foreach ($this->tokens as $index => $token) {
            if ($token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM]) && !$this->is($index - 1, T_NEW)) {
                $name = $this->tokens[$index + 1] ?? null;
                if ($name !== null && $name->is(T_STRING)) {
                    $this->declared[strtolower($name->text)] = true;
                }
            }
        }
        foreach ($this->tokens as $index => $token) {
            if ($token->is(T_NAMESPACE) && !str_starts_with($this->text($index + 1) . '\\', $sourceNamespace . '\\')) {
                $this->foreignNamespace = true;
            }
        }
        $this->separateScopes();
    }

    /** @return list<string> */
    public function check(): array
    {
        $this->errors = [];
        $this->inferVariables();
        foreach ($this->tokens as $index => $token) {
            if ($token->is(T_NEW)) {
                $this->checkConstructor($index);
            }
            $this->checkChain($index);
        }

        return $this->errors;
    }

    /**
     * Each function has its own variables. A closure shares the names in `use` with the outer
     * scope, and an arrow function shares every name that is not its parameter.
     */
    private function separateScopes(): void
    {
        foreach ($this->tokens as $index => $token) {
            if ($token->is(T_VARIABLE)) {
                $this->keys[$index] = '0' . $token->text;
            }
        }
        // An outer function comes before its inner functions, so the inner scope is set last.
        foreach ($this->tokens as $index => $token) {
            if (!$token->is([T_FUNCTION, T_FN]) || $this->is($index - 1, T_USE)) {
                continue;
            }
            $open = $this->parameterList($index);
            $cursor = $this->closing($open) + 1;
            $arrow = $token->is(T_FN);
            // The names that $listed holds are local in an arrow function and shared in a closure.
            $listed = [];
            if ($arrow) {
                $listed = $this->variableNames($open, $cursor);
                for ($depth = 0; isset($this->tokens[$cursor]); $cursor++) {
                    $depth += $this->depthChange($this->tokens[$cursor]);
                    if ($depth < 0 || ($depth === 0 && in_array($this->text($cursor), [',', ';'], true))) {
                        break;
                    }
                }
            } else {
                if ($this->is($cursor, T_USE)) {
                    $listed = $this->variableNames($cursor + 1, $this->closing($cursor + 1));
                }
                while (isset($this->tokens[$cursor]) && !in_array($this->text($cursor), ['{', ';'], true)) {
                    $cursor++;
                }
                $cursor = $this->text($cursor) === '{' ? $this->closing($cursor) : $cursor;
            }
            for ($inner = $open; $inner <= $cursor && isset($this->tokens[$inner]); $inner++) {
                $name = $this->text($inner);
                if ($this->is($inner, T_VARIABLE) && in_array($name, $listed, true) === $arrow) {
                    $this->keys[$inner] = $index . $name;
                }
            }
        }
    }

    /** @return list<string> */
    private function variableNames(int $from, int $to): array
    {
        $names = [];
        for ($cursor = $from; $cursor < $to; $cursor++) {
            if ($this->is($cursor, T_VARIABLE)) {
                $names[] = $this->tokens[$cursor]->text;
            }
        }

        return $names;
    }

    private function parameterList(int $function): int
    {
        $open = $function + 1;
        while (isset($this->tokens[$open]) && $this->tokens[$open]->text !== '(') {
            $open++;
        }

        return $open;
    }

    /** A variable has a type only when every binding in its scope gives the same class. */
    private function inferVariables(): void
    {
        // Later passes resolve bindings that depend on other variables.
        for ($pass = 0; $pass < 4; $pass++) {
            /** @var array<string, list<array{int, ?Type}>> $bindings */
            $bindings = [];
            foreach ($this->tokens as $index => $token) {
                if ($token->is(T_VARIABLE)) {
                    $this->collectVariableBinding($index, $bindings);
                } elseif ($token->is([T_FUNCTION, T_FN]) && !$this->is($index - 1, T_USE)) {
                    $this->collectParameters($index, $bindings);
                } elseif ($token->is(T_CATCH)) {
                    $this->collectCatch($index, $bindings);
                } elseif ($token->is(T_FOREACH)) {
                    $this->collectForeach($index, $bindings);
                } elseif ($token->text === '=' && $this->isDestructuring($index - 1)) {
                    $this->collectDestructuring($index - 1, $bindings);
                }
            }

            $this->variables = [];
            foreach ($bindings as $name => $list) {
                $class = null;
                $exact = true;
                foreach ($list as [, $type]) {
                    if ($type === null || ($class !== null && $class !== $type[0])) {
                        continue 2;
                    }
                    $class = $type[0];
                    $exact = $exact && $type[1];
                }
                if ($class !== null) {
                    $this->variables[$name] = [min(array_column($list, 0)), [$class, $exact]];
                }
            }
        }
    }

    /** @param array<string, list<array{int, ?Type}>> $bindings */
    private function collectVariableBinding(int $index, array &$bindings): void
    {
        $name = $this->keys[$index];
        $previous = $this->tokens[$index - 1] ?? null;
        if ($previous?->is(T_DOUBLE_COLON)) {
            return;
        }
        $unknown = $previous !== null && (
            $previous->is([T_GLOBAL, T_STATIC, T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG])
        );
        if ($unknown || $this->is($index + 1, T_INSTANCEOF)) {
            $bindings[$name][] = [$index, null];
            return;
        }
        $next = $this->tokens[$index + 1] ?? null;
        if ($next === null) {
            return;
        }
        if ($next->text === '=') {
            // `$x = null;` before a try block says nothing about the type.
            if (strtolower($this->text($index + 2)) === 'null' && $this->text($index + 3) === ';') {
                return;
            }
            $value = $this->expression($index + 2, false);
            $complete = $value !== null && in_array($this->text($value[1]), [';', ')'], true);
            $bindings[$name][] = [$index, $complete ? $value[0] : null];
        } elseif (
            $next->is([T_COALESCE_EQUAL, T_CONCAT_EQUAL, T_PLUS_EQUAL, T_MINUS_EQUAL, T_INC, T_DEC])
        ) {
            $bindings[$name][] = [$index, null];
        }
    }

    /** @param array<string, list<array{int, ?Type}>> $bindings */
    private function collectParameters(int $index, array &$bindings): void
    {
        $open = $this->parameterList($index);
        foreach ($this->arguments($open) as $parameter) {
            [$from, $to] = $parameter;
            for ($cursor = $from; $cursor < $to; $cursor++) {
                if (!$this->tokens[$cursor]->is(T_VARIABLE)) {
                    continue;
                }
                $typeIndex = $cursor - 1;
                $class = null;
                if ($typeIndex >= $from && !in_array($this->text($typeIndex - 1), ['|', '&'], true)) {
                    $class = $this->resolve($typeIndex);
                }
                $bindings[$this->keys[$cursor]][] = [$cursor, $class === null ? null : [$class, false]];
                break;
            }
        }
    }

    /** @param array<string, list<array{int, ?Type}>> $bindings */
    private function collectCatch(int $index, array &$bindings): void
    {
        // catch ( Type $e )
        $variable = $this->tokens[$index + 3] ?? null;
        if ($variable?->is(T_VARIABLE)) {
            $class = $this->resolve($index + 2);
            $bindings[$this->keys[$index + 3]][] = [$index + 3, $class === null ? null : [$class, false]];
            return;
        }
        // catch (A | B $e): more than one type, so the variable is unknown.
        for ($cursor = $index + 1; isset($this->tokens[$cursor]) && $this->text($cursor) !== ')'; $cursor++) {
            if ($this->tokens[$cursor]->is(T_VARIABLE)) {
                $bindings[$this->keys[$cursor]][] = [$cursor, null];
            }
        }
    }

    /** @param array<string, list<array{int, ?Type}>> $bindings */
    private function collectForeach(int $index, array &$bindings): void
    {
        $depth = 0;
        $afterAs = false;
        for ($cursor = $index + 1; isset($this->tokens[$cursor]); $cursor++) {
            $token = $this->tokens[$cursor];
            $depth += $this->depthChange($token);
            if ($depth === 0) {
                return;
            }
            if ($token->is(T_AS)) {
                $afterAs = true;
            } elseif ($afterAs && $token->is(T_VARIABLE)) {
                $bindings[$this->keys[$cursor]][] = [$cursor, null];
            }
        }
    }

    /** Whether the bracket at $close ends `[...]` or `list(...)` that starts a destructuring. */
    private function isDestructuring(int $close): bool
    {
        if (!in_array($this->text($close), [']', ')'], true)) {
            return false;
        }
        $depth = 0;
        for ($open = $close; $open > 0; $open--) {
            $depth -= $this->depthChange($this->tokens[$open]);
            if ($depth === 0) {
                break;
            }
        }
        if ($this->text($close) === ')') {
            return $this->is($open - 1, T_LIST);
        }

        // After anything else the bracket is an index, as in `$map[$key] = 1`.
        return $this->is($open - 1, T_ELSE)
            || in_array($this->text($open - 1), ['', ';', '{', '}', '(', ')', ':', '='], true);
    }

    /** @param array<string, list<array{int, ?Type}>> $bindings */
    private function collectDestructuring(int $close, array &$bindings): void
    {
        $depth = 0;
        for ($cursor = $close; $cursor >= 0; $cursor--) {
            $token = $this->tokens[$cursor];
            $depth -= $this->depthChange($token);
            if ($token->is(T_VARIABLE)) {
                $bindings[$this->keys[$cursor]][] = [$cursor, null];
            }
            if ($depth === 0) {
                return;
            }
        }
    }

    /** Check every method call of the chain that starts at $index. */
    private function checkChain(int $index): void
    {
        $token = $this->tokens[$index];
        $previous = $this->tokens[$index - 1] ?? null;
        if ($previous?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW])) {
            return;
        }
        $parenthesizedNew = $token->text === '(' && $this->is($index + 1, T_NEW);
        if ($parenthesizedNew || $token->is([T_NEW, T_VARIABLE]) || $this->is($index + 1, T_DOUBLE_COLON)) {
            $this->expression($index, true);
        }
    }

    /**
     * Evaluate a chain such as `Foo::create()->bar()`.
     *
     * @return ?array{?Type, int} the type of the chain and the index of the token after it
     */
    private function expression(int $index, bool $report): ?array
    {
        $token = $this->tokens[$index] ?? null;
        if ($token === null) {
            return null;
        }
        if ($token->text === '(' && $this->is($index + 1, T_NEW)) {
            $inner = $this->expression($index + 1, false);
            if ($inner === null || $this->text($inner[1]) !== ')') {
                return null;
            }
            [$type, $next] = [$inner[0], $inner[1] + 1];
        } elseif ($token->is(T_NEW)) {
            $class = $this->resolve($index + 1);
            $type = $class === null ? null : [$class, true];
            $next = $this->text($index + 2) === '(' ? $this->closing($index + 2) + 1 : $index + 2;
        } elseif ($token->is(T_VARIABLE)) {
            $variable = $this->variables[$this->keys[$index]] ?? null;
            $type = $variable !== null && $variable[0] < $index ? $variable[1] : null;
            $next = $index + 1;
        } elseif ($this->is($index + 1, T_DOUBLE_COLON) && $this->text($index + 3) === '(') {
            $class = $this->resolve($index);
            if ($class === null) {
                return null;
            }
            $type = $this->call([$class, true], $index + 2, true, $report);
            $next = $this->closing($index + 3) + 1;
        } else {
            return null;
        }

        while (
            $this->is($next, T_OBJECT_OPERATOR) || $this->is($next, T_NULLSAFE_OBJECT_OPERATOR)
        ) {
            if (!$this->is($next + 1, T_STRING) || $this->text($next + 2) !== '(') {
                return [null, $next];
            }
            $type = $type === null ? null : $this->call($type, $next + 1, false, $report);
            $next = $this->closing($next + 2) + 1;
        }

        return [$type, $next];
    }

    /**
     * @param Type $type
     *
     * @return ?Type the declared return type of the method
     */
    private function call(array $type, int $nameIndex, bool $static, bool $report): ?array
    {
        [$class, $exact] = $type;
        $method = $this->text($nameIndex);
        if (preg_match('/^\w+$/', $method) !== 1) {
            return null;
        }

        // An object typed as a non-exact class can be any project subclass or implementation of it.
        $candidates = [$class];
        if (!$exact) {
            foreach ($this->projectTypes as $candidate) {
                if (is_subclass_of($candidate, $class)) {
                    $candidates[] = $candidate;
                }
            }
        }

        $found = null;
        $hidden = false;
        foreach ($candidates as $candidate) {
            $reflection = new ReflectionClass($candidate);
            $exists = $reflection->hasMethod($method);
            if ($exists && $reflection->getMethod($method)->isPublic()) {
                $found = $reflection->getMethod($method);
                break;
            }
            // PHP also sends a call of a hidden method to the magic method.
            if ($reflection->hasMethod($static ? '__callStatic' : '__call')) {
                return null;
            }
            $hidden = $hidden || $exists;
        }

        if (!$found instanceof ReflectionMethod) {
            if ($report) {
                $this->error(
                    $nameIndex,
                    sprintf($hidden ? 'method %s::%s() is not public' : 'unknown method %s::%s()', $class, $method)
                );
            }
            return null;
        }

        return $this->returnType($found, $class);
    }

    /**
     * @param class-string $receiver
     *
     * @return ?Type
     */
    private function returnType(ReflectionMethod $method, string $receiver): ?array
    {
        $returnType = $method->getReturnType();
        if (!$returnType instanceof ReflectionNamedType) {
            return null;
        }
        $name = match ($returnType->getName()) {
            'static' => $receiver,
            'self' => $method->getDeclaringClass()->getName(),
            default => $returnType->getName(),
        };

        return in_array($name, $this->projectTypes, true) ? [$name, false] : null;
    }

    private function checkConstructor(int $index): void
    {
        $open = $index + 2;
        $hasList = $this->text($open) === '(';
        $class = $this->resolve($index + 1);
        if ($class === null) {
            if ($hasList) {
                $this->checkImport($index + 1);
            }
            return;
        }
        $reflection = new ReflectionClass($class);
        $constructor = $reflection->getConstructor();
        if ($constructor instanceof ReflectionMethod && !$constructor->isPublic()) {
            $this->error($index + 1, sprintf('constructor of %s is not public', $class));
            return;
        }
        $parameters = $constructor?->getParameters() ?? [];
        $names = array_map(static fn (ReflectionParameter $parameter): string => $parameter->getName(), $parameters);

        $positional = 0;
        $named = [];
        $elided = false;
        foreach ($hasList ? $this->arguments($open) : [] as [$from]) {
            if (in_array($this->text($from), ['...', '…'], true)) {
                $elided = true;
            } elseif ($this->text($from + 1) !== ':') {
                $positional++;
            } else {
                $name = $this->text($from);
                $named[] = $name;
                if (!in_array($name, $names, true) && $constructor?->isVariadic() !== true) {
                    $this->error($from, sprintf('unknown named argument %s for %s', $name, $class));
                }
            }
        }

        if ($elided || $reflection->isAbstract() || $reflection->isInterface() || $this->hasElidingComment($open)) {
            return;
        }
        foreach ($parameters as $position => $parameter) {
            if ($position < $positional || $parameter->isOptional() || in_array($parameter->getName(), $named, true)) {
                continue;
            }
            $this->error(
                $index + 1,
                sprintf('missing required argument $%s for %s', $parameter->getName(), $class)
            );
        }
    }

    /** A bare name that is not imported, not declared and not allowed cannot be checked. */
    private function checkImport(int $index): void
    {
        $token = $this->tokens[$index];
        $name = strtolower($token->text);
        if (
            !$token->is(T_STRING)
            || in_array($name, ['self', 'parent'], true)
            || isset($this->imports[$name])
            || isset($this->declared[$name])
            || array_key_exists($name, $this->bareNames)
        ) {
            return;
        }
        $this->error($index, sprintf(
            'class %s is not imported or fully qualified — the fence cannot be checked. '
            . 'Add a use statement or the fully qualified name, or add the bare name to '
            . '$allowedUnqualifiedClasses in bin/check-docs-symbols.php',
            $token->text
        ));
    }

    /** A comment with "..." inside the call means that the docs leave arguments out. */
    private function hasElidingComment(int $open): bool
    {
        if ($this->text($open) !== '(') {
            return false;
        }
        $last = $this->positions[$this->closing($open)] ?? count($this->allTokens) - 1;
        for ($position = $this->positions[$open]; $position <= $last; $position++) {
            $part = $this->allTokens[$position];
            if (
                $part->is([T_COMMENT, T_DOC_COMMENT])
                && (str_contains($part->text, '...') || str_contains($part->text, '…'))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Split the list in parentheses that opens at $open.
     *
     * @return list<array{int, int}> start and end (exclusive) of each item
     */
    private function arguments(int $open): array
    {
        $arguments = [];
        $depth = 0;
        $start = $open + 1;
        for ($cursor = $open; isset($this->tokens[$cursor]); $cursor++) {
            $token = $this->tokens[$cursor];
            $depth += $this->depthChange($token);
            if ($depth === 0 || ($depth === 1 && $token->text === ',')) {
                if ($cursor > $start) {
                    $arguments[] = [$start, $cursor];
                }
                if ($depth === 0) {
                    break;
                }
                $start = $cursor + 1;
            }
        }

        return $arguments;
    }

    private function closing(int $open): int
    {
        $depth = 0;
        for ($cursor = $open; isset($this->tokens[$cursor]); $cursor++) {
            $depth += $this->depthChange($this->tokens[$cursor]);
            if ($depth === 0) {
                return $cursor;
            }
        }

        return count($this->tokens);
    }

    private function depthChange(PhpToken $token): int
    {
        // Text inside an interpolated string, for example the ")" in "$x)".
        if ($token->is(T_ENCAPSED_AND_WHITESPACE)) {
            return 0;
        }

        if (in_array($token->text, ['(', '[', '{', '${', '#['], true) || $token->is(T_CURLY_OPEN)) {
            return 1;
        }

        return in_array($token->text, [')', ']', '}'], true) ? -1 : 0;
    }

    /** @return ?class-string the project class that the name at $index means */
    private function resolve(int $index): ?string
    {
        $token = $this->tokens[$index] ?? null;
        if ($token === null || !$token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
            return null;
        }
        $name = $token->text;
        if ($token->is(T_NAME_FULLY_QUALIFIED)) {
            $class = ltrim($name, '\\');
        } else {
            $parts = explode('\\', $name, 2);
            $first = $parts[0];
            $rest = $parts[1] ?? null;
            $import = $this->imports[strtolower($first)] ?? null;
            if ($import !== null) {
                $class = $rest === null ? $import : $import . '\\' . $rest;
            } elseif ($rest !== null) {
                $class = $this->sourceNamespace . '\\' . $name;
            } elseif (isset($this->declared[strtolower($name)])) {
                return null;
            } else {
                $class = $this->foreignNamespace ? '' : $this->bareNames[strtolower($name)] ?? '';
            }
        }

        return in_array($class, $this->projectTypes, true) ? $class : null;
    }

    private function is(int $index, int $kind): bool
    {
        return isset($this->tokens[$index]) && $this->tokens[$index]->is($kind);
    }

    private function text(int $index): string
    {
        return isset($this->tokens[$index]) ? $this->tokens[$index]->text : '';
    }

    private function error(int $index, string $message): void
    {
        $this->errors[] = sprintf('%s:%d: %s', $this->path, $this->tokens[$index]->line + $this->lineOffset, $message);
    }
}
