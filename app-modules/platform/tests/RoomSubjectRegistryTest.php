<?php

declare(strict_types=1);

use Konventix\Platform\Modules\ModuleServiceProvider;
use Konventix\Platform\Rooms\RoomSubjectKind;
use Konventix\Platform\Rooms\RoomSubjectRegistry;

/**
 * ADR-0078: a room's subject is answered by the module that owns it. The
 * registry holds one type per kind and answers "nobody" for a kind nobody
 * registered or whose module is off for the brand — the hard gate #324 asks
 * Community to apply at every entry point.
 */
it('refuses a second registration of the same kind', function (): void {
    $registry = new RoomSubjectRegistry;
    $registry->register(roomsFakeSubjectType(RoomSubjectKind::MatchRoom, 'fixture', [], new ArrayObject));

    expect(fn () => $registry->register(roomsFakeSubjectType(RoomSubjectKind::MatchRoom, 'other', [], new ArrayObject)))
        ->toThrow(InvalidArgumentException::class, 'already registered');
});

it('finds a registered kind and nothing for an unregistered one', function (): void {
    $registry = new RoomSubjectRegistry;
    $type = roomsFakeSubjectType(RoomSubjectKind::Competition, 'fixture', [], new ArrayObject);
    $registry->register($type);

    expect($registry->find(RoomSubjectKind::Competition))->toBe($type)
        ->and($registry->find(RoomSubjectKind::MatchRoom))->toBeNull();
});

it('answers null for a kind whose module is off for the brand, and the type once it is on', function (): void {
    $brand = $this->withBrand();
    $registry = new RoomSubjectRegistry;
    // `competition` is gateable and off until activated (ADR-0003).
    $type = roomsFakeSubjectType(RoomSubjectKind::MatchRoom, 'competition', [], new ArrayObject);
    $registry->register($type);

    expect($registry->forBrand(RoomSubjectKind::MatchRoom, $brand->getKey()))->toBeNull()
        ->and($registry->forBrand(RoomSubjectKind::Event, $brand->getKey()))->toBeNull();

    $this->activateModule('competition', $brand);

    expect($registry->forBrand(RoomSubjectKind::MatchRoom, $brand->getKey()))->toBe($type);
});

it('calls registerRoomSubjects() when a module provider boots', function (): void {
    app()->instance(RoomSubjectRegistry::class, new RoomSubjectRegistry);
    $type = roomsFakeSubjectType(RoomSubjectKind::MatchRoom, 'fixture', [], new ArrayObject);

    $provider = new class(app(), $type) extends ModuleServiceProvider
    {
        public function __construct($app, private readonly mixed $fixtureType)
        {
            parent::__construct($app);
        }

        public static function moduleName(): string
        {
            return 'fixture-rooms';
        }

        protected function registerRoomSubjects(): void
        {
            $this->app->make(RoomSubjectRegistry::class)->register($this->fixtureType);
        }
    };

    $provider->boot();

    expect(app(RoomSubjectRegistry::class)->find(RoomSubjectKind::MatchRoom))->toBe($type);
});
