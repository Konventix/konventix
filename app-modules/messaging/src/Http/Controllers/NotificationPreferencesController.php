<?php

declare(strict_types=1);

namespace Konventix\Messaging\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Messaging\Actions\UpdateNotificationPreferences;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Models\NotificationPreference;
use Konventix\Messaging\Queries\NotificationPreferencesQuery;
use Konventix\Messaging\Topics\Topic;
use Konventix\Messaging\Topics\VisibleTopics;
use Konventix\Platform\Authorization\ActionDispatcher;

/**
 * The notification-preferences page (ADR-0041, D-MSG-05/06): rendered from
 * the topic registry, stored in Messaging — the module that applies the
 * rule stores it, so an unsubscribe has no consistency window. A new topic
 * appears here by declaration alone; there is no per-kind column and no
 * settings-page edit to forget.
 *
 * Non-suppressible topics render as always-on: a preference is a choice,
 * and security notices deliberately offer none. Operator-audience topics
 * are listed only for an account that can reach the console
 * (`VisibleTopics`, bugfix round 2026-09-21, Task 9).
 *
 * Reads go through `NotificationPreferencesQuery` (the person's own rows),
 * the write through `UpdateNotificationPreferences` (ADR-0015).
 */
class NotificationPreferencesController
{
    public function edit(Request $request, VisibleTopics $topics, ActionDispatcher $dispatcher): Response
    {
        $recipientId = (string) $request->user()->getKey();

        $disabled = $dispatcher->query(NotificationPreferencesQuery::class)
            ->where('enabled', false)
            ->get()
            ->groupBy('topic_key');

        $enabled = $dispatcher->query(NotificationPreferencesQuery::class)
            ->where('enabled', true)
            ->get()
            ->groupBy('topic_key');

        return Inertia::render('settings/Notifications', [
            // The deployment's VAPID public key (ADR-0041 point 7): the
            // browser needs it to subscribe this device; null hides the
            // push section entirely.
            'vapidPublicKey' => config('services.webpush.public_key'),
            'topics' => collect($topics->for($recipientId))
                ->map(fn (Topic $topic): array => [
                    'key' => $topic->key,
                    'label' => __($topic->label),
                    'suppressible' => $topic->suppressible,
                    'channels' => [
                        ...array_map(
                            fn (Channel $channel): array => [
                                'channel' => $channel->value,
                                'enabled' => ! $disabled->get($topic->key)
                                    ?->contains(fn (NotificationPreference $p): bool => $p->channel === $channel),
                            ],
                            $topic->defaultChannels,
                        ),
                        // An opt-in channel is on only where the person said so.
                        ...array_map(
                            fn (Channel $channel): array => [
                                'channel' => $channel->value,
                                'enabled' => (bool) $enabled->get($topic->key)
                                    ?->contains(fn (NotificationPreference $p): bool => $p->channel === $channel),
                            ],
                            $topic->optInChannels,
                        ),
                    ],
                ])
                ->values()
                ->all(),
        ]);
    }

    public function update(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $data = $request->validate([
            'preferences' => ['required', 'array'],
            'preferences.*.topic' => ['required', 'string'],
            'preferences.*.channel' => ['required', Rule::enum(Channel::class)],
            'preferences.*.enabled' => ['required', 'boolean'],
        ]);

        $dispatcher->dispatch(UpdateNotificationPreferences::class, (string) $request->user()->getKey(), $data['preferences']);

        return back()->with('success', __('Notification preferences saved.'));
    }
}
