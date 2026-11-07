import { trans } from 'laravel-vue-i18n';
import type { RowAction } from '@/lib/rowActions';
import { moderate } from '@/routes/admin/moderation/comments';
import { decide, post } from './moderationDecisions';
import type { ModerationRow } from './moderationDecisions';

/**
 * The actions in one queue row's menu. The two that need a reason or a field
 * choice do not decide anything themselves: they ask `openDialog` to open the
 * decision dialog on that row.
 */
export function moderationRowActions(
    row: ModerationRow,
    openDialog: (row: ModerationRow, mode: 'block' | 'reset') => void,
): RowAction[] {
    const subject = row.subjectLabel;

    if (row.kind === 'pending' && row.commentId !== null) {
        const commentId = row.commentId;

        return [
            {
                label: trans('Approve comment'),
                ariaLabel: trans('Approve comment on :subject', { subject }),
                inline: true,
                onSelect: () => post(moderate([commentId, 'approve']).url),
            },
            {
                label: trans('Remove'),
                ariaLabel: trans('Remove comment on :subject', { subject }),
                destructive: true,
                onSelect: () => post(moderate([commentId, 'remove']).url),
                confirm: {
                    title: trans('Remove this comment?'),
                    body: trans('A removed comment cannot be brought back.'),
                    confirmLabel: trans('Remove'),
                },
            },
        ];
    }

    const dismiss: RowAction = {
        label: trans('Dismiss'),
        ariaLabel: trans('Dismiss reports on :subject', { subject }),
        inline: true,
        onSelect: () => decide(row, 'dismissed', 'none'),
    };

    if (row.commentId !== null) {
        return [
            {
                label: trans('Hide'),
                ariaLabel: trans('Hide reported comment on :subject', {
                    subject,
                }),
                inline: true,
                onSelect: () => decide(row, 'upheld', 'hidden'),
            },
            dismiss,
            {
                label: trans('Remove comment'),
                ariaLabel: trans('Remove reported comment on :subject', {
                    subject,
                }),
                destructive: true,
                onSelect: () => decide(row, 'upheld', 'removed'),
                confirm: {
                    title: trans('Remove this comment?'),
                    body: trans('A removed comment cannot be brought back.'),
                    confirmLabel: trans('Remove comment'),
                },
            },
        ];
    }

    return [
        dismiss,
        {
            label: trans('Mark handled'),
            ariaLabel: trans('Mark reports on :subject as handled', {
                subject,
            }),
            onSelect: () => decide(row, 'upheld', 'none'),
        },
        ...(Object.keys(row.resettableFields).length > 0
            ? [
                  {
                      label: trans('Reset fields…'),
                      ariaLabel: trans('Reset fields on :subject', {
                          subject,
                      }),
                      onSelect: () => {
                          openDialog(row, 'reset');
                      },
                  } satisfies RowAction,
              ]
            : []),
        // A subject with its own wording (a profile is blocked, not removed)
        // asks for a reason in a dialog, which is its confirmation.
        ...(row.removable && row.removeLabel !== null
            ? [
                  {
                      label: row.removeLabel,
                      ariaLabel: trans(':action for :subject', {
                          action: row.removeLabel,
                          subject,
                      }),
                      onSelect: () => {
                          openDialog(row, 'block');
                      },
                  } satisfies RowAction,
              ]
            : row.removable
              ? [
                    {
                        label: trans('Remove :subject', { subject }),
                        destructive: true,
                        onSelect: () =>
                            decide(row, 'upheld', 'subject_removed'),
                        confirm: {
                            title: trans('Remove :subject?', { subject }),
                            body: trans(
                                'The reports are closed and the content is taken down.',
                            ),
                            confirmLabel: trans('Remove'),
                            cancelLabel: trans('Keep it'),
                        },
                    } satisfies RowAction,
                ]
              : []),
    ];
}
