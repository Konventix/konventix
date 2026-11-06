// local-type: form state of the discipline edit form, shared by its page and cards
export type DisciplineFormFields = {
    kind: string;
    name: string;
    slug: string;
    teamSize: number;
    avgMatchMinutes: number;
    allowDraws: boolean;
    gameId: string;
    gameMode: string | null;
    mapPool: string[];
    requiresLinkedProvider: string | null;
    gameServerResults: string;
};
