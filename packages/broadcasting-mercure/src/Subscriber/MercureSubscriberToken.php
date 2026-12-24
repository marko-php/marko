<?php

declare(strict_types=1);

namespace Marko\Broadcasting\Mercure\Subscriber;

use JsonException;
use Marko\Authentication\AuthenticatableInterface;
use Marko\Broadcasting\Channel;
use Marko\Broadcasting\ChannelRegistry;
use Marko\Broadcasting\Exceptions\BroadcastException;
use Marko\Broadcasting\Exceptions\ChannelAuthorizationException;
use Marko\Broadcasting\Mercure\Exceptions\MercureException;
use Marko\Broadcasting\Mercure\Jwt\MercureJwt;
use Marko\Broadcasting\Mercure\MercureConfig;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\Routing\Exceptions\CookieException;
use Marko\Routing\Http\Cookie;
use Marko\Routing\Http\Response;
use NoDiscard;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use ReflectionException;
use Uri\WhatWg\Url;

/**
 * Issues Mercure subscriber credentials. Private topics are only included after the
 * ChannelRegistry authorizes them for the given user; public topics need no token.
 */
readonly class MercureSubscriberToken
{
    public const string COOKIE_NAME = 'mercureAuthorization';

    public function __construct(
        private MercureJwt $mercureJwt,
        private MercureConfig $mercureConfig,
        private ChannelRegistry $channelRegistry,
        private ClockInterface $clock,
    ) {}

    /**
     * Build a subscriber JWT whose `mercure.subscribe` claim lists the authorized private topics.
     *
     * @param list<string|Channel> $channels Plain strings are public channels
     * @throws BroadcastException|ChannelAuthorizationException|InvalidDurationException|MercureException|ReflectionException|ContainerExceptionInterface|NotFoundExceptionInterface
     */
    public function for(
        array $channels,
        ?AuthenticatableInterface $user,
    ): string {
        if ($this->mercureConfig->subscriberJwtKey === '') {
            throw MercureException::missingSubscriberKey();
        }

        $topics = [];

        foreach ($channels as $channel) {
            $channel = $this->rejectPresence(Channel::from($channel));

            if (
                $channel->isPrivate()
                && $this->channelRegistry->authorize($channel->name, $user)
            ) {
                $topics[] = $this->topic($channel);
            }
        }

        $claims = [
            'mercure' => ['subscribe' => $topics],
            'exp' => $this->clock->now()->getTimestamp() + Durations::toSeconds(
                $this->mercureConfig->subscriberJwtTtl,
            ),
        ];

        try {
            return $this->mercureJwt->encode($claims, $this->mercureConfig->subscriberJwtKey);
        } catch (JsonException $e) {
            throw BroadcastException::unencodablePayload(
                event: 'subscriber token',
                reason: $e->getMessage(),
                previous: $e,
            );
        }
    }

    /**
     * Attach the token as the HttpOnly `mercureAuthorization` cookie the hub reads.
     *
     * The hub must be served from the same site (or a subdomain covered by cookie_domain).
     *
     * @param list<string|Channel> $channels
     * @throws BroadcastException|ChannelAuthorizationException|InvalidDurationException|MercureException|CookieException|ReflectionException|ContainerExceptionInterface|NotFoundExceptionInterface
     */
    #[NoDiscard]
    public function withAuthorizationCookie(
        Response $response,
        array $channels,
        ?AuthenticatableInterface $user,
    ): Response {
        $path = $this->cookiePath();

        return $response->withCookie(new Cookie(
            self::COOKIE_NAME,
            $this->for($channels, $user),
            $this->clock->now()->getTimestamp() + Durations::toSeconds(
                $this->mercureConfig->subscriberJwtTtl,
            ),
            $path,
            $this->mercureConfig->cookieDomain !== '' ? $this->mercureConfig->cookieDomain : null,
            $this->mercureConfig->cookieSecure,
            true,
            'Strict',
        ));
    }

    /**
     * The hub URL for the browser's EventSource, with one `topic` parameter per channel.
     *
     * @param list<string|Channel> $channels
     * @throws BroadcastException|MercureException
     */
    public function subscribeUrl(
        array $channels,
    ): string {
        $query = implode('&', array_map(
            fn (string|Channel $channel): string => 'topic='
                . rawurlencode($this->topic($this->rejectPresence(Channel::from($channel)))),
            $channels,
        ));

        return $query === '' ? $this->mercureConfig->publicUrl : $this->mercureConfig->publicUrl . '?' . $query;
    }

    /**
     * The path a browser requests for the hub URL. A path-only URL is read against a dummy
     * origin; a URL that fails to parse or is not http(s) is refused, never widened to `/`.
     *
     * @throws MercureException
     */
    private function cookiePath(): string
    {
        $publicUrl = $this->mercureConfig->publicUrl;
        $url = Url::parse($publicUrl) ?? Url::parse($publicUrl, new Url('https://localhost/'));

        if (
            $url === null
            || !in_array($url->getScheme(), ['http', 'https'], true)
        ) {
            throw MercureException::invalidPublicUrl($publicUrl);
        }

        return $url->getPath();
    }

    /**
     * @throws BroadcastException
     */
    private function rejectPresence(
        Channel $channel,
    ): Channel {
        if ($channel->isPresence()) {
            throw BroadcastException::presenceChannelsUnsupported(driver: 'Mercure', channel: $channel->name);
        }

        return $channel;
    }

    /**
     * The topic for a channel. Mercure treats a subscribe-claim entry as a topic selector, which
     * may be a URI template, so any template or selector syntax is refused rather than signed.
     *
     * @throws MercureException
     */
    private function topic(
        Channel $channel,
    ): string {
        $topic = $this->mercureConfig->topicPrefix . $channel->name;

        if (preg_match(Channel::FORBIDDEN_CHARACTERS_PATTERN, $topic) === 1) {
            throw MercureException::unsafeTopic($topic);
        }

        return $topic;
    }
}
