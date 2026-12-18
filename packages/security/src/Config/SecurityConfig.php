<?php

declare(strict_types=1);

namespace Marko\Security\Config;

use Marko\Config\Attributes\ConfigKey;
use Marko\Config\Attributes\ConfigSection;

#[ConfigSection('security')]
readonly class SecurityConfig
{
    public function __construct(
        #[ConfigKey('csrf.session_key')] public string $csrfSessionKey,
        #[ConfigKey('headers.x_content_type_options')] public string $headerXContentTypeOptions,
        #[ConfigKey('headers.x_frame_options')] public string $headerXFrameOptions,
        #[ConfigKey('headers.x_xss_protection')] public string $headerXXssProtection,
        #[ConfigKey('headers.strict_transport_security')] public string $headerStrictTransportSecurity,
        #[ConfigKey('headers.referrer_policy')] public string $headerReferrerPolicy,
        #[ConfigKey('headers.content_security_policy')] public string $headerContentSecurityPolicy,
    ) {}
}
