<?php

declare(strict_types=1);

/**
 * Horizon's master process exits with code 12 once it passes `horizon.memory_limit`,
 * and it boots the whole application to get there. 0.41.0 crossed the old limit of
 * 64 MB (about 60 MB at boot), and Horizon crash-looped on every instance while the
 * web pods stayed healthy.
 */
it('leaves the Horizon master room above what the application needs to boot', function (): void {
    expect(config('horizon.memory_limit'))->toBeGreaterThanOrEqual(128);
});
