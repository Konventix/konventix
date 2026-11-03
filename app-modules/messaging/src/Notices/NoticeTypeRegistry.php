<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

use InvalidArgumentException;
use Konventix\Messaging\Contracts\NoticeSubject;

/**
 * Boot-time notice type and subject registrations (D-NTF-02), a singleton
 * exactly like `TopicRegistry`: modules declare their types and the
 * `NoticeSubject` of each subject kind from their own ServiceProvider; the
 * chains page lists the types, `RaiseNotice` and the tick resolve them here.
 * Safe to share across Octane requests — registrations happen at boot and
 * never mutate after. Subjects are resolved through the container at call
 * time, so an implementation may depend on scoped bindings.
 */
final class NoticeTypeRegistry
{
    /** @var array<string, NoticeType> */
    private array $types = [];

    /** @var array<string, class-string<NoticeSubject>> */
    private array $subjects = [];

    public function register(NoticeType $type): void
    {
        $this->types[$type->key] = $type;
    }

    /**
     * @param  class-string<NoticeSubject>  $subject
     */
    public function registerSubject(string $subjectType, string $subject): void
    {
        if (! is_subclass_of($subject, NoticeSubject::class)) {
            throw new InvalidArgumentException(sprintf('[%s] does not implement NoticeSubject.', $subject));
        }

        $this->subjects[$subjectType] = $subject;
    }

    public function has(string $key): bool
    {
        return isset($this->types[$key]);
    }

    public function get(string $key): NoticeType
    {
        return $this->types[$key] ?? throw new InvalidArgumentException(sprintf(
            'No notice type [%s] is registered. Declare it in the owning module\'s ServiceProvider before raising it (D-NTF-02).',
            $key,
        ));
    }

    /**
     * By label, so the chains page lists them in a stable order.
     *
     * @return array<string, NoticeType>
     */
    public function all(): array
    {
        $types = $this->types;
        uasort($types, fn (NoticeType $a, NoticeType $b): int => [$a->label, $a->key] <=> [$b->label, $b->key]);

        return $types;
    }

    /**
     * @return class-string<NoticeSubject>|null
     */
    public function subjectClassFor(string $subjectType): ?string
    {
        return $this->subjects[$subjectType] ?? null;
    }

    public function subjectFor(string $subjectType): NoticeSubject
    {
        $class = $this->subjects[$subjectType] ?? throw new InvalidArgumentException(sprintf(
            'No notice subject [%s] is registered. Register its NoticeSubject in the owning module\'s ServiceProvider (D-NTF-02).',
            $subjectType,
        ));

        /** @var NoticeSubject */
        return app($class);
    }
}
