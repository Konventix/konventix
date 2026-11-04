<?php

declare(strict_types=1);

/*
| What tests/Feature/DryRunTest.php needs to know about this module's routes
| (keys: `skipped`, `gated`, `redirectAllowed`, `redirectTargets`; each may be
| left out). The dry run walks the whole route table against the demo seed,
| so a route that is not a screen, or a module gate that is off for a seeded
| brand, is declared here, next to the module, instead of in the shared test.
*/
return [
    'skipped' => [
        // Connect's login hop (#655): `/u/{username}/connect` is where a
        // signed-out viewer's button goes and it only redirects back to the
        // profile; the dry run has no profile username to give it.
        // `ConnectTest` walks it signed out and signed in.
        'community.connect.start' => 'redirect to the profile for a username the walk does not have; covered by ConnectTest',
        // The event shoutbox (design §8, D-COM-03) is for a member admitted
        // to the running event, and both screens answer 404 to anyone else
        // by design — not a redirect, because the room is derived from the
        // viewer's own admission and there is no room to send them to.
        // `konventix:seed` scans nobody in at a door, so the walking member
        // has no running event and there is no URL this walk could build
        // that the controller would serve. `ShoutboxPageTest` walks both,
        // for an admitted participant and for a stranger.
        'community.shoutbox.show' => 'room page for an admitted participant; 404s for anyone else by design',
        'community.shoutbox.messages' => 'JSON catch-up feed for an admitted participant; 404s for anyone else by design',
        // The generic chat rooms (spec A3, ADR-0078) are addressed by
        // `{kind}/{subject}`, and the one GET is the JSON wall catch-up, not a
        // screen: it answers 404 to anyone the subject module does not admit.
        // The pages that host a room are walked as screens. `RoomAccessTest`
        // and `MatchRoomAccessTest` pin the endpoint itself.
        'community.rooms.messages' => 'JSON wall endpoint keyed by kind+subject, not a screen; covered by RoomAccessTest / MatchRoomAccessTest',
        // The console's twin of it, for the desk inbox's panel (spec A7.2).
        'admin.rooms.lines' => 'JSON wall of a competition/match room for the desk inbox, keyed by kind+subject, not a screen; covered by RoomDeskTest',
    ],
];
