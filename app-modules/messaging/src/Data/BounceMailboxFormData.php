<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Illuminate\Validation\Rule;
use Konventix\Messaging\Bounces\BounceMailboxForm;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The bounce mailbox form (#562 §8.3, R5): nested as `bounce` in the brand
 * mail settings, and on its own for the operator page and both "Verbindung
 * testen" endpoints. Every field may be null here; what a complete mailbox
 * needs, the D11 password rule and the VERP length are `BounceMailboxForm`'s.
 * The shapes refused here never reach IMAP: a host is a host name or an IPv4
 * address, a folder printable ASCII without quotes or backslashes, the
 * encryption `ssl` or `starttls` (and `none` only with APP_ENV=local, D21).
 */
#[TypeScript]
class BounceMailboxFormData extends Data
{
    public function __construct(
        public ?string $address = null,
        public ?bool $verp = null,
        public ?string $imapHost = null,
        public ?int $imapPort = null,
        public ?string $imapEncryption = null,
        public ?string $imapUsername = null,
        public ?string $imapPassword = null,
        public ?string $imapFolder = null,
    ) {}

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        return [
            'address' => ['nullable', 'email:rfc,filter', 'max:255'],
            'verp' => ['nullable', 'boolean'],
            'imapHost' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9.-]+$/'],
            'imapPort' => ['nullable', 'integer', 'between:1,65535'],
            'imapEncryption' => ['nullable', 'string', Rule::in(BounceMailboxForm::encryptions())],
            'imapUsername' => ['nullable', 'string', 'max:255'],
            'imapPassword' => ['nullable', 'string', 'max:255'],
            'imapFolder' => ['nullable', 'string', 'max:255', 'regex:/^[\x20-\x7E]+$/', 'not_regex:/["\\\\]/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'imapHost.regex' => __('Enter a server name without a port or a scheme.'),
            'imapEncryption.in' => __('Choose SSL/TLS or STARTTLS.'),
            'imapFolder.regex' => __('The folder name may contain printable ASCII characters only, no quotes and no backslash.'),
            'imapFolder.not_regex' => __('The folder name may contain printable ASCII characters only, no quotes and no backslash.'),
        ];
    }
}
