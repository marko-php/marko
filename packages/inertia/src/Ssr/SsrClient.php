<?php

declare(strict_types=1);

namespace Marko\Inertia\Ssr;

use JsonException;
use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\Exceptions\ConfigException;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Environment\AppEnvironment;
use Marko\Core\Support\JsonEncoder;
use Marko\Inertia\Exceptions\InertiaConfigurationException;
use Marko\Inertia\Exceptions\SsrException;
use Marko\Log\Contracts\LoggerInterface;
use Throwable;

readonly class SsrClient
{
    public function __construct(
        private ConfigRepositoryInterface $config,
        private SsrTransportInterface $transport,
        private AppEnvironment $appEnvironment = new AppEnvironment(),
        private ?ContainerInterface $container = null,
    ) {}

    /**
     * Render a page via the Inertia SSR server.
     *
     * @param array<string, mixed> $page
     * @return array{head: string, body: string}|null
     *
     * @throws InertiaConfigurationException|SsrException
     */
    public function render(
        array $page,
    ): ?array {
        try {
            $json = JsonEncoder::encode($page);
        } catch (JsonException) {
            return null;
        }

        $url = $this->ssrUrl();
        $response = $this->transport->post($url, $json);

        if ($response === null) {
            return null;
        }

        try {
            $data = json_decode($response, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->unusableAnswer($url, $response);
        }

        if (
            ! is_array($data)
            || isset($data['error'])
        ) {
            return $this->unusableAnswer($url, $response);
        }

        $head = $data['head'] ?? '';
        $body = $data['body'] ?? null;

        if (
            ! is_string($body)
            || $body === ''
        ) {
            return $this->unusableAnswer($url, $response);
        }

        return [
            'head' => $this->head($head),
            'body' => $body,
        ];
    }

    /**
     * Inertia's server sends the head as a list of strings; a plain string is accepted too.
     */
    private function head(
        mixed $head,
    ): string {
        if (is_string($head)) {
            return $head;
        }

        if (
            ! is_array($head)
            || ! array_is_list($head)
        ) {
            return '';
        }

        return implode("\n", array_filter($head, is_string(?)));
    }

    /**
     * @throws InertiaConfigurationException
     */
    private function ssrUrl(): string
    {
        try {
            $url = rtrim(trim($this->config->getString('inertia.ssr.url')), '/');
        } catch (ConfigException $exception) {
            throw InertiaConfigurationException::missingOrInvalid(key: 'inertia.ssr.url', previous: $exception);
        }

        if ($url === '') {
            throw InertiaConfigurationException::empty(
                key: 'inertia.ssr.url',
                suggestion: 'Set inertia.ssr.url in config/inertia.php when inertia.ssr.enabled is true.',
            );
        }

        $path = parse_url($url, PHP_URL_PATH);

        if (
            is_string($path)
            && str_ends_with($path, '/render')
        ) {
            return $url;
        }

        return $url . '/render';
    }

    /**
     * @throws SsrException
     */
    private function unusableAnswer(
        string $url,
        string $answer,
    ): null {
        $reportedUrl = (string) preg_replace('#^([a-z][a-z0-9+.-]*://)[^/?\#]*@#i', '$1', $url);
        $exception = SsrException::unusableAnswer(url: $reportedUrl, answer: $answer);

        if ($this->appEnvironment->isDevelopment()) {
            throw $exception;
        }

        $this->log('[marko/inertia] ' . $exception->getMessage(), $reportedUrl);

        return null;
    }

    /**
     * A broken logger must not break the page, so its failure goes to PHP's error log together with the message.
     */
    private function log(
        string $message,
        string $url,
    ): void {
        try {
            if ($this->container?->has(LoggerInterface::class) === true) {
                $this->container->get(LoggerInterface::class)->error($message, ['url' => $url]);

                return;
            }
        } catch (Throwable $loggerFailure) {
            error_log(sprintf(
                '[marko/inertia] The application logger failed: %s: %s',
                $loggerFailure::class,
                $loggerFailure->getMessage(),
            ));
        }

        error_log($message);
    }
}
