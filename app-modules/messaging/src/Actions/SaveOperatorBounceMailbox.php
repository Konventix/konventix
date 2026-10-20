<?php

declare(strict_types=1);

namespace Konventix\Messaging\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Messaging\Actions\Concerns\ActsAsConsoleOperator;
use Konventix\Messaging\Bounces\BounceMailboxForm;
use Konventix\Messaging\Bounces\OperatorBounceMailboxSettings;
use Konventix\Messaging\Data\BounceMailboxFormData;
use Konventix\Messaging\Enums\Permission;
use Konventix\Messaging\Models\OperatorMailSetting;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Saves the console's overrides of the operator's bounce mailbox (#562
 * §8.3), or removes the stored password ("Entfernen": the environment's
 * applies again). A blank field means "the environment decides". A blank
 * password keeps the one in effect — console or environment — only for the
 * server and username it belongs to (D11, R4). Operator users only (R60).
 * Audited with the changed field names and whether the password changed,
 * never a value.
 */
final class SaveOperatorBounceMailbox implements AuthorizesRows, AuthorizingAction
{
    use ActsAsConsoleOperator;

    private const array COLUMNS = [
        'address' => 'bounce_address',
        'imapHost' => 'bounce_imap_host',
        'imapEncryption' => 'bounce_imap_encryption',
        'imapUsername' => 'bounce_imap_username',
        'imapFolder' => 'bounce_imap_folder',
    ];

    public function __construct(private readonly AuditRecorder $audit) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageSenderIdentity;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActAsOperator($actor);
    }

    /**
     * @return list<string> the fields that changed (`bounce_imap_password` when set or removed)
     *
     * @throws ValidationException
     */
    public function handle(?BounceMailboxFormData $data, bool $removePassword = false): array
    {
        $settings = app(OperatorBounceMailboxSettings::class);
        $before = $settings->effective();
        $row = OperatorMailSetting::instance();
        $passwordChanged = false;

        if ($removePassword) {
            if ($settings->hasDatabasePassword()) {
                $row->bounce_imap_password = null;
                $passwordChanged = true;
            }
        } elseif ($data !== null) {
            foreach (self::COLUMNS as $field => $column) {
                $row->setAttribute($column, self::orNull($data->{$field}));
            }

            $row->bounce_verp = $data->verp;
            $row->bounce_imap_port = $data->imapPort;

            $address = $row->bounce_address ?? $settings->configValue('bounce_address');
            $verp = $row->bounce_verp ?? filter_var($settings->configValue('bounce_verp'), FILTER_VALIDATE_BOOL);

            if (is_string($address)) {
                BounceMailboxForm::assertVerpFits($address, $verp, 'address');
            }

            $typed = self::orNull($data->imapPassword);

            if ($typed !== null) {
                $row->bounce_imap_password = $typed;
                $passwordChanged = true;
            } else {
                $host = $row->bounce_imap_host ?? $settings->configValue('bounce_imap_host');
                $username = $row->bounce_imap_username ?? $settings->configValue('bounce_imap_username');

                BounceMailboxForm::password(
                    null,
                    is_string($host) ? $host : null,
                    is_string($username) ? $username : null,
                    $before['imap_password'] ?? null,
                    $before['imap_host'] ?? null,
                    $before['imap_username'] ?? null,
                    'imapPassword',
                );
            }
        }

        $changed = [];

        foreach ($row->getDirty() as $column => $value) {
            if ($column !== 'bounce_imap_password' && ($row->exists || $value !== null)) {
                $changed[] = $column;
            }
        }

        if ($changed === [] && ! $passwordChanged) {
            return [];
        }

        DB::transaction(fn () => $row->save());
        $settings->forget();

        $this->audit->record(action: 'messaging.bounce-mailbox.saved', context: [
            'scope' => 'operator',
            'changed' => $changed === [] ? null : implode(',', $changed),
            'password_changed' => $passwordChanged,
        ]);

        return $passwordChanged ? [...$changed, 'bounce_imap_password'] : $changed;
    }

    private static function orNull(?string $value): ?string
    {
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
