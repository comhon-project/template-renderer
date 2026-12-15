<?php

namespace Comhon\TemplateRenderer\Drivers\Twig;

use Twig\Environment;
use Twig\Node\Expression\ArrayExpression;
use Twig\Node\Expression\ArrowFunctionExpression;
use Twig\Node\Expression\Binary\HasEveryBinary;
use Twig\Node\Expression\Binary\HasSomeBinary;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\FilterExpression;
use Twig\Node\Expression\FunctionExpression;
use Twig\Node\Node;
use Twig\NodeVisitor\NodeVisitorInterface;
use Twig\Sandbox\SecurityError;
use Twig\Sandbox\SecurityPolicyInterface;

/**
 * Twig accepts any \Closure as arrow function, even one from the context: only accept those written in the template.
 * Also rejects literal arrow functions and invalid locales given to the translation functions.
 *
 * @internal
 */
final class SandboxClosureVisitor implements NodeVisitorInterface
{
    /**
     * Filters taking an arrow function: name => position of the argument (named "arrow").
     */
    private const ARROW_FILTERS = ['sort' => 0, 'filter' => 0, 'map' => 0, 'reduce' => 0, 'find' => 0];

    /**
     * Translation functions: name => positions of the arguments "replace" and "locale".
     */
    private const TRANSLATION_FUNCTIONS = ['__' => [1, 2], 'trans' => [1, 2], 'trans_choice' => [2, 3]];

    public function __construct(
        private SecurityPolicyInterface $policy,
    ) {}

    public function enterNode(Node $node, Environment $env): Node
    {
        if ($node instanceof FilterExpression) {
            $name = $node->getAttribute('name');
            // invoke calls its input
            if ($name === 'invoke' && ! $node->getNode('node') instanceof ArrowFunctionExpression) {
                $this->reject('The "invoke" filter only accepts an arrow function written in the template', $node, filter: $name);
            }
            if (isset(self::ARROW_FILTERS[$name])) {
                foreach ($this->arguments($node, self::ARROW_FILTERS[$name], 'arrow') as $arrow) {
                    // null: sort without comparator (the other filters reject it when rendering)
                    $isNull = $name === 'sort' && $arrow instanceof ConstantExpression && $arrow->getAttribute('value') === null;
                    if (! $arrow instanceof ArrowFunctionExpression && ! $isNull) {
                        $this->reject("The \"$name\" filter only accepts an arrow function written in the template", $node, filter: $name);
                    }
                }
            }
        } elseif ($node instanceof HasSomeBinary || $node instanceof HasEveryBinary) {
            // operators are not checked by the policy
            if (! $node->getNode('right') instanceof ArrowFunctionExpression) {
                $operator = $node instanceof HasSomeBinary ? 'has some' : 'has every';
                $this->reject("The \"$operator\" operator only accepts an arrow function written in the template", $node);
            }
        } elseif ($node instanceof FunctionExpression && isset(self::TRANSLATION_FUNCTIONS[$node->getAttribute('name')])) {
            $name = $node->getAttribute('name');
            [$replacePosition, $localePosition] = self::TRANSLATION_FUNCTIONS[$name];
            foreach ($this->arguments($node, $replacePosition, 'replace') as $replace) {
                if ($replace instanceof ArrowFunctionExpression) {
                    $this->reject("The \"$name\" function does not accept an arrow function as replacement", $node, function: $name);
                }
                if ($replace instanceof ArrayExpression) {
                    foreach ($replace->getKeyValuePairs() as $pair) {
                        if ($pair['value'] instanceof ArrowFunctionExpression) {
                            $this->reject("The \"$name\" function does not accept an arrow function as replacement", $node, function: $name);
                        }
                    }
                }
            }
            if ($name === 'trans_choice') {
                foreach ($this->arguments($node, 1, 'number') as $number) {
                    if ($number instanceof ArrowFunctionExpression) {
                        $this->reject('The "trans_choice" function does not accept an arrow function as number', $node, function: $name);
                    }
                }
            }
            foreach ($this->arguments($node, $localePosition, 'locale') as $locale) {
                // an empty array is falsy: the current locale, as when given in a variable
                $invalid = ($locale instanceof ArrayExpression && $locale->getKeyValuePairs() !== []) || $locale instanceof ArrowFunctionExpression
                    || ($locale instanceof ConstantExpression && SandboxHardeningExtension::isInvalidLocale($locale->getAttribute('value')));
                if ($invalid) {
                    $this->reject("The \"$name\" function was given an invalid locale", $node, function: $name);
                }
            }
        }

        return $node;
    }

    public function leaveNode(Node $node, Environment $env): Node
    {
        return $node;
    }

    public function getPriority(): int
    {
        return 0;
    }

    /**
     * The arguments given at the position or under the name. Twig matches the names ignoring case and
     * underscores, so "_0" is the position 0, and keeps the last of the names that match.
     *
     * @return Node[]
     */
    private function arguments(Node $call, int $position, string $name): array
    {
        $arguments = [];
        foreach ($call->getNode('arguments') as $key => $argument) {
            $normalized = strtolower(str_replace('_', '', (string) $key));
            if ($normalized === (string) $position || $normalized === $name) {
                $arguments[] = $argument;
            }
        }

        return $arguments;
    }

    /**
     * If the filter or function itself is not allowed by the policy, reports that instead. Never skip
     * the check: the compiled template would be reused if the policy allows it later.
     */
    private function reject(string $message, Node $node, ?string $filter = null, ?string $function = null): never
    {
        $error = null;
        if ($filter !== null || $function !== null) {
            try {
                $this->policy->checkSecurity([], $filter !== null ? [$filter] : [], $function !== null ? [$function] : []);
            } catch (SecurityError $e) {
                $error = $e;
            }
        }
        $error ??= new SecurityError($message);
        $error->setTemplateLine($node->getTemplateLine());
        $error->setSourceContext($node->getSourceContext());

        throw $error;
    }
}
