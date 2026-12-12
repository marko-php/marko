<?php

declare(strict_types=1);

namespace Marko\Inertia;

use Closure;
use JsonException;
use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\Exceptions\ConfigException;
use Marko\Core\Contracts\ResettableInterface;
use Marko\Inertia\Exceptions\InertiaConfigurationException;
use Marko\Inertia\Exceptions\SsrException;
use Marko\Inertia\Ssr\SsrClient;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Session\Contracts\SessionInterface;
use Marko\Validation\Contracts\FlashedFormStateInterface;
use Marko\Vite\Vite;
use Override;
use stdClass;

class Inertia implements ResettableInterface
{
    /** @var array<string, mixed> */
    private array $shared = [];

    public function __construct(
        private readonly ConfigRepositoryInterface $config,
        private readonly Vite $vite,
        private readonly SsrClient $ssrClient,
        private readonly SessionInterface $session,
        // Bound by marko/forms; without it the errors prop stays an empty object
        private readonly ?FlashedFormStateInterface $formState = null,
    ) {}

    /**
     * Share data across all Inertia responses.
     *
     * @param array<string, mixed>|string $key
     */
    public function share(
        array|string $key,
        mixed $value = null,
    ): void {
        if (is_array($key)) {
            foreach ($key as $k => $v) {
                $this->shared[$k] = $v;
            }

            return;
        }

        $this->shared[$key] = $value;
    }

    /**
     * Clear shared props so a long-running worker does not leak them
     * into a subsequent request's Inertia response.
     */
    #[Override]
    public function reset(): void
    {
        $this->shared = [];
    }

    /**
     * Flash a message to the session for the next request.
     *
     * @param string|list<string> $value
     */
    public function flash(
        string $key,
        string|array $value,
    ): void {
        if (is_array($value)) {
            $this->session->flash()->set($key, $value);

            return;
        }

        $this->session->flash()->add($key, $value);
    }

    /**
     * Render an Inertia page response.
     *
     * Props can include closures (\Closure) for lazy evaluation.
     * Lazy props are only resolved when the prop is included in a
     * partial reload or on the initial full page load.
     *
     * @param array<string, mixed> $props
     *
     * @throws InertiaConfigurationException|JsonException|SsrException
     */
    public function render(
        Request $request,
        string $component,
        array $props = [],
        ?string $assetEntry = null,
    ): Response {
        // Remove this check in 0.18 (#963)
        if ($this->config->has('inertia.assetEntry')) {
            throw InertiaConfigurationException::renamedKey('inertia.assetEntry', 'inertia.asset_entry');
        }

        $assetEntry ??= $this->nullableScalarConfig('inertia.asset_entry');
        $props = $this->resolveProps($props, $request, $component);

        $page = [
            'component' => $component,
            'props' => $props,
            'url' => $request->server('REQUEST_URI') ?? $request->path(),
            'version' => $this->version(),
        ];

        if ($this->isInertiaRequest($request)) {
            return new Response(
                body: json_encode($page, JSON_THROW_ON_ERROR),
                headers: [
                    'Content-Type' => 'application/json',
                    'Vary' => 'X-Inertia',
                    'X-Inertia' => 'true',
                ],
            );
        }

        return $this->renderRootView($page, $assetEntry);
    }

    /**
     * Create an Inertia location redirect (for external/non-Inertia URLs).
     */
    public function location(
        string $url,
    ): Response {
        return new Response(
            body: '',
            statusCode: 409,
            headers: [
                'Vary' => 'X-Inertia',
                'X-Inertia-Location' => $url,
            ],
        );
    }

    /**
     * Check if the request is an Inertia request.
     */
    public function isInertiaRequest(
        Request $request,
    ): bool {
        return $request->header('X-Inertia') === 'true';
    }

    /**
     * Get the configured asset version.
     *
     * @throws InertiaConfigurationException
     */
    public function version(): ?string
    {
        return $this->nullableScalarConfig('inertia.version');
    }

    /**
     * The flashed validation errors (field => messages), or an empty object so
     * the prop is always `{}` in JSON when there are none.
     *
     * @return array<string, array<string>>|stdClass
     */
    private function errors(): array|stdClass
    {
        if (
            $this->formState === null
            || !$this->formState->hasErrors()
        ) {
            return new stdClass();
        }

        return $this->formState->errors()->all();
    }

    /**
     * Resolve props, handling lazy evaluation and partial reloads.
     *
     * @param array<string, mixed> $props
     * @return array<string, mixed>
     */
    private function resolveProps(
        array $props,
        Request $request,
        string $component,
    ): array {
        // Merge shared data (flash messages first, then shared data)
        $allProps = array_merge(
            [
                'errors' => $this->errors(),
                'flash' => $this->session->flash()->all(),
            ],
            $this->shared,
            $props,
        );

        // Check if this is a partial reload request
        $partialComponent = $request->header('X-Inertia-Partial-Component');
        $partialData = $request->header('X-Inertia-Partial-Data');
        $partialExcept = $request->header('X-Inertia-Partial-Except');

        $isPartial = $partialComponent !== null
            && $partialComponent === $component
            && (
                $partialData !== null
                || $partialExcept !== null
            );

        if ($isPartial) {
            $always = ['flash', 'errors'];
            $alwaysProps = array_intersect_key($allProps, array_flip($always));

            if (
                $partialExcept !== null
                && $partialExcept !== ''
            ) {
                $except = $this->parsePartialKeys($partialExcept);
                $allProps = array_diff_key($allProps, array_flip($except));
                $allProps = array_replace($alwaysProps, $allProps);
            } elseif ($partialData !== null) {
                $only = $this->parsePartialKeys($partialData);
                $allProps = array_intersect_key($allProps, array_flip(array_merge($always, $only)));
            }
        }

        // Resolve closures (lazy evaluation)
        foreach ($allProps as $key => $value) {
            if ($value instanceof Closure) {
                $allProps[$key] = $value();
            }
        }

        return $allProps;
    }

    /**
     * @return list<string>
     */
    private function parsePartialKeys(
        string $header,
    ): array {
        return array_values(array_filter(
            array_map('trim', explode(',', $header)),
            static fn (string $key): bool => $key !== '',
        ));
    }

    /**
     * Render the root view with the Inertia page data embedded.
     *
     * @param array<string, mixed> $page
     *
     * @throws InertiaConfigurationException|JsonException|SsrException
     */
    private function renderRootView(
        array $page,
        ?string $assetEntry,
    ): Response {
        $pageJson = json_encode(
            $page,
            JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT,
        );
        $pageJsonAttribute = htmlspecialchars($pageJson, ENT_QUOTES, 'UTF-8');

        $headTags = $this->vite->headTags($assetEntry);
        $ssr = $this->trySsr($page);

        $ssrHead = $ssr['head'] ?? '';
        $ssrBody = $ssr['body'] ?? null;
        $defaultTitle = preg_match('/<title[\s>]/i', $ssrHead) === 1 ? '' : '<title>Marko + Inertia</title>';

        if ($ssrBody !== null) {
            $bodyHtml = $ssrBody;
        } else {
            $bodyHtml = '<script data-page="app" type="application/json">'.$pageJson.'</script>'
                .'<div id="app" data-page="'.$pageJsonAttribute.'"></div>';
        }

        $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    $defaultTitle
    $headTags
    $ssrHead
</head>
<body>
    $bodyHtml
</body>
</html>
HTML;

        return new Response(
            body: $html,
            headers: [
                'Content-Type' => 'text/html; charset=utf-8',
                'Vary' => 'X-Inertia',
            ],
        );
    }

    /**
     * Try to render the page via SSR server. Returns null when the server cannot be
     * reached, or in any environment but development when its answer cannot be used,
     * so client-side rendering can take over gracefully. In development an unusable
     * answer throws.
     *
     * @param array<string, mixed> $page
     * @return array{head: string, body: string}|null
     *
     * @throws InertiaConfigurationException|SsrException
     */
    private function trySsr(
        array $page,
    ): ?array {
        if (! $this->configBool('inertia.ssr.enabled')) {
            return null;
        }

        return $this->ssrClient->render($page);
    }

    /**
     * @throws InertiaConfigurationException
     */
    private function configBool(
        string $key,
    ): bool {
        try {
            return $this->config->getBool($key);
        } catch (ConfigException $exception) {
            throw InertiaConfigurationException::missingOrInvalid($key, $exception);
        }
    }

    /**
     * @throws InertiaConfigurationException
     */
    private function nullableScalarConfig(
        string $key,
    ): ?string {
        try {
            $value = $this->config->get($key);
        } catch (ConfigException $exception) {
            throw InertiaConfigurationException::missingOrInvalid($key, $exception);
        }

        if ($value === null) {
            return null;
        }

        if (
            is_string($value)
            || is_int($value)
            || is_float($value)
        ) {
            return (string) $value;
        }

        throw InertiaConfigurationException::invalidVersion($key, $value);
    }
}
