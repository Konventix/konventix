declare namespace Konventix {
    namespace Staffing {
        namespace Data {
            export type AssignableMemberData = {
                readonly userId: string;
                readonly displayName: string;
                readonly username: string | null;
            };
            export type CrewCellData = {
                readonly teamId: string;
                readonly function: string | null;
                readonly fromShift: boolean;
            };
            export type CrewMatrixData = {
                readonly teams: Konventix.Staffing.Data.RosterTeamData[];
                readonly members: Konventix.Staffing.Data.CrewRowData[];
                readonly seatCategories: Konventix.Staffing.Data.CrewSeatCategoryData[];
            };
            export type CrewMemberData = {
                readonly handle: string;
                readonly displayName: string;
                readonly avatarUrl: string | null;
                readonly onDutyNow: boolean;
            };
            export type CrewRowData = {
                readonly id: string;
                readonly userId: string;
                readonly displayName: string;
                readonly username: string | null;
                readonly addedManually: boolean;
                readonly shiftCount: number;
                readonly cells: Konventix.Staffing.Data.CrewCellData[];
                readonly seatResourceTypeId: string | null;
            };
            export type CrewSeatCategoryData = {
                readonly id: string;
                readonly name: string;
            };
            export type CrewSectionData = {
                readonly teams: Konventix.Staffing.Data.CrewTeamData[];
            };
            export type CrewTeamData = {
                readonly name: string | null;
                readonly area: string | null;
                readonly memberCount: number;
                readonly members: Konventix.Staffing.Data.CrewMemberData[];
            };
            export type RosterAssignmentData = {
                readonly id: string;
                readonly userId: string;
                readonly displayName: string | null;
                readonly username: string | null;
                readonly state: 'offered' | 'accepted';
                readonly mine: boolean;
                readonly assignedByName: string | null;
            };
            export type RosterData = {
                readonly event: Konventix.Staffing.Data.RosterEventData;
                readonly teams: Konventix.Staffing.Data.RosterTeamData[];
                readonly shifts: Konventix.Staffing.Data.RosterShiftData[];
                readonly summary: Konventix.Staffing.Data.RosterSummaryData;
                readonly can: Konventix.Staffing.Data.RosterPermissionsData;
                readonly viewerUserId: string;
            };
            export type RosterDayData = {
                readonly dayId: string;
                readonly date: string;
                readonly label: string | null;
            };
            export type RosterEventData = {
                readonly id: string;
                readonly name: string | null;
                readonly slug: string | null;
                readonly timezone: string;
                readonly days: Konventix.Staffing.Data.RosterDayData[];
            };
            export type RosterNextShiftData = {
                readonly title: string;
                readonly teamName: string;
                readonly startsAt: string;
            };
            export type RosterPermissionsData = {
                readonly manageTeams: boolean;
                readonly manageShifts: boolean;
                readonly manageShiftRoles: boolean;
                readonly manageAssignments: boolean;
                readonly claimOwnShifts: boolean;
            };
            export type RosterRoleData = {
                readonly id: string;
                readonly name: string;
                readonly admissionRole: string;
                readonly requiredHeadcount: number;
                readonly assignments: Konventix.Staffing.Data.RosterAssignmentData[];
            };
            export type RosterShiftData = {
                readonly id: string;
                readonly teamId: string;
                readonly title: string;
                readonly startsAt: string;
                readonly endsAt: string;
                readonly dayId: string | null;
                readonly state: 'draft' | 'published' | 'cancelled';
                readonly version: number;
                readonly filled: number;
                readonly required: number;
                readonly coverage:
                    'full' | 'pending' | 'gap' | 'draft' | 'cancelled';
                readonly roles: Konventix.Staffing.Data.RosterRoleData[];
            };
            export type RosterSummaryData = {
                readonly publishedShifts: number;
                readonly filled: number;
                readonly required: number;
                readonly openOffers: number;
                readonly nextShift: Konventix.Staffing.Data.RosterNextShiftData | null;
            };
            export type RosterTeamData = {
                readonly id: string;
                readonly name: string;
                readonly area: string | null;
                readonly requiresApproval: boolean;
                readonly shiftCount: number;
                readonly crewCount: number;
            };
            export type ShiftInput = {
                readonly teamId: string;
                readonly title: string;
                readonly startsAt: string;
                readonly endsAt: string;
                readonly roles: Konventix.Staffing.Data.ShiftRoleInput[];
            };
            export type ShiftRoleInput = {
                readonly id: string | null;
                readonly name: string;
                readonly requiredHeadcount: number;
                readonly admissionRole: string;
            };
            export type StaffingEventCardData = {
                readonly eventId: string;
                readonly name: string | null;
                readonly startsAt: string | null;
                readonly brandName: string | null;
                readonly teams: number;
                readonly shifts: number;
            };
            export type TeamInput = {
                readonly name: string;
                readonly area: string | null;
                readonly requiresApproval: boolean;
            };
        }
        namespace Enums {
            export type AssignmentState =
                | 'offered'
                | 'accepted'
                | 'declined'
                | 'released'
                | 'completed'
                | 'no_show';
            export type Permission =
                | 'staffing.view-roster'
                | 'staffing.manage-teams'
                | 'staffing.manage-shift-roles'
                | 'staffing.manage-shifts'
                | 'staffing.manage-assignments'
                | 'staffing.claim-own-shifts';
        }
    }
}
