<?php

namespace Comhon\TemplateRenderer\Tests\Unit;

use Carbon\Carbon;
use Comhon\TemplateRenderer\Dates\PlainDateTime;
use Comhon\TemplateRenderer\Drivers\TwigDriver;
use Comhon\TemplateRenderer\Exceptions\InvalidTemplateException;
use Comhon\TemplateRenderer\Facades\Template;
use Comhon\TemplateRenderer\RenderContext;
use Comhon\TemplateRenderer\Renderer;
use Comhon\TemplateRenderer\RenderOptions;
use Comhon\TemplateRenderer\Rules\Template as RulesTemplate;
use Comhon\TemplateRenderer\Tests\Support\AllowAllPolicy;
use Comhon\TemplateRenderer\Tests\TestCase;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Twig\Environment;
use Twig\Error\RuntimeError;
use Twig\Error\SyntaxError;
use Twig\Extension\CoreExtension;
use Twig\Extra\Intl\IntlExtension;
use Twig\Loader\ArrayLoader;
use Twig\Markup;
use Twig\Parser;
use Twig\Sandbox\Sandbox;
use Twig\Sandbox\SecurityError;
use Twig\Sandbox\SecurityNotAllowedFilterError;
use Twig\Sandbox\SecurityNotAllowedFunctionError;
use Twig\Sandbox\SecurityNotAllowedMethodError;
use Twig\Sandbox\SecurityNotAllowedPropertyError;
use Twig\Sandbox\SecurityNotAllowedTagError;
use Twig\Sandbox\SecurityNotAllowedTestError;
use Twig\Sandbox\SecurityPolicy;
use Twig\TwigFunction;

class TwigSandboxTest extends TestCase
{
    private const LISTS = [
        'allowed_tags' => ['if', 'for', 'set'],
        'allowed_filters' => ['escape', 'e', 'upper', 'date'],
        'allowed_functions' => ['date'],
    ];

    private function config(array $sandbox = []): array
    {
        return ['driver' => 'twig', 'sandbox' => ['enabled' => true, ...self::LISTS, ...$sandbox]];
    }

    private function driver(array $sandbox = []): TwigDriver
    {
        return new TwigDriver($this->config($sandbox));
    }

    private function render(TwigDriver $driver, string $template, array $replacements = []): string
    {
        return $driver->render($template, $replacements, new RenderContext);
    }

    private function user(): object
    {
        return new class
        {
            public string $name = 'doe';

            public function greet(): string
            {
                return 'hello';
            }

            public function __toString(): string
            {
                return 'user';
            }
        };
    }

    public function test_sandbox_is_disabled_by_default()
    {
        $template = '{{ user.name|upper }} {{ user.greet() }} {{ user }}';
        foreach ([[], ['sandbox' => []], ['sandbox' => ['enabled' => false, ...self::LISTS]]] as $config) {
            $driver = new TwigDriver(['driver' => 'twig', ...$config]);
            $this->assertFalse($driver->isSandboxed());
            $this->assertEquals('DOE hello user', $this->render($driver, $template, ['user' => $this->user()]));
        }

        // the configuration shipped with the package has the sandbox disabled
        $this->assertFalse(config('template-renderer.renderers.twig.sandbox.enabled'));
        $this->assertFalse(Template::isSandboxed());
        $this->assertEquals('DOE hello user', Template::render($template, ['user' => $this->user()]));
    }

    public function test_sandbox_allows_what_is_listed()
    {
        $driver = $this->driver(['allowed_functions' => ['range']]);
        $this->assertTrue($driver->isSandboxed());

        // the ".." operator calls the range function
        $template = "{% set greeting = 'hi' %}{% if name %}{{ greeting }} {{ name|upper }}{% endif %}{% for i in 1..2 %} {{ i }}{% endfor %}";
        $this->assertEquals('hi DOE 1 2', $this->render($driver, $template, ['name' => 'doe']));
    }

    /**
     * Templates rejected with the lists of this test, with the expected error and message (the item is used on line 2).
     */
    private function rejectedCases(): array
    {
        return [
            ["line 1\n{% apply upper %}x{% endapply %}", SecurityNotAllowedTagError::class, 'Tag "apply" is not allowed'],
            ["line 1\n{{ name|lower }}", SecurityNotAllowedFilterError::class, 'Filter "lower" is not allowed'],
            ["line 1\n{{ max(1, 2) }}", SecurityNotAllowedFunctionError::class, 'Function "max" is not allowed'],
            ["line 1\n{% for i in 1..2 %}{% endfor %}", SecurityNotAllowedFunctionError::class, 'Function "range" is not allowed'],
            ["line 1\n{{ 8 is constant('PHP_INT_SIZE') }}", SecurityNotAllowedTestError::class, 'Test "constant" is not allowed'],
        ];
    }

    public function test_sandbox_rejects_what_is_not_listed()
    {
        $driver = $this->driver();
        foreach ($this->rejectedCases() as [$template, $class, $message]) {
            try {
                $this->render($driver, $template, ['name' => 'doe']);
                $this->fail("$class expected for: $template");
            } catch (SecurityError $e) {
                $this->assertInstanceOf($class, $e);
                $this->assertStringContainsString($message, $e->getMessage());
                $this->assertEquals(2, $e->getTemplateLine());
            }
        }
    }

    public function test_sandbox_missing_lists_are_empty()
    {
        $driver = new TwigDriver(['sandbox' => ['enabled' => true]]);
        $this->assertTrue($driver->isSandboxed());
        $this->assertEquals('text', $this->render($driver, 'text'));

        try {
            $this->render($driver, '{% if name %}x{% endif %}', ['name' => 'doe']);
            $this->fail('tag should be rejected');
        } catch (SecurityNotAllowedTagError $e) {
            $this->assertStringContainsString('Tag "if" is not allowed', $e->getMessage());
        }

        // auto escaping applies the escape filter to every printed expression
        try {
            $this->render($driver, '{{ name }}', ['name' => 'doe']);
            $this->fail('escape filter should be rejected');
        } catch (SecurityNotAllowedFilterError $e) {
            $this->assertStringContainsString('Filter "escape" is not allowed', $e->getMessage());
        }
    }

    /**
     * A Closure of the context (in an array, not checked by the sandbox) would run with the arguments chosen by the template.
     */
    private function closureContext(): array
    {
        return ['items' => ['a', 'b'], 'helpers' => ['f' => fn ($v) => "called with $v"]];
    }

    public function test_sandbox_only_accepts_arrow_functions_written_in_the_template()
    {
        $driver = $this->driver(['allowed_tags' => ['set', 'apply'], 'allowed_filters' => ['escape', 'sort', 'filter', 'map', 'reduce', 'find', 'invoke', 'join', 'upper', 'first']]);
        $context = $this->closureContext();

        $this->assertEquals(
            'b,a|A,B|b|ab|a|Y|N',
            $this->render($driver, "{{ items|sort((a, b) => b <=> a)|join(',') }}|{{ items|map(v => v|upper)|join(',') }}|{{ items|filter(v => v == 'b')|join(',') }}|"
                ."{{ items|reduce((c, v) => c ~ v, '') }}|{{ items|find(v => v == 'a') }}|{{ (items has some v => v == 'a') ? 'Y' : 'N' }}|{{ (items has every v => v == 'a') ? 'Y' : 'N' }}", $context)
        );
        $this->assertEquals('a,b|a,b|a,b', $this->render($driver, "{{ items|sort|join(',') }}|{{ items|sort(null)|join(',') }}|{{ items|sort(arrow: null)|join(',') }}", $context));
        $this->assertEquals('A|A', $this->render($driver, "{{ (v => v|upper)|invoke('a') }}|{{ items|map(arrow: v => v|upper)|first }}", $context));

        $rejected = [
            "{{ items|sort(helpers.f)|join(',') }}" => 'The "sort" filter only accepts an arrow function written in the template',
            "{{ items|filter(helpers.f)|join(',') }}" => 'The "filter" filter only accepts an arrow function written in the template',
            "{{ items|map(helpers.f)|join(',') }}" => 'The "map" filter only accepts an arrow function written in the template',
            "{{ items|map(arrow=helpers.f)|join(',') }}" => 'The "map" filter only accepts an arrow function written in the template',
            // Twig matches the names of arguments ignoring case and underscores
            '{{ items|map(Arrow=helpers.f)|first }}' => 'The "map" filter only accepts an arrow function written in the template',
            '{{ items|find(ARROW: helpers.f) }}' => 'The "find" filter only accepts an arrow function written in the template',
            // null is only a value for sort (no comparator)
            "{{ items|map(null)|join(',') }}" => 'The "map" filter only accepts an arrow function written in the template',
            "{{ items|filter(none)|join(',') }}" => 'The "filter" filter only accepts an arrow function written in the template',
            // Twig keeps the last of the names that match, and "_0" is the position 0
            "{{ items|map(_0: helpers.f)|join(',') }}" => 'The "map" filter only accepts an arrow function written in the template',
            "{{ items|map(v => v, _0_: helpers.f)|join(',') }}" => 'The "map" filter only accepts an arrow function written in the template',
            "{{ items|map(arrow: v => v, Arrow: helpers.f)|join(',') }}" => 'The "map" filter only accepts an arrow function written in the template',
            "{{ items|map(ar_row: helpers.f, arrow: v => v)|join(',') }}" => 'The "map" filter only accepts an arrow function written in the template',
            "{{ items|reduce(ar_row=helpers.f, initial='') }}" => 'The "reduce" filter only accepts an arrow function written in the template',
            "{{ helpers.f|invoke('x') }}" => 'The "invoke" filter only accepts an arrow function written in the template',
            '{{ items|map(v => helpers.f|invoke(v))|first }}' => 'The "invoke" filter only accepts an arrow function written in the template',
            "{{ items|reduce(helpers.f, '') }}" => 'The "reduce" filter only accepts an arrow function written in the template',
            '{{ items|find(helpers.f) }}' => 'The "find" filter only accepts an arrow function written in the template',
            "{% apply map(helpers.f)|join(',') %}x{% endapply %}" => 'The "map" filter only accepts an arrow function written in the template',
            // operators are not checked by the policy
            "{{ items has some helpers.f ? 'Y' : 'N' }}" => 'The "has some" operator only accepts an arrow function written in the template',
            "{{ items has every helpers.f ? 'Y' : 'N' }}" => 'The "has every" operator only accepts an arrow function written in the template',
            // an arrow function held by a variable could not be told from a Closure of the context
            "{% set g = v => v %}{{ items|map(g)|join(',') }}" => 'The "map" filter only accepts an arrow function written in the template',
        ];
        foreach ($rejected as $template => $message) {
            try {
                $this->render($driver, $template, $context);
                $this->fail("rejection expected for: $template");
            } catch (SecurityError $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
            try {
                $driver->validate($template);
                $this->fail("rejection expected for: $template");
            } catch (InvalidTemplateException $e) {
                $this->assertEquals($message, $e->getMessage());
            }
        }

        // without the sandbox, nothing changes
        $driver = new TwigDriver(['driver' => 'twig']);
        $this->assertEquals('called with a', $this->render($driver, '{{ items|map(helpers.f)|first }}', $context));
    }

    public function test_sandbox_translation_functions_refuse_closures_as_replacements()
    {
        Lang::addLines(['messages.hello' => 'Hello :name!', 'messages.apples' => 'one apple :name|:count apples :name'], 'en');
        $driver = $this->driver(['allowed_functions' => ['__', 'trans', 'trans_choice']]);
        $context = [...$this->closureContext(), 'params' => ['name' => 'doe'], 'user' => $this->user()];

        $this->assertEquals(
            'Hello doe! Hello doe! Hello doe! 2 apples doe Hello doe!',
            $this->render($driver, "{{ __('messages.hello', {name: 'doe'}) }} {{ __('messages.hello', params) }} {{ trans('messages.hello', params) }} "
                ."{{ trans_choice('messages.apples', 2, params) }} {{ __(key='messages.hello', replace=params) }}", $context)
        );

        // an arrow function written as a literal replacement is rejected when compiled, so by the validation too
        foreach (["__('<b>x</b>', {b: v => user})", "trans('<b>x</b>', {b: v => user})", "trans_choice('<b>x</b>', 1, {b: v => user})", "__(key='<b>x</b>', replace={b: v => user})", "__(key='<b>x</b>', Re_place={b: v => user})", "__(key='<b>x</b>', replace={}, Replace={b: v => user})", "__('<b>x</b>', _1: {b: v => user})", "__('x', v => 1)"] as $call) {
            $name = strstr($call, '(', true);
            try {
                $this->render($driver, "{{ $call }}", $context);
                $this->fail("rejection expected for: $call");
            } catch (SecurityError $e) {
                $this->assertStringContainsString("The \"$name\" function does not accept an arrow function as replacement", $e->getMessage());
            }
            try {
                $driver->validate("{{ $call }}");
                $this->fail("rejection expected for: $call");
            } catch (InvalidTemplateException $e) {
                $this->assertEquals("The \"$name\" function does not accept an arrow function as replacement", $e->getMessage());
            }
        }

        try {
            $driver->validate("{{ trans_choice('<count>x</count>', v => user) }}");
            $this->fail('arrow function as number should be rejected');
        } catch (InvalidTemplateException $e) {
            $this->assertEquals('The "trans_choice" function does not accept an arrow function as number', $e->getMessage());
        }

        // any other Closure (from the context, or not a literal replacement) is rejected when rendered
        $driver->validate("{{ __('<b>x</b>', {b: true ? v => 'z' : 1}) }}");
        try {
            $this->render($driver, "{{ __('<b>x</b>', {b: true ? v => 'z' : 1}) }}", $context);
            $this->fail('closure should be rejected');
        } catch (SecurityError $e) {
            $this->assertStringContainsString('The "__" function does not accept a closure as replacement', $e->getMessage());
        }
        $context['params'] = ['b' => $context['helpers']['f']];
        foreach (["__('<b>x</b>', {b: helpers.f})", "__('<b>x</b>', params)", "trans('<b>x</b>', params)", "trans_choice('<b>x</b>', 1, params)"] as $call) {
            $name = strstr($call, '(', true);
            $driver->validate("{{ $call }}");
            try {
                $this->render($driver, "{{ $call }}", $context);
                $this->fail("rejection expected for: $call");
            } catch (SecurityError $e) {
                $this->assertStringContainsString("The \"$name\" function does not accept a closure as replacement", $e->getMessage());
            }
        }

        try {
            $this->render($driver, "{{ trans_choice('<count>x</count>', helpers.f) }}", $context);
            $this->fail('closure as number should be rejected');
        } catch (SecurityError $e) {
            $this->assertStringContainsString('The "trans_choice" function does not accept a closure as number', $e->getMessage());
        }
        try {
            $driver->validate("{{ trans_choice('x', _1: v => user) }}");
            $this->fail('arrow function as number should be rejected');
        } catch (InvalidTemplateException $e) {
            $this->assertEquals('The "trans_choice" function does not accept an arrow function as number', $e->getMessage());
        }

        try {
            $this->render($driver, "{{ __('x', helpers.f) }}", $context);
            $this->fail('a closure as replacements should be rejected');
        } catch (SecurityError $e) {
            $this->assertStringContainsString('The "__" function does not accept a closure as replacement', $e->getMessage());
        }
        $dates = $this->driver(['allowed_functions' => ['__'], 'allowed_methods' => [\DateTimeInterface::class => ['__toString']]]);
        $this->assertEquals('2026-12-12 12:00:00', $this->render($dates, "{{ __(':d', {d: date}) }}", ['date' => Carbon::parse('2026-12-12 12:00:00')]));
        try {
            $this->render($driver, "{{ __('x', 'y') }}");
            $this->fail('a string is not a mapping');
        } catch (RuntimeError $e) {
            $this->assertStringContainsString('The "__" function expects a mapping as replacements', $e->getMessage());
        }

        // the arguments are forwarded unchanged, as without the sandbox
        $template = "{{ trans_choice('messages.apples', n) }}|{{ __() is null ? 'null' }}|{{ trans() is null ? 'null' }}|{{ __(n, n) }}|{{ __(n, n, l) is null ? 'null' }}";
        $sandboxed = $this->render($driver, $template, ['n' => null, 'l' => '../x']);
        $this->assertEquals(' apples :name|null|null||null', $sandboxed);
        $this->assertEquals(
            str_replace('|null|null', '|null|', $sandboxed), // without the sandbox, trans() returns the translator
            $this->render(new TwigDriver(['driver' => 'twig']), $template, ['n' => null, 'l' => '../x'])
        );
        $this->assertEquals('2 apples :name', $this->render($driver, "{{ trans_choice('messages.apples', n) }}", ['n' => '2']));

        // the locale is a path segment for the translation loader: a literal is rejected by the validation too
        foreach (["__('x', locale='../x')", "trans_choice('x', 1, locale: '../')", "trans('x', {}, ['en'])", "__('x', {}, _2: '../x')"] as $call) {
            try {
                $driver->validate("{{ $call }}");
                $this->fail("rejection expected for: $call");
            } catch (InvalidTemplateException $e) {
                $this->assertStringEndsWith('function was given an invalid locale', $e->getMessage());
            }
        }
        $this->assertEquals('Hello doe!', $this->render($driver, "{{ __('messages.hello', {name: 'doe'}, 'en') }}"));
        // a falsy locale is the current one, as without the sandbox
        $this->assertEquals(
            'Hello doe! Hello doe! Hello doe! Hello doe!',
            $this->render($driver, "{{ __('messages.hello', {name: 'doe'}, false) }} {{ trans('messages.hello', {name: 'doe'}, l) }} {{ __('messages.hello', {name: 'doe'}, []) }} {{ __('messages.hello', {name: 'doe'}, e) }}", ['l' => '', 'e' => []])
        );
        foreach (["__('index', {}, '../../public')", "trans('index', {}, '..\\\\public')", "trans_choice('index', 1, {}, 'a/b')", "__('index', {}, ['en'])"] as $call) {
            try {
                $this->render($driver, "{{ $call }}");
                $this->fail("rejection expected for: $call");
            } catch (SecurityError $e) {
                $this->assertStringContainsString('function was given an invalid locale', $e->getMessage());
            }
        }

        // an object given as replacement is still checked by the sandbox
        $this->expectException(SecurityNotAllowedMethodError::class);
        $this->render($driver, "{{ __('x :a', {a: user}) }}", $context);
    }

    public function test_translation_functions_without_sandbox_accept_closures()
    {
        if (version_compare(Application::VERSION, '11.6.0', '<')) {
            $this->markTestSkipped('The translator calls a closure given as replacement since Laravel 11.6');
        }
        $driver = new TwigDriver(['driver' => 'twig', 'autoescape' => false]);
        $this->assertEquals('<i>x</i> called with y', $this->render($driver, "{{ __('<b>x</b>', {b: v => '<i>' ~ v ~ '</i>'}) }} {{ __('<b>y</b>', {b: helpers.f}) }}", $this->closureContext()));
    }

    public function test_sandbox_does_not_reuse_templates_compiled_without_the_closure_checks()
    {
        $cache = sys_get_temp_dir().'/template-renderer-'.bin2hex(random_bytes(8));
        try {
            $template = '{{ items|map(helpers.f)|first }}';
            $sandbox = ['enabled' => true, 'allowed_filters' => ['escape', 'map', 'first']];

            // the sandboxed environment of the previous version of this package, without SandboxHardeningExtension
            $twig = new Environment(new ArrayLoader([hash('xxh128', $template) => $template]), ['cache' => $cache]);
            $twig->addExtension(new IntlExtension);
            foreach (['__', 'trans', 'trans_choice'] as $function) {
                $twig->addFunction(new TwigFunction($function, $function));
            }
            $policy = new SecurityPolicy(allowedFilters: $sandbox['allowed_filters']);
            $policy->setStrict(true);
            $this->assertEquals('called with a', (new Sandbox($twig, $policy))->render(hash('xxh128', $template), $this->closureContext()));

            $this->expectException(SecurityError::class);
            $this->render(new TwigDriver(['cache' => $cache, 'sandbox' => $sandbox]), $template, $this->closureContext());
        } finally {
            (new Filesystem)->deleteDirectory($cache);
        }
    }

    public function test_sandbox_reports_a_filter_or_function_not_allowed_before_its_arguments()
    {
        $driver = $this->driver();
        foreach ([
            '{{ items|map(helpers.f)|first }}' => 'Filter "map" is not allowed',
            "{{ helpers.f|invoke('x') }}" => 'Filter "invoke" is not allowed',
            "{{ __('<b>x</b>', {b: v => 'y'}) }}" => 'Function "__" is not allowed',
        ] as $template => $message) {
            try {
                $driver->validate($template);
                $this->fail("rejection expected for: $template");
            } catch (InvalidTemplateException $e) {
                $this->assertEquals($message, $e->getMessage());
            }
        }
    }

    public function test_rejected_templates_are_not_kept_by_the_parser()
    {
        $driver = $this->driver(['allowed_tags' => ['if', 'use'], 'allowed_filters' => ['escape', 'map', 'first']]);
        $stack = function (string $environment) use ($driver) {
            $twig = (new \ReflectionProperty(TwigDriver::class, $environment))->getValue($driver);
            $parser = $twig === null ? null : (new \ReflectionProperty(Environment::class, 'parser'))->getValue($twig);

            return $parser === null ? [] : (new \ReflectionProperty(Parser::class, 'stack'))->getValue($parser);
        };

        // errors raised by the parser (not by the lexer, which runs before)
        $rejections = [
            fn (int $i) => $driver->validate("{{ items|map(helpers.f$i)|first }}"),
            fn (int $i) => $this->render($driver, "{{ items|map(helpers.g$i)|first }}", $this->closureContext()),
            fn (int $i) => $driver->validate("{% if v$i %}"),
            fn () => $this->render($driver, '{% if broken %}'),
            // the validation environment loads the used template, rendered above, and fails to parse it
            fn () => $driver->validate("{% use '".hash('xxh128', '{% if broken %}')."' %}"),
        ];
        foreach ($rejections as $index => $rejection) {
            try {
                $rejection($index);
                $this->fail("rejection $index expected");
            } catch (InvalidTemplateException|SecurityError|SyntaxError) {
            }
            $this->assertSame([], $stack('twig'), "rejection $index");
            $this->assertSame([], $stack('validationEnvironment'), "rejection $index");
        }
    }

    public function test_sandbox_tests()
    {
        // safe built-in tests are always allowed
        $driver = $this->driver();
        $this->assertEquals('set', $this->render($driver, "{{ name is empty ? 'empty' : 'set' }}", ['name' => 'doe']));
        $this->assertEquals('ko', $this->render($driver, "{{ other is defined ? 'ok' : 'ko' }}"));

        // the constant test must be listed
        $driver = $this->driver(['allowed_tests' => ['constant']]);
        $this->assertEquals('ok', $this->render($driver, "{{ 8 is constant('PHP_INT_SIZE') ? 'ok' : 'ko' }}"));
    }

    public function test_sandbox_checks_object_methods_and_properties()
    {
        $user = $this->user();
        $driver = $this->driver();

        try {
            $this->render($driver, "line 1\n{{ user.greet() }}", ['user' => $user]);
            $this->fail('method should be rejected');
        } catch (SecurityNotAllowedMethodError $e) {
            $this->assertStringContainsString('Calling "greet" method on a', $e->getMessage());
            $this->assertEquals(2, $e->getTemplateLine());
        }
        try {
            $this->render($driver, "line 1\n{{ user.name }}", ['user' => $user]);
            $this->fail('property should be rejected');
        } catch (SecurityNotAllowedPropertyError $e) {
            $this->assertStringContainsString('Calling "name" property on a', $e->getMessage());
            $this->assertEquals(2, $e->getTemplateLine());
        }

        // arrays are not checked
        $this->assertEquals('doe', $this->render($driver, '{{ user.name }}', ['user' => ['name' => 'doe']]));

        $driver = $this->driver([
            'allowed_methods' => [$user::class => ['greet']],
            'allowed_properties' => [$user::class => ['name']],
        ]);
        $this->assertEquals('hello doe', $this->render($driver, '{{ user.greet() }} {{ user.name }}', ['user' => $user]));
    }

    public function test_sandbox_allows_methods_by_interface()
    {
        $context = new RenderContext(new RenderOptions(timezone: 'Europe/Paris'));
        $replacements = [
            'carbon' => Carbon::parse('2026-12-12T12:00:00Z'),
            'meeting' => new PlainDateTime('2026-12-12 14:00', $context),
        ];

        // a date given to a filter needs nothing, unless it is Stringable (Carbon): its __toString must then be allowed
        $this->assertEquals('14:00', $this->driver()->render("{{ meeting|date('H:i') }}", $replacements, $context));
        try {
            $this->driver()->render("{{ carbon|date('H:i') }}", $replacements, $context);
            $this->fail('__toString should be rejected');
        } catch (SecurityNotAllowedMethodError $e) {
            $this->assertStringContainsString('Calling "__tostring" method on a "Carbon\\Carbon" object', $e->getMessage());
        }

        // an interface entry covers every implementation
        $driver = $this->driver(['allowed_methods' => [\DateTimeInterface::class => ['__toString', 'format', 'getTimestamp']]]);
        $template = "{{ carbon|date('H:i') }} {{ carbon.format('H:i') }} {{ meeting.format('H:i') }} {{ meeting.timestamp > carbon.getTimestamp() ? 'after' : 'before' }}";
        $this->assertEquals('13:00 12:00 14:00 after', $driver->render($template, $replacements, $context));

        // "timestamp" is a magic property of Carbon (__get), not the getTimestamp() method
        try {
            $driver->render('{{ carbon.timestamp }}', $replacements, $context);
            $this->fail('magic property should be rejected');
        } catch (SecurityNotAllowedPropertyError $e) {
            $this->assertStringContainsString('Calling "timestamp" property on a "Carbon\\Carbon" object', $e->getMessage());
        }

        $this->expectException(SecurityNotAllowedMethodError::class);
        $driver->render('{{ carbon.addDay() }}', $replacements, $context);
    }

    public function test_sandbox_checks_to_string()
    {
        $user = $this->user();
        try {
            $this->render($this->driver(), '{{ user }}', ['user' => $user]);
            $this->fail('__toString should be rejected');
        } catch (SecurityNotAllowedMethodError $e) {
            $this->assertStringContainsString('Calling "__tostring" method on a', $e->getMessage());
        }

        $driver = $this->driver(['allowed_methods' => [$user::class => ['__toString']]]);
        $this->assertEquals('user', $this->render($driver, '{{ user }}', ['user' => $user]));

        // Twig markup is always printable
        $this->assertEquals('<b>safe</b>', $this->render($this->driver(), '{{ html }}', ['html' => new Markup('<b>safe</b>', 'UTF-8')]));
    }

    public function test_sandbox_validate()
    {
        $driver = $this->driver();
        $driver->validate("{% set greeting = 'hi' %}{% if name %}{{ greeting }} {{ name|upper }}{% endif %}");
        // always allowed tests
        $driver->validate("{{ name is empty ? 'empty' : 'set' }}");
        // methods and properties depend on the objects given at render time: they are not validated
        $driver->validate('{{ user.greet() }} {{ user }}');

        foreach ($this->rejectedCases() as [$template, $class, $message]) {
            try {
                $driver->validate($template);
                $this->fail("$class expected for: $template");
            } catch (InvalidTemplateException $e) {
                $this->assertInstanceOf($class, $e->getPrevious());
                $this->assertStringContainsString($message, $e->getMessage());
                $this->assertStringNotContainsString(' in "', $e->getMessage());
                $this->assertEquals(2, $e->getTemplateLine());
            }
        }
        // the policy decides: with the test allowed, the same template is valid
        $this->driver(['allowed_tests' => ['constant']])->validate("{{ 8 is constant('PHP_INT_SIZE') }}");

        // the template validated is rendered afterwards
        $this->assertEquals('DOE', $this->render($driver, '{{ name|upper }}', ['name' => 'doe']));

        // without the sandbox, the validation is only syntactic
        (new TwigDriver([]))->validate('{{ name|lower }}');
    }

    public function test_validation_rule_with_sandbox()
    {
        config([
            'template-renderer.default_renderer' => 'sandboxed',
            'template-renderer.renderers.sandboxed' => $this->config(),
        ]);

        $validated = Validator::validate(['my_template' => '{{ name|upper }}'], ['my_template' => new RulesTemplate]);
        $this->assertEquals('{{ name|upper }}', $validated['my_template']);

        try {
            Validator::validate(['my_template' => "text\n{{ name|lower }}"], ['my_template' => new RulesTemplate]);
            $this->fail('validation should fail');
        } catch (ValidationException $e) {
            $this->assertEquals('Filter "lower" is not allowed', $e->errors()['my_template'][0]);
        }
    }

    public function test_sandbox_custom_policy()
    {
        // the lists are ignored, the policy decides
        $driver = $this->driver(['policy' => AllowAllPolicy::class, 'allowed_filters' => []]);
        $this->assertTrue($driver->isSandboxed());
        $this->assertEquals('DOE hello user', $this->render($driver, '{{ user.name|upper }} {{ user.greet() }} {{ user }}', ['user' => $this->user()]));

        foreach ([\stdClass::class, 'Unknown\Policy', 42] as $policy) {
            try {
                $this->driver(['policy' => $policy]);
                $this->fail('policy should be rejected');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('must be a class implementing Twig\Sandbox\SecurityPolicyInterface', $e->getMessage());
            }
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must be instantiable without arguments');
        $this->driver(['policy' => PolicyWithDependency::class]);
    }

    public function test_sandbox_config_must_be_an_array()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Twig 'sandbox' config must be an array, bool given");
        new TwigDriver(['sandbox' => true]);
    }

    public function test_sandboxed_and_free_renderers_sharing_the_driver()
    {
        config(['template-renderer.renderers.sandboxed' => $this->config()]);
        $template = '{{ user.greet() }}';

        $this->assertFalse(Template::isSandboxed());
        $this->assertTrue(Template::using('sandboxed')->isSandboxed());
        $this->assertEquals('hello', Template::render($template, ['user' => $this->user()]));

        $this->expectException(SecurityNotAllowedMethodError::class);
        Template::using('sandboxed')->render($template, ['user' => $this->user()]);
    }

    public function test_renderer_restores_state_after_security_error()
    {
        config([
            'template-renderer.default_renderer' => 'sandboxed',
            'template-renderer.renderers.sandboxed' => $this->config(),
        ]);
        $intlLocale = \Locale::getDefault();

        try {
            Template::render('{{ user.greet() }}', ['user' => $this->user()], new RenderOptions('fr', 'Asia/Tokyo'));
            $this->fail('render should throw');
        } catch (SecurityError $e) {
        }
        $this->assertEquals('en', app()->getLocale());
        $this->assertEquals($intlLocale, \Locale::getDefault());

        $twig = (new \ReflectionProperty(TwigDriver::class, 'twig'))->getValue(Template::getDriver());
        $this->assertEquals(date_default_timezone_get(), $twig->getExtension(CoreExtension::class)->getTimezone()->getName());
        $this->assertNull($twig->getGlobals()['default_timezone']);
        $this->assertNull($twig->getGlobals()['default_locale']);
    }

    public function test_shipped_sandbox_configuration_rejects_dangerous_constructs()
    {
        $config = config('template-renderer.renderers.twig');
        $config['sandbox']['enabled'] = true;
        $driver = new TwigDriver($config);
        $user = $this->user();
        $magic = new class
        {
            public function __call($method, $arguments)
            {
                return 'called';
            }

            public function __get($name)
            {
                return 'got';
            }
        };

        $templates = [
            // other templates and PHP runtime
            "{% include 'x' %}", "{% extends 'x' %}", "{% embed 'x' %}{% endembed %}", "{% use 'x' %}", '{% import _self as m %}',
            "{{ include('x') }}", "{{ source('x') }}", "{{ block('x') }}", "{{ constant('PHP_VERSION') }}", "{{ attribute(user, 'greet') }}",
            "{{ enum('".addslashes(Suit::class)."') }}", "{{ 8 is constant('PHP_INT_SIZE') }}", '{% for i in 1..10 %}{% endfor %}', '{{ range(1, 10) }}',
            // callables, dumps, unescaped output
            '{{ (v => v)|invoke(1) }}', '{{ list|column(0) }}', '{{ user|json_encode }}', '{{ name|raw }}', '{{ name|spaceless }}', '{{ list|shuffle }}',
            '{% autoescape false %}{{ name }}{% endautoescape %}', '{% flush %}', '{% guard filter upper %}{% endguard %}',
            "{% deprecated 'x' %}", "{% sandbox %}{% include 'x' %}{% endsandbox %}",
            // objects
            '{{ user.greet() }}', '{{ user.name }}', '{{ user }}', '{{ user ~ "" }}',
            "{{ magic.__call('x', []) }}", '{{ magic.anything() }}', '{{ magic.anything }}',
        ];
        foreach ($templates as $template) {
            try {
                $driver->render($template, ['user' => $user, 'magic' => $magic, 'name' => 'doe', 'list' => [1]], new RenderContext);
                $this->fail("should be rejected: $template");
            } catch (SecurityError $e) {
                $this->assertStringContainsString('is not allowed', $e->getMessage(), $template);
            }
        }

        // higher-order filters only accept arrow functions written in the template
        $context = ['list' => [1, 2], 'helpers' => ['f' => fn ($v) => $v]];
        $this->assertEquals('4,2|3|2', $driver->render(
            "{{ list|sort((a, b) => b <=> a)|map(v => v * 2)|filter(v => v > 1)|join(',') }}|{{ list|reduce((c, v) => c + v, 0) }}|{{ list|find(v => v == 2) }}",
            $context,
            new RenderContext
        ));
        $this->expectException(SecurityError::class);
        $driver->render('{{ list|map(helpers.f)|first }}', $context, new RenderContext);
    }

    public function test_shipped_sandbox_configuration_renders_an_email()
    {
        Lang::addLines(['messages.hello' => 'Hello :name!'], 'en');

        $config = config('template-renderer.renderers.twig');
        $config['sandbox']['enabled'] = true;
        $renderer = new Renderer(new TwigDriver($config));

        $template = <<<'TWIG'
            {{ __('messages.hello', {name: user.name|capitalize}) }}
            {% for line in lines %}- {{ line.label|upper }}: {{ line.price|format_currency('EUR') }}
            {% endfor %}{% if lines|length > 1 %}Several{% endif %} items: {{ lines|length }}{% with {total: 5.5} %} {{ total|round }}{% endwith %} ({{ lines|keys|join(',') }})
            Ordered on {{ ordered_at|format_datetime('long', 'short') }} ({{ ordered_at|date('H:i') }}), created {{ created_at|date('d/m/Y H:i') }}
            TWIG;
        $rendered = $renderer->render($template, fn (RenderContext $context) => [
            'user' => ['name' => 'doe'],
            'lines' => [['label' => 'coffee', 'price' => 2.5], ['label' => 'tea', 'price' => 3]],
            'ordered_at' => $context->dateTime('2026-12-12 14:00'),
            'created_at' => Carbon::parse('2026-12-12T12:00:00Z'),
        ], new RenderOptions('en', 'Europe/Paris'));

        $expected = <<<'TXT'
            Hello Doe!
            - COFFEE: €2.50
            - TEA: €3.00
            Several items: 2 6 (0,1)
            Ordered on December 12, 2026 at 2:00 PM (14:00), created 12/12/2026 13:00
            TXT;
        // Twig normalizes line endings to \n, the heredocs above depend on the checkout (CRLF on Windows)
        $normalize = fn (string $text) => str_replace(["\r\n", "\u{00A0}", "\u{202F}"], ["\n", ' ', ' '], $text);
        $this->assertEquals($normalize($expected), $normalize($rendered));
    }
}

enum Suit
{
    case Hearts;
}

class PolicyWithDependency extends AllowAllPolicy
{
    public function __construct(public \stdClass $dependency) {}
}
