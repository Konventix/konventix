/** The first server message of an Inertia error bag, or null when it is empty. */
export function firstError(errors: Record<string, string>): string | null {
    const messages = Object.values(errors).filter(
        (message) => typeof message === 'string' && message !== '',
    );

    return messages[0] ?? null;
}
