import { describe, expect, it, vi } from 'vitest';
import { SHELL_URL, warmShellCache } from './warmShell';

function fakeContainer(controlled: boolean) {
    const listeners = new Set<() => void>();

    return {
        controller: (controlled ? {} : null) as ServiceWorker | null,
        addEventListener: vi.fn((_type: string, listener: () => void) =>
            listeners.add(listener),
        ),
        removeEventListener: vi.fn((_type: string, listener: () => void) =>
            listeners.delete(listener),
        ),
        fire: () => [...listeners].forEach((listener) => listener()),
    };
}

describe('warmShellCache', () => {
    it('fetches the shell at once when a worker already controls the page', () => {
        const container = fakeContainer(true);
        const fetch = vi.fn(() => Promise.resolve());

        warmShellCache({ container, fetch });

        expect(fetch).toHaveBeenCalledExactlyOnceWith(SHELL_URL);
        expect(container.addEventListener).not.toHaveBeenCalled();
    });

    it('waits for the first worker to take control, then fetches once', () => {
        const container = fakeContainer(false);
        const fetch = vi.fn(() => Promise.resolve());

        warmShellCache({ container, fetch });
        expect(fetch).not.toHaveBeenCalled();

        container.fire();
        container.fire();

        expect(fetch).toHaveBeenCalledExactlyOnceWith(SHELL_URL);
    });

    it('swallows a failed fetch', async () => {
        const container = fakeContainer(true);
        const fetch = vi.fn(() => Promise.reject(new Error('offline')));

        expect(() => warmShellCache({ container, fetch })).not.toThrow();
        await Promise.resolve();
    });
});
