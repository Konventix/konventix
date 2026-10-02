import type { Component } from 'vue';
import type { ConfirmOptions } from './confirmQueue';
import type { Href } from './tableLink';

export type RowAction =
    | {
          label: string;
          href: Href;
          icon?: Component;
          visible?: boolean;
          destructive?: false;
      }
    | {
          label: string;
          onSelect: () => void;
          icon?: Component;
          visible?: boolean;
          destructive?: false;
      }
    | {
          label: string;
          onSelect: () => void;
          icon?: Component;
          visible?: boolean;
          destructive: true;
          confirm: { title: string; body?: string; confirmLabel: string };
      };

const MAX_VISIBLE = 2;

/** D-TBL-04: ≤2 promoted non-destructive actions; destructive always in the menu, last. */
export function splitRowActions(actions: RowAction[]): {
    visible: RowAction[];
    menu: RowAction[];
} {
    const visible = actions
        .filter(
            (action) => action.destructive !== true && action.visible === true,
        )
        .slice(0, MAX_VISIBLE);
    const rest = actions.filter((action) => !visible.includes(action));

    return {
        visible,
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
