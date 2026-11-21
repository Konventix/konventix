import { onMounted } from 'vue';

/**
 * #818: GameOps' session page links to the desk with `?match=`; the desk has
 * opened that match's stage, and this brings its row (`data-match-id`) into
 * view and marks it for a moment.
 */
export function useMatchFocus(): void {
    onMounted(() => {
        const matchId = new URLSearchParams(window.location.search).get(
            'match',
        );

        if (matchId === null || matchId === '') {
            return;
        }

        const row = document.querySelector<HTMLElement>(
            `[data-match-id="${CSS.escape(matchId)}"]`,
        );

        if (row === null) {
            return;
        }

        row.scrollIntoView({ block: 'center' });
        row.classList.add('ring-2', 'ring-accent', 'rounded-sm');
        window.setTimeout(
            () => row.classList.remove('ring-2', 'ring-accent', 'rounded-sm'),
            4000,
        );
    });
}
