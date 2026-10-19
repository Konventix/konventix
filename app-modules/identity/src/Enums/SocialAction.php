<?php

declare(strict_types=1);

namespace Konventix\Identity\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The three things a sign-in provider can be switched on and off for
 * (#533, ADR-0082): creating an account, logging into one, and connecting
 * one under "Linked accounts". The value is the column name on
 * `social_provider_settings` and the config key under
 * `identity.social.providers.<provider>`.
 */
#[TypeScript]
enum SocialAction: string
{
    case Signup = 'signup';
    case Login = 'login';
    case Link = 'link';
}
