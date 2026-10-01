<?php

declare(strict_types=1);

namespace Konventix\Platform\Authorization\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;

final class AuthorizationDenied extends AuthorizationException {}
