import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { h } from 'vue';
import { col } from '@/components/admin/data-table';
import { formatDateTime } from '@/lib/datetime';

/**
 * Two columns of the catalogue servers list, kept out of the page so it stays
 * under the ratchet's line limit (#746).
 */
type ServerRow = Konventix.GameOps.Data.StaticServerRowData;

/**
 * What players need beside what the server says it runs (D-GOP-26). A
 * Minecraft server that reports another version than a specific one is
 * flagged; CS2 reports a build, so it is never compared.
 */
export function clientVersionColumn(): ColumnDef<ServerRow> {
    return col.custom<ServerRow>('effectiveClientVersion', {
        label: trans('Client version'),
        cell: (row) => {
            const reported =
                row.status?.online === true ? row.status.version : null;

            return h('span', { class: 'flex flex-col text-sm' }, [
                h(
                    'span',
                    { class: 'text-text' },
                    row.effectiveClientVersion ?? trans('Latest'),
                ),
                reported
                    ? h(
                          'span',
                          {
                              class: row.versionMismatch
                                  ? 'text-warning'
                                  : 'text-text-muted',
                              'data-test': row.versionMismatch
                                  ? 'version-mismatch'
                                  : undefined,
                          },
                          row.versionMismatch
                              ? trans('Reports :version, which differs', {
                                    version: reported,
                                })
                              : trans('Reports :version', {
                                    version: reported,
                                }),
                      )
                    : null,
            ]);
        },
    });
}

/** When a Minecraft server's chat plugin last delivered a line. */
export function chatLastLineColumn(): ColumnDef<ServerRow> {
    return col.text<ServerRow>('chatLastLineAt', {
        label: trans('Last chat line'),
        muted: true,
        text: (row) =>
            row.kind !== 'minecraft_java'
                ? '—'
                : row.chatLastLineAt !== null
                  ? formatDateTime(row.chatLastLineAt)
                  : row.chatTokenSet
                    ? trans('None yet')
                    : trans('No token'),
    });
}
