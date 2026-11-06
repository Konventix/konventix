declare namespace Konventix {
    namespace Agenda {
        namespace Data {
            export type AgendaEditorItemData = {
                readonly id: string | null;
                readonly title: string;
                readonly description: string | null;
                readonly trackId: string | null;
                readonly locationId: string | null;
                readonly locationNote: string | null;
                readonly speaker: string | null;
                readonly startsAt: string | null;
                readonly endsAt: string | null;
                readonly competitionPause: string | null;
                readonly competitionPauseFactor: number | null;
                readonly state: Konventix.Agenda.Enums.ItemState;
                readonly cancelledReason: string | null;
            };
            export type AgendaItemData = {
                readonly id: string | null;
                readonly title: string;
                readonly description: string | null;
                readonly trackId: string | null;
                readonly locationId: string | null;
                readonly locationNote: string | null;
                readonly speaker: string | null;
                readonly startsAt: string | null;
                readonly endsAt: string | null;
                readonly competitionPause: string | null;
                readonly competitionPauseFactor: number | null;
            };
            export type CompetitionEntryData = {
                readonly competitionId: string;
                readonly trackId: string | null;
                readonly position: number;
            };
            export type CompetitionSelectionRowData = {
                readonly competitionId: string;
                readonly name: string;
                readonly startsAt: string | null;
                readonly cancelled: boolean;
                readonly withdrawn: boolean;
                readonly selected: boolean;
                readonly trackId: string | null;
                readonly position: number;
            };
            export type LocationData = {
                readonly id: string | null;
                readonly name: string;
                readonly venueId: string | null;
                readonly position: number;
            };
            export type NowNextCardData = {
                readonly now: Konventix.Agenda.Data.ProgrammeCellData | null;
                readonly next: Konventix.Agenda.Data.ProgrammeCellData | null;
                readonly programmeUrl: string;
            };
            export type ProgrammeCellData = {
                readonly itemId: string;
                readonly title: string;
                readonly speaker: string | null;
                readonly location: string | null;
                readonly startsAt: string | null;
                readonly endsAt: string | null;
                readonly rowSpan: number;
                readonly cancelled: boolean;
                readonly cancelledReason: string | null;
                readonly kind: Konventix.Agenda.Enums.ProgrammeEntryKind;
                readonly url: string | null;
            };
            export type ProgrammeDayData = {
                readonly dayId: string;
                readonly label: string;
                readonly date: string;
                readonly trackNames: string[];
                readonly rows: Konventix.Agenda.Data.ProgrammeRowData[];
                readonly untracked: Konventix.Agenda.Data.ProgrammeCellData[];
            };
            export type ProgrammeRowData = {
                readonly time: string;
                readonly cells: Konventix.Agenda.Data.ProgrammeCellData[][];
            };
            export type TrackData = {
                readonly id: string | null;
                readonly name: string;
                readonly position: number;
            };
        }
        namespace Enums {
            export type CompetitionBlockState = 'published' | 'cancelled';
            export type CompetitionPauseFlag = 'stop' | 'slow';
            export type ItemState = 'draft' | 'published' | 'cancelled';
            export type Permission = 'agenda.manage-agenda';
            export type ProgrammeEntryKind = 'item' | 'competition';
        }
    }
}
