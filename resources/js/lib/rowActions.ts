import type { Component } from 'vue';
import type { ConfirmOptions } from './confirmQueue';
import type { Href } from './tableLink';

export type RowAction =
    | {
          label: string;
          /** Accessible name when the visible label lacks the row's context. */
          ariaLabel?: string;
          href: Href;
          icon?: Component;
          /** Promote to an inline button (max 2); a hidden action is simply left out of the array. */
          inline?: boolean;
          destructive?: false;
      }
    | {
          label: string;
          /** Accessible name when the visible label lacks the row's context. */
          ariaLabel?: string;
          onSelect: () => void;
          icon?: Component;
          /** Promote to an inline button (max 2); a hidden action is simply left out of the array. */
          inline?: boolean;
          destructive?: false;
      }
    | {
          label: string;
          /** Accessible name when the visible label lacks the row's context. */
          ariaLabel?: string;
          onSelect: () => void;
          icon?: Component;
          /** Promote to an inline button (max 2); a hidden action is simply left out of the array. */
          inline?: boolean;
          destructive: true;
          confirm: {
              title: string;
              body?: string;
              confirmLabel: string;
              /** Replaces "Cancel" when that is ambiguous ("Keep it running"). */
              cancelLabel?: string;
          };
      };

const MAX_VISIBLE = 2;

/** D-TBL-04: ≤2 promoted non-destructive actions; destructive always in the menu, last. */
export function splitRowActions(actions: RowAction[]): {
    inline: RowAction[];
    menu: RowAction[];
} {
    const inline = actions
        .filter(
            (action) => action.destructive !== true && action.inline === true,
        )
        .slice(0, MAX_VISIBLE);
    const rest = actions.filter((action) => !inline.includes(action));

    return {
        inline,
        menu: [
            ...rest.filter((action) => action.destructive !== true),
            ...rest.filter((action) => action.destructive === true),
        ],
    };
}

export async function runRowAction(
    action: RowAction,
    ask: (
        options: ConfirmOptions,
        returnFocusTo?: HTMLElement | null,
    ) => Promise<boolean>,
    returnFocusTo?: HTMLElement | null,
): Promise<void> {
    if (!('onSelect' in action)) {
        return;
    }

    if (action.destructive === true) {
        const confirmed = await ask(
            { ...action.confirm, destructive: true },
            returnFocusTo,
        );

        if (!confirmed) {
            return;
        }
    }

    action.onSelect();
}
