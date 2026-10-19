import { trans } from 'laravel-vue-i18n';

/** A console switch: '' = the configuration decides, then on and off. */
export type TriState = '' | 'on' | 'off';

export function toTriState(value: boolean | null): TriState {
    if (value === null) {
        return '';
    }

    return value ? 'on' : 'off';
}

export function fromTriState(value: TriState): boolean | null {
    if (value === '') {
        return null;
    }

    return value === 'on';
}

/** Where the value in effect comes from — the server's `ConsoleOidcSettings::source()`. */
export function sourceText(source: string | undefined): string {
    if (source === 'database') {
        return trans('Set here');
    }

    if (source === 'environment') {
        return trans('From the configuration');
    }

    return trans('Not set');
}

/** "Name (Brand)" for a brand role, "Name (Operator)" for an operator role. */
export function roleOptionLabel(
    role: Konventix.Identity.Data.ConsoleOidcRoleOptionData,
): string {
    return `${role.name} (${role.brandName ?? trans('Operator')})`;
}
