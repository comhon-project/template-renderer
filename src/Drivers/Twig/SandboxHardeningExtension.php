<?php

namespace Comhon\TemplateRenderer\Drivers\Twig;

use Illuminate\Support\Str;
use Twig\Error\RuntimeError;
use Twig\Extension\AbstractExtension;
use Twig\Sandbox\SecurityError;
use Twig\Sandbox\SecurityPolicyInterface;
use Twig\TwigFunction;

/**
 * Translation functions and closure checks of a sandboxed environment.
 * A dedicated class: its name changes the cache key of compiled templates.
 *
 * @internal
 */
final class SandboxHardeningExtension extends AbstractExtension
{
    public function __construct(
        private SecurityPolicyInterface $policy,
    ) {}

    public function getFunctions(): array
    {
        return [
            new TwigFunction('__', [self::class, 'translate']),
            new TwigFunction('trans', [self::class, 'trans']),
            new TwigFunction('trans_choice', [self::class, 'transChoice']),
        ];
    }

    public function getNodeVisitors(): array
    {
        return [new SandboxClosureVisitor($this->policy)];
    }

    public static function translate(mixed $key = null, mixed $replace = [], mixed $locale = null): mixed
    {
        if ($key === null) {
            return null;
        }
        self::checkReplacements('__', $replace);
        self::checkLocale('__', $locale);

        return __($key, $replace, $locale);
    }

    /**
     * Laravel's trans() returns the translator without a key: this one returns null.
     */
    public static function trans(mixed $key = null, mixed $replace = [], mixed $locale = null): mixed
    {
        if ($key === null) {
            return null;
        }
        self::checkReplacements('trans', $replace);
        self::checkLocale('trans', $locale);

        return trans($key, $replace, $locale);
    }

    public static function transChoice(mixed $key, mixed $number, mixed $replace = [], mixed $locale = null): string
    {
        self::checkReplacements('trans_choice', $replace);
        self::checkLocale('trans_choice', $locale);
        // used as "count" replacement
        self::checkReplacement('trans_choice', $number, 'number');

        return trans_choice($key, $number, $replace, $locale);
    }

    /**
     * The locale is a path segment, unchecked by the loader before Laravel 13.44.
     */
    private static function checkLocale(string $function, mixed $locale): void
    {
        if (self::isInvalidLocale($locale)) {
            throw new SecurityError("The \"$function\" function was given an invalid locale");
        }
    }

    /**
     * A falsy locale is the current one.
     */
    public static function isInvalidLocale(mixed $locale): bool
    {
        return $locale && (! is_string($locale) || Str::contains($locale, ['/', '\\', '..', "\0"]));
    }

    private static function checkReplacements(string $function, mixed $replace): void
    {
        if (! is_array($replace)) {
            self::checkReplacement($function, $replace, 'replacement');

            throw new RuntimeError("The \"$function\" function expects a mapping as replacements");
        }
        foreach ($replace as $value) {
            self::checkReplacement($function, $value, 'replacement');
        }
    }

    /**
     * The translator calls a Closure and casts its result outside of the sandbox.
     */
    private static function checkReplacement(string $function, mixed $value, string $argument): void
    {
        if ($value instanceof \Closure) {
            throw new SecurityError("The \"$function\" function does not accept a closure as $argument");
        }
    }
}
