<?php

namespace Comhon\TemplateRenderer\Locale;

use Illuminate\Contracts\Foundation\Application;

class LaravelLocaleHandler implements LocaleHandler
{
    public function __construct(private Application $app) {}

    public function getLocale(): ?string
    {
        return $this->app->getLocale();
    }

    public function setLocale(?string $locale): void
    {
        // null restores an undefined app.locale as is (Laravel stores it, its contract types a string)
        // @phpstan-ignore argument.type
        $this->app->setLocale($locale);
    }
}
