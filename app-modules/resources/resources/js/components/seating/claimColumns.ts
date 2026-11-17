import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { col } from '@/components/admin/data-table';
import { personLabel } from '@/lib/personLabel';

type ClaimRow = Konventix.Resources.Data.UnplacedClaimRowData;

/**
 * The columns of the "Without a seat" table (#279), with the person's
 * username beside the name (#788). The page owns the dialogs, so it hands in
 * what a row action opens. Lives here, not in the page, to keep the page under
 * its line budget.
 */
export function claimColumns(options: {
    canPlace: boolean;
    openMove: (claim: ClaimRow) => void;
    openDialog: (claim: ClaimRow) => void;
}): ColumnDef<ClaimRow>[] {
    return [
        col.primary<ClaimRow>('registrantName', {
            label: trans('Person'),
            href: (claim) => claim.registrationUrl,
            text: (claim) => claim.registrantName ?? '—',
            sub: (claim) =>
                [
                    personLabel(null, claim.registrantUsername),
                    claim.partial ? trans('partial') : null,
                ]
                    .filter(Boolean)
                    .join(' · ') || null,
        }),
        col.text<ClaimRow>('categoryNames', {
            label: trans('Categories'),
            muted: true,
            text: (claim) => claim.categoryNames.join(', '),
        }),
        col.number<ClaimRow>('quantity', { label: trans('Seats') }),
        col.badge<ClaimRow>('seatingMode', {
            label: trans('Mode'),
            variant: () => 'outline',
            text: (claim) =>
                claim.seatingMode === 'pick'
                    ? trans('Picks their own')
                    : trans('Organiser assigns'),
        }),
        col.date<ClaimRow>('createdAt', {
            label: trans('Since'),
            style: 'date',
        }),
        col.actions<ClaimRow>(
            (claim) =>
                options.canPlace && claim.isRowTicket
                    ? [
                          {
                              label: trans('Move row'),
                              ariaLabel: trans('Move :row to another row', {
                                  row:
                                      claim.registrantName ??
                                      claim.registrationId,
                              }),
                              inline: true,
                              onSelect: () => options.openMove(claim),
                          },
                      ]
                    : options.canPlace
                      ? [
                            {
                                label: trans('Assign seat'),
                                ariaLabel: trans('Assign seats for :name', {
                                    name:
                                        claim.registrantName ??
                                        claim.registrationId,
                                }),
                                inline: true,
                                onSelect: () => options.openDialog(claim),
                            },
                        ]
                      : [],
            { label: (claim) => claim.registrantName ?? claim.registrationId },
        ),
    ];
}
