<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use Konventix\Faq\Actions\CreateFaqCategory;
use Konventix\Faq\Actions\CreateFaqEntry;
use Konventix\Faq\Data\FaqCategoryInput;
use Konventix\Faq\Data\FaqEntryInput;
use Konventix\Faq\Models\FaqCategory;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;

/**
 * A brand's help page: two published categories with three published
 * questions between them, one of them for signed-in members only, so the
 * public page, the search and the FAQ console have rows to show.
 *
 * Only for an archetype that runs FAQ (the LAN); idempotent per brand.
 */
final class DemoFaqSeeder
{
    public function __construct(
        private readonly ActionDispatcher $dispatcher,
    ) {}

    public function handle(Brand $brand): void
    {
        $brandId = (string) $brand->getKey();

        if (FaqCategory::withoutBrandScope()->where('brand_id', $brandId)->exists()) {
            return;
        }

        $system = $this->dispatcher->as(Actor::system('faq:demo-seed'));

        $arrival = $system->dispatch(CreateFaqCategory::class, $brandId, new FaqCategoryInput(
            title: 'Arrival and tickets',
            description: 'Everything about getting in.',
            published: true,
        ));
        $community = $system->dispatch(CreateFaqCategory::class, $brandId, new FaqCategoryInput(
            title: 'Community',
            published: true,
        ));

        $system->dispatch(CreateFaqEntry::class, $arrival, new FaqEntryInput(
            question: 'Where can I park?',
            answer: 'There is a **free car park** behind the hall. It opens two hours before the doors.',
            published: true,
        ));
        $system->dispatch(CreateFaqEntry::class, $arrival, new FaqEntryInput(
            question: 'Do I need to print my ticket?',
            answer: "No. Show the ticket on your phone at the entrance.\n\nA printout works just as well.",
            published: true,
        ));
        $system->dispatch(CreateFaqEntry::class, $community, new FaqEntryInput(
            question: 'How do I join the tournament chat?',
            answer: 'The link is in your confirmation mail. It only works while you are signed in.',
            visibility: 'members',
            published: true,
        ));
    }
}
