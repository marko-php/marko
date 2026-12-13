<?php

declare(strict_types=1);

namespace Marko\Core\Plugin;

/**
 * Parent class of every generated interface wrapper.
 *
 * It holds the interception state and the plugin chain, so the wrapper class itself
 * has no property of that state. A private property of a parent class never collides
 * with a property the plugged interface declares in the wrapper, as the trait's
 * properties would when the wrapper used the trait directly.
 *
 * It does not implement PluginInterceptedInterface: the generated class does.
 */
abstract class AbstractInterfaceInterceptor
{
    use PluginInterception;
}
