<?php

declare(strict_types=1);

namespace Marko\Vite\View;

use Marko\View\Attributes\TemplateFunctions;
use Marko\View\Exceptions\ViewProviderException;
use Marko\View\TemplateFunction;
use Marko\View\TemplateFunctionProviderInterface;
use Marko\Vite\Vite;

/**
 * Adds the Vite helpers to every template:
 *
 *     vite(entries...)         the script and link tags of the entries, printed unescaped
 *     vite_asset(path)         the URL of one built file, escaped by the engine
 *     vite_preload(path, as)   the preload tag of one built file, printed unescaped
 *
 * Latte: {vite('resources/js/app.js')}, <img src="{vite_asset('resources/img/logo.svg')}">
 * Twig:  {{ vite('resources/js/app.js') }}, <img src="{{ vite_asset('resources/img/logo.svg') }}">
 */
#[TemplateFunctions]
readonly class ViteFunctionProvider implements TemplateFunctionProviderInterface
{
    public function __construct(
        private Vite $vite,
    ) {}

    /**
     * @throws ViewProviderException
     */
    public function functions(): array
    {
        return [
            new TemplateFunction('vite', $this->vite->tags(...), isSafeHtml: true),
            new TemplateFunction('vite_asset', $this->vite->asset(...)),
            new TemplateFunction('vite_preload', $this->vite->preload(...), isSafeHtml: true),
        ];
    }
}
