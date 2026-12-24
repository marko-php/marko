<?php

declare(strict_types=1);

namespace Marko\Authentication\Exceptions;

use Exception;
use Marko\Core\Exceptions\DetailedExceptionInterface;
use Marko\Core\Exceptions\UnsupportedFeature;
use Throwable;

class AuthException extends Exception implements DetailedExceptionInterface
{
    public function __construct(
        string $message,
        private readonly string $context = '',
        private readonly string $suggestion = '',
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            $message,
            $code,
            $previous,
        );
    }

    public static function cookieOutsideRequest(
        string $name,
    ): self {
        return new self(
            message: "Cannot queue cookie '$name': no HTTP request is being handled",
            context: 'RequestCookieJar only writes cookies while QueuedCookiesMiddleware is handling a request',
            suggestion: 'Log users in with remember-me (or log them out) from an HTTP request, and make sure marko/authentication\'s QueuedCookiesMiddleware is in the global middleware stack',
        );
    }

    public static function noCurrentRequest(
        string $guard,
    ): self {
        return new self(
            message: "Guard '$guard' has no signed-in user: no HTTP request is being handled",
            context: 'A guard knows its user only while an HTTP request is handled, and this code runs in a command, a queue job or boot code',
            suggestion: 'Pass the user\'s id to the job or command and load the user from it, or ask check() first in code that runs both inside and outside a request',
        );
    }

    public static function middlewareNotRun(
        string $guard,
        string $middleware,
    ): self {
        return new self(
            message: "Guard '$guard' cannot know the user: $middleware is not running for this request",
            context: "The guard was asked too early (a global middleware ordered before $middleware), too late (after it finished), on a route that excludes it with #[WithoutMiddleware], or on a 404 or 405 page, where only global middleware marked #[RunsOnUnmatched] runs",
            suggestion: "Do not ask the guard on a 404 or 405 page. Otherwise order the module after the one that registers $middleware (sequence in module.php), or remove #[WithoutMiddleware] from the route",
        );
    }

    public static function rememberMeUnavailable(
        string $guard,
    ): self {
        return new self(
            message: "Remember-me was requested on guard '$guard', but the guard has no cookie jar or remember token manager",
            context: "SessionGuard '$guard' was constructed without a CookieJarInterface or RememberTokenManager",
            suggestion: 'Resolve the guard through AuthManager (or GuardInterface), or pass cookieJar and tokenManager when constructing SessionGuard yourself',
        );
    }

    public static function sessionVersionUnpersistable(
        string $guard,
    ): self {
        return new self(
            message: "Guard '$guard' cannot end other sessions: it has no user persister to save the new session version",
            context: "SessionGuard '$guard' was constructed without a UserPersisterResolver, and the user implements HasSessionVersionInterface",
            suggestion: 'Resolve the guard through AuthManager (or GuardInterface), or pass userPersisterResolver when constructing SessionGuard yourself',
        );
    }

    public static function primaryReadScopeMissing(): self
    {
        return new self(
            message: 'The session guard cannot read from the primary database: database.driver is readwrite but nothing provides a primary read scope. Run composer require marko/authentication-database or bind your own PrimaryReadScopeInterface',
            context: "database.driver is 'readwrite' and marko/authentication-database is not installed, so session, remember-me and pending-challenge reads could hit a lagging replica",
            suggestion: 'Run composer require marko/authentication-database, or bind Marko\\Authentication\\Contracts\\PrimaryReadScopeInterface to your own implementation',
        );
    }

    public static function otherDeviceLogoutUnsupported(
        string $guard,
        string $guardClass,
    ): UnsupportedAuthFeatureException {
        return new UnsupportedAuthFeatureException(new UnsupportedFeature(
            feature: 'logoutOtherDevices()',
            driver: $guardClass,
            suggestion: 'Call logoutOtherDevices() on a session guard, or revoke the credentials a stateless guard checks (e.g. API tokens) instead',
            context: "$guardClass does not implement Marko\\Authentication\\Contracts\\OtherDeviceLogoutInterface. Stateless guards keep no sessions to end",
            message: "Guard '$guard' cannot log out other devices",
        ));
    }

    public static function impersonationUnsupported(
        string $guard,
        string $guardClass,
    ): UnsupportedAuthFeatureException {
        return new UnsupportedAuthFeatureException(new UnsupportedFeature(
            feature: 'impersonation',
            driver: $guardClass,
            suggestion: 'Impersonate on a session guard, or pass the name of one to impersonationGuard()',
            context: "$guardClass does not implement Marko\\Authentication\\Contracts\\ImpersonationGuardInterface. Stateless guards keep no session to switch between two users",
            message: "Guard '$guard' cannot impersonate",
        ));
    }

    public static function impersonationNeedsUser(
        string $guard,
    ): self {
        return new self(
            message: "Guard '$guard' has no signed-in user to impersonate from",
            context: 'impersonate() was called, but nobody is signed in on this guard, so there is no administrator to return to',
            suggestion: 'Sign the administrator in first, and check check() before offering impersonation',
        );
    }

    public static function alreadyImpersonating(
        string $guard,
    ): self {
        return new self(
            message: "Guard '$guard' is already impersonating a user",
            context: 'impersonate() was called while an impersonation is active, and the session keeps only one administrator to return to',
            suggestion: 'Call stopImpersonating() first, then impersonate the other user',
        );
    }

    public static function notImpersonating(
        string $guard,
    ): self {
        return new self(
            message: "Guard '$guard' is not impersonating a user",
            context: 'stopImpersonating() was called, but there is no administrator to return to: no impersonation is active, or its session ended because it was no longer valid',
            suggestion: 'Check isImpersonating() before calling stopImpersonating()',
        );
    }

    public static function impersonationTargetNotFound(
        string $guard,
        int|string $id,
        string $provider,
    ): self {
        return new self(
            message: "Guard '$guard' cannot impersonate: its provider $provider does not know user '$id'",
            context: "impersonate() looks the target up by id in the provider of guard '$guard' before it changes the session",
            suggestion: 'Pass a user loaded from the same provider as the guard (the user may have been deleted meanwhile)',
        );
    }

    public static function impersonationTargetFromAnotherProvider(
        string $guard,
        int|string $id,
        string $givenClass,
        string $storedClass,
    ): self {
        return new self(
            message: "Guard '$guard' cannot impersonate this $givenClass: its id '$id' belongs to a $storedClass of the guard's provider",
            context: 'The target comes from another provider than the one of the guard. The session keeps only the id, so the next request would load a different person under it',
            suggestion: "Load the target from the provider of guard '$guard' (a $storedClass), or use the guard of the provider the target belongs to",
        );
    }

    public static function impersonatingSelf(
        string $guard,
        int|string $id,
    ): self {
        return new self(
            message: "Guard '$guard' cannot impersonate the user who is signed in (id $id)",
            context: 'impersonate() was given the signed-in user itself (the provider resolves the target to the current user), which would end in an administrator impersonating themselves',
            suggestion: 'Pass another user, and check the id of the target before calling impersonate()',
        );
    }

    public static function rememberTokenNotStored(
        string $guard,
        string $provider,
    ): self {
        return new self(
            message: "Remember-me was requested on guard '$guard', but the user provider did not store the remember token",
            context: "After $provider::updateRememberToken(), the user's getRememberToken() or getRememberTokenExpiresAt() did not return the new token hash and expiry",
            suggestion: 'Make updateRememberToken() call $user->setRememberToken($token) and $user->setRememberTokenExpiresAt($expiresAt) and persist both (e.g. remember_token and remember_token_expires_at columns), or log in without remember: true',
        );
    }

    public static function tokenDriverNotInstalled(
        string $guard,
    ): self {
        return new self(
            message: "Guard '$guard' uses the 'token' driver, but no token guard driver is installed",
            context: "No factory is registered for the 'token' driver in GuardDriverRegistry",
            suggestion: "Install the token guard with 'composer require marko/authentication-token', or register your own 'token' driver with GuardDriverRegistry::extend()",
        );
    }

    /**
     * @param list<string> $configuredGuards
     */
    public static function undefinedGuard(
        string $guard,
        array $configuredGuards,
    ): self {
        $configured = $configuredGuards === [] ? '(none)' : implode(', ', $configuredGuards);

        return new self(
            message: "Guard '$guard' is not defined in authentication.guards",
            context: "AuthManager was asked for guard '$guard'. Configured guards: $configured",
            suggestion: "Add authentication.guards.$guard with a driver, or fix the guard name where it is set "
                . '(authentication.default.guard, authorization.default_guard, or the name passed to AuthManager::guard())',
        );
    }

    public static function missingGuardDriver(
        string $guard,
    ): self {
        return new self(
            message: "Guard '$guard' has no driver",
            context: "authentication.guards.$guard has no 'driver' key",
            suggestion: "Set authentication.guards.$guard.driver, for example 'session' or 'token'",
        );
    }

    /**
     * @param list<string> $availableDrivers
     */
    public static function unknownGuardDriver(
        string $guard,
        string $driver,
        array $availableDrivers,
    ): self {
        $available = implode(', ', $availableDrivers);

        return new self(
            message: "Unknown guard driver '$driver'",
            context: "Guard '$guard' is configured with driver '$driver'. Available drivers: $available",
            suggestion: "Use one of the available drivers in authentication.guards.$guard.driver, or register '$driver' with GuardDriverRegistry::extend() from a module.php boot callback",
        );
    }

    public static function guardNameMismatch(
        string $guard,
        string $driver,
        string $returnedName,
    ): self {
        return new self(
            message: "The '$driver' guard driver returned a guard named '$returnedName' for guard '$guard'",
            context: "AuthManager asked the '$driver' driver factory for guard '$guard'",
            suggestion: 'Pass the $name argument the driver factory receives to the guard it builds, so getName() returns the configured guard name',
        );
    }

    public static function invalidGuardProvider(
        string $guard,
    ): self {
        return new self(
            message: "Guard '$guard' has an invalid provider",
            context: "authentication.guards.$guard.provider must be a non-empty string naming an entry in authentication.providers",
            suggestion: "Set authentication.guards.$guard.provider to a provider name, for example 'users', or remove the key to use the app's UserProviderInterface binding",
        );
    }

    /**
     * @param list<string> $configuredProviders
     */
    public static function undefinedProvider(
        string $guard,
        string $provider,
        array $configuredProviders,
    ): self {
        $configured = $configuredProviders === [] ? '(none)' : implode(', ', $configuredProviders);

        return new self(
            message: "User provider '$provider' is not defined in authentication.providers",
            context: "Guard '$guard' uses provider '$provider'. Configured providers: $configured",
            suggestion: "Add authentication.providers.$provider (with a 'class' implementing UserProviderInterface), or fix authentication.guards.$guard.provider",
        );
    }

    /**
     * @param list<string> $configuredProviders
     */
    public static function undefinedNamedProvider(
        string $provider,
        array $configuredProviders,
    ): self {
        $configured = $configuredProviders === [] ? '(none)' : implode(', ', $configuredProviders);

        return new self(
            message: "User provider '$provider' is not defined in authentication.providers",
            context: "A user provider was requested by name. Configured providers: $configured",
            suggestion: "Add authentication.providers.$provider, or fix the setting that names it (e.g. authentication.password_reset.provider)",
        );
    }

    public static function invalidPositiveSetting(
        string $key,
        int $value,
    ): self {
        return new self(
            message: "$key must be a positive integer, got $value",
            context: "While reading $key from the authentication config",
            suggestion: "Set $key to 1 or more",
        );
    }

    public static function passwordConfirmationNeedsSessionGuard(
        string $guard,
    ): self {
        return new self(
            message: "RequirePasswordConfirmationMiddleware cannot run on stateless guard '$guard'",
            context: 'Password confirmation is stored in the session, and a stateless guard (StatelessGuardInterface) keeps no session between requests',
            suggestion: 'Set authentication.default.guard to a session guard for routes that require password confirmation, or remove RequirePasswordConfirmationMiddleware from API routes',
        );
    }

    public static function userCannotVerifyEmail(
        string $guard,
        string $userClass,
    ): self {
        return new self(
            message: "User class '$userClass' on guard '$guard' does not implement Marko\\Authentication\\MustVerifyEmailInterface",
            context: 'Email verification (EnsureEmailVerifiedMiddleware, EmailVerifierInterface) needs to read and mark the logged-in user\'s verification state',
            suggestion: "Implement MustVerifyEmailInterface on $userClass (e.g. backed by a nullable email_verified_at column), or remove EnsureEmailVerifiedMiddleware from routes this guard's users reach",
        );
    }

    public static function corruptPasswordResetToken(
        string $key,
    ): self {
        return new self(
            message: "The cached password reset token record at '$key' is not a valid token record",
            context: "CachePasswordResetTokenRepository expected an array with a string 'token_hash' and an int 'created_at'",
            suggestion: 'Something else wrote to this cache key. Clear the cache entry; the user can request a new reset link',
        );
    }

    public static function invalidProviderClass(
        string $provider,
        string $class,
    ): self {
        return new self(
            message: "User provider '$provider' has an invalid class '$class'",
            context: "authentication.providers.$provider.class must name a class that implements Marko\\Authentication\\Contracts\\UserProviderInterface",
            suggestion: "Point authentication.providers.$provider.class at a UserProviderInterface implementation, or remove the 'class' key to use the app's UserProviderInterface binding",
        );
    }

    public static function throttleRequiresCache(): self
    {
        return new self(
            message: 'Login throttling is enabled, but no cache driver is installed',
            context: 'authentication.throttle.enabled is true, and LoginThrottle counts failed logins in Marko\\Cache\\Contracts\\CacheInterface, which has no binding',
            suggestion: "Install a cache driver ('composer require marko/cache-file', or marko/cache-redis for several servers), or set authentication.throttle.enabled to false and throttle logins yourself",
        );
    }

    public static function invalidThrottleLimit(
        string $name,
        string $value,
    ): self {
        return new self(
            message: "authentication.throttle.$name must be a positive integer, got $value",
            context: 'While building the login throttle from authentication.throttle',
            suggestion: "Set authentication.throttle.$name to 1 or more, or set authentication.throttle.enabled to false to turn login throttling off",
        );
    }

    public static function noPendingChallenge(
        string $guard,
    ): self {
        return new self(
            message: "Guard '$guard' has no pending login challenge to complete",
            context: 'completeChallenge() was called, but the session holds no pending challenge, or its user no longer exists',
            suggestion: 'Check hasPendingChallenge() before handling a challenge, and send the user back to the login form when it is false (the session may have expired)',
        );
    }

    public static function invalidChallenges(
        string $guard,
    ): self {
        return new self(
            message: "authentication.guards.$guard.challenges must be a list of class names",
            context: "While building guard '$guard'",
            suggestion: "Set authentication.guards.$guard.challenges to a list of LoginChallengeInterface class names, e.g. [TwoFactorLoginChallenge::class]",
        );
    }

    public static function invalidChallengeClass(
        string $guard,
        string $class,
    ): self {
        return new self(
            message: "Login challenge '$class' on guard '$guard' does not implement LoginChallengeInterface",
            context: "While resolving authentication.guards.$guard.challenges",
            suggestion: 'List only classes that implement Marko\Authentication\Contracts\LoginChallengeInterface, and check the class name for typos',
        );
    }

    public static function challengeResolverMissing(
        string $guard,
    ): self {
        return new self(
            message: "Guard '$guard' lists login challenges, but AuthManager has no LoginChallengeResolver",
            context: 'AuthManager was constructed without a loginChallengeResolver, so it cannot resolve authentication.guards.' . $guard . '.challenges',
            suggestion: 'Resolve AuthManager from the container (marko/authentication\'s module.php passes one), or pass loginChallengeResolver when constructing it yourself',
        );
    }

    public static function challengesNotSupported(
        string $guard,
        string $driver,
    ): UnsupportedAuthFeatureException {
        return new UnsupportedAuthFeatureException(new UnsupportedFeature(
            feature: 'login challenges',
            driver: $driver,
            suggestion: "Remove 'challenges' from authentication.guards.$guard, or use the 'session' driver: stateless guards such as the token guard have no login step to challenge",
            context: "authentication.guards.$guard.challenges is set, and the guard built by the '$driver' driver does not implement ChallengeableGuardInterface",
            message: "Guard '$guard' lists login challenges, but its '$driver' driver does not support them",
        ));
    }

    public static function currentUserMissing(
        string $guard,
        string $controller,
        string $action,
        string $parameter,
    ): self {
        return new self(
            message: "Guard '$guard' has no user for parameter '$parameter' of $controller::$action()",
            context: "#[CurrentUser] on $controller::$action() needs a signed-in user, and nobody is signed in on guard '$guard'",
            suggestion: "Add AuthMiddleware (or the middleware that protects guard '$guard') to the route so guests never reach the action, or make the parameter nullable to serve guests",
        );
    }

    public static function currentUserTypeMismatch(
        string $guard,
        string $declaredClass,
        string $userClass,
    ): self {
        return new self(
            message: "Guard '$guard' signed in a $userClass, but the parameter declares $declaredClass",
            context: "#[CurrentUser] gives the action the user of guard '$guard', and that user is not an instance of $declaredClass",
            suggestion: "Declare the parameter as $userClass (or one of its parents or interfaces), or pass the name of the guard that signs in $declaredClass users: #[CurrentUser(guard: 'name')]",
        );
    }

    public function getContext(): string
    {
        return $this->context;
    }

    public function getSuggestion(): string
    {
        return $this->suggestion;
    }
}
