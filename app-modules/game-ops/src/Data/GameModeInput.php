<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Illuminate\Validation\Rule;
use Konventix\GameOps\Enums\Provisioning;
use Konventix\GameOps\Models\GameMode;
use Spatie\LaravelData\Attributes\Validation\Enum;
use Spatie\LaravelData\Attributes\Validation\IntegerType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Attributes\Validation\Ulid;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Support\Validation\ValidationContext;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One mode of the game form (design §4.1), also the editor's read shape.
 * `id` is null for a mode the form adds.
 *
 * `provisioning` (A5, #783) says where the mode's servers come from. The
 * Spawnpoint template, the lease TTL and the lead are required only for
 * `spawnpoint` (no dummy template for a mode played by hand any more); a
 * mode that is saved with another setting stores none of them, except the
 * lead of a `catalogue` mode, which may name its own. A form or integration
 * that sends no `provisioning` (it predates the setting) means `spawnpoint`
 * when it names a template and `none` when it does not, so what it sent
 * before keeps its meaning.
 *
 * The template is a Spawnpoint resource name (RFC 1123 label, its
 * `ResourceName`); the TTL bounds are Spawnpoint's `TTLSeconds` (60 to
 * 604800), the template's own maximum is clamped at lease time (slice 3).
 */
#[TypeScript]
final class GameModeInput extends Data
{
    public function __construct(
        #[Required, StringType, Max(64), Regex('/^[a-z0-9]+(?:-[a-z0-9]+)*$/')]
        public readonly string $key,
        #[Required, StringType, Max(120)]
        public readonly string $name,
        #[Required, IntegerType, Min(1), Max(64)]
        public readonly int $teamSize,
        #[Nullable, Enum(Provisioning::class)]
        public readonly ?Provisioning $provisioning = null,
        #[Nullable, StringType, Max(63), Regex('/^[a-z0-9]([-a-z0-9]*[a-z0-9])?$/')]
        public readonly ?string $spawnpointTemplate = null,
        #[Nullable, IntegerType, Min(60), Max(604800)]
        public readonly ?int $ttlSeconds = null,
        #[Nullable, IntegerType, Min(0), Max(240)]
        public readonly ?int $leadMinutes = null,
        /**
         * Console commands the match handler runs on the game server for a
         * match of this mode (#806, D-GOP-40), one per entry: Wingman's
         * `game_mode 2`, the round format, the overtime rule. Null or empty
         * means the handler's own defaults.
         *
         * @var list<string>|null
         */
        public readonly ?array $serverCommands = null,
        #[Nullable, Ulid]
        public readonly ?string $id = null,
    ) {}

    /**
     * The lease settings are required exactly when the mode is a lease: the
     * provisioning sent, or a template sent without one (an older client).
     * Asked of the mode's own payload, so it holds inside the game form's
     * list of modes.
     *
     * @return array<string, mixed>
     */
    public static function rules(ValidationContext $context): array
    {
        $payload = $context->payload;
        $lease = ($payload['provisioning'] ?? null) === Provisioning::Spawnpoint->value;

        return [
            // Restated: rules named here replace the property's attributes.
            'spawnpointTemplate' => [Rule::requiredIf($lease), 'nullable', 'string', 'max:63', 'regex:/^[a-z0-9]([-a-z0-9]*[a-z0-9])?$/'],
            'ttlSeconds' => [Rule::requiredIf($lease), 'nullable', 'integer', 'min:60', 'max:604800'],
            'leadMinutes' => [Rule::requiredIf($lease), 'nullable', 'integer', 'min:0', 'max:240'],
            // One command per entry, as the handler sends them: no line break
            // or other control character may smuggle a second command in.
            'serverCommands' => ['nullable', 'array', 'max:40'],
            'serverCommands.*' => ['required', 'string', 'max:200', 'regex:/^[^\x00-\x1F\x7F]+$/'],
        ];
    }

    public static function ofModel(GameMode $mode): self
    {
        return new self(
            key: $mode->key,
            name: $mode->name,
            teamSize: $mode->team_size,
            provisioning: $mode->provisioning,
            spawnpointTemplate: $mode->spawnpoint_template,
            ttlSeconds: $mode->ttl_seconds,
            leadMinutes: $mode->lead_minutes,
            serverCommands: $mode->server_commands,
            id: (string) $mode->getKey(),
        );
    }

    /**
     * The commands as they are stored: trimmed, blank entries dropped, null
     * when nothing is left.
     *
     * @return list<string>|null
     */
    public function normalizedServerCommands(): ?array
    {
        $commands = array_values(array_filter(
            array_map(static fn (string $command): string => trim($command), $this->serverCommands ?? []),
            static fn (string $command): bool => $command !== '',
        ));

        return $commands === [] ? null : $commands;
    }

    /**
     * The mode's provisioning: the one sent, else what the settings sent
     * imply (a template means a lease).
     */
    public function effectiveProvisioning(): Provisioning
    {
        if ($this->provisioning !== null) {
            return $this->provisioning;
        }

        return $this->spawnpointTemplate !== null && trim($this->spawnpointTemplate) !== ''
            ? Provisioning::Spawnpoint
            : Provisioning::None;
    }
}
