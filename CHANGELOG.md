# Changelog

All notable changes to `template-renderer` will be documented in this file.

## 2.2.2 - 2026-12-15

### Security

- Twig sandbox: a Closure given in the replacements could be called by the template, with the arguments it chose,
  through the `sort`, `filter`, `map`, `reduce`, `find` and `invoke` filters, the `has some` and `has every` operators (not checked
  by the policy, so always available) and the replacements of `__`, `trans` and `trans_choice`. The filters and operators
  now only accept an arrow function written in the template: `render()` throws a `Twig\Sandbox\SecurityError`,
  `validate()` reports it.
- Twig sandbox: an arrow function given as replacement to `__`, `trans` or `trans_choice` was called by the translator (Laravel 11.6+),
  which turned its result into a string outside of the sandbox (e.g. the JSON of a model whose `__toString` is not allowed).
  These functions now refuse a function as replacement, and `trans_choice` a function as number (the translator uses it as
  `count` replacement), in a sandboxed renderer (`SecurityError`, reported by `validate()` when written as a literal).
- Twig sandbox: `__`, `trans` and `trans_choice` reject a non-empty locale that is not a string, or that holds `/`, `\`, `..` or a NUL byte: before Laravel 13.44,
  the translation loader builds a file path with it (e.g. `__('index', {}, '../../public')` ran `public/index.php`).
- Twig sandbox: `trans()` without a key returns `null` instead of the translator.
- The Twig parser no longer keeps the state of a failed parse (syntax error, sandbox), which grew with every rejected
  template: the driver gives the environments a new parser. Like any template, a rejected one is still kept by the
  loader for the life of the process.
- `twig/twig` requirement raised to `^3.31.1`, which fixes sandbox bypasses (e.g. `__toString()` through spread arguments).

### Changed

- The shipped sandbox configuration allows the `sort`, `filter`, `map`, `reduce` and `find` filters, which now only
  accept an arrow function written in the template.

## 2.1.1 - 2026-11-09

### Security

- The `Template` validation rule only reports an `InvalidTemplateException`: any other exception thrown by a driver is a failure
  and is no longer turned into a validation error, which exposed internal error messages to the author of the template.

### Changed

- `TwigDriver::validate()` throws `Comhon\TemplateRenderer\Exceptions\InvalidTemplateException`, with the Twig error as previous.
  Its message is meant for the author of the template, without its internal name (`Filter "sort" is not allowed`), and `getTemplateLine()` gives the line.

## 2.1.0 - 2026-11-07

### Added

- Twig sandbox: the `sandbox` block of a Twig renderer configuration renders templates written by untrusted authors in the Twig sandbox.
  Disabled by default, see the "Security" section of the README.
- `TwigDriver::isSandboxed()`.

### Changed

- `twig/twig` requirement raised to `^3.29` (the sandbox is built on `Twig\Sandbox\Sandbox`).
