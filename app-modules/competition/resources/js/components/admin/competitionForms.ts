// local-type: form state of the competition edit form, shared by its page and cards
export type CompetitionEditFields = {
    eventId: string;
    disciplineId: string;
    name: string;
    slug: string;
    description: string;
    rules: string;
    maxEntrants: number | null;
    signupOpensAt: string;
    signupClosesAt: string;
    startsAt: string;
    mustFinishBy: string;
    priority: Konventix.Competition.Enums.CompetitionPriority;
    stageName: string;
    stageFormat: string;
    stageSettings: Konventix.Competition.Data.CompetitionData['stageSettings'];
    checkInMode: Konventix.Competition.Enums.CheckInMode;
    checkInOpensMinutesBefore: number;
    requiresEventCheckIn: boolean;
    resultSubmissionMode: Konventix.Competition.Enums.ResultSubmissionMode;
    proofPolicy: Konventix.Competition.Enums.ProofPolicy;
    gameServerResults: string | null;
    gameServerConfirmMinutes: number;
};

// local-type: form state of the competition create form, shared by its page and cards
export type CompetitionCreateFields = {
    brand_id: string;
    eventId: string;
    disciplineId: string;
    name: string;
    slug: string;
    description: string | null;
    rules: string | null;
    maxEntrants: number | null;
    signupOpensAt: string;
    signupClosesAt: string;
    startsAt: string;
    stageName: string;
    stageFormat: string;
    stageSettings: Konventix.Competition.Data.CompetitionData['stageSettings'];
    checkInMode: string;
    checkInOpensMinutesBefore: number;
    requiresEventCheckIn: boolean;
    resultSubmissionMode: string;
    proofPolicy: string;
};
