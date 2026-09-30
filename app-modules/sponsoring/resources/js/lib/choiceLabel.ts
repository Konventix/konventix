import { trans } from 'laravel-vue-i18n';

/**
 * How a sponsor reads in a block editor's select and list: the name, with
 * "(Inactive)" appended when the sponsor is deactivated, so an operator can
 * tell why a block would render nothing.
 */
export function choiceLabel(choice: { name: string; active: boolean }): string {
    return choice.active
        ? choice.name
        : `${choice.name} (${trans('Inactive')})`;
}
