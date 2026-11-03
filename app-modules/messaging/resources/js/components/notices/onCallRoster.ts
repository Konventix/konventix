/**
 * Pure helpers behind the on-call roster page (#649 AP6, D-NTF-10). The
 * weekly pattern is saved as a whole list of slots: a slot is a weekday
 * (ISO, 1 = Monday), a start and an end on the roster's clock and the people
 * in it. An end at or before the start runs past midnight into the next day.
 * `key` only keeps Vue's list identity stable.
 */
export type SlotDraft = {
    key: string;
    weekday: number;
    startsAt: string;
    endsAt: string;
    userIds: string[];
};

export type PatternPayload = {
    slots: {
        weekday: number;
        startsAt: string;
        endsAt: string;
        userIds: string[];
    }[];
};

export const WEEKDAYS: readonly number[] = [1, 2, 3, 4, 5, 6, 7];

/** English keys of the weekdays, translated where they are shown. */
export const WEEKDAY_NAMES: Record<number, string> = {
    1: 'Monday',
    2: 'Tuesday',
    3: 'Wednesday',
    4: 'Thursday',
    5: 'Friday',
    6: 'Saturday',
    7: 'Sunday',
};

export function draftSlots(
    slots: readonly Konventix.Messaging.Data.OnCallSlotData[],
): SlotDraft[] {
    return slots.map((slot) => ({
        key: crypto.randomUUID(),
        weekday: slot.weekday,
        startsAt: slot.startsAt,
        endsAt: slot.endsAt,
        userIds: slot.members.map((member) => member.id),
    }));
}

/** A new slot for a weekday: the evening shift, the most common gap. */
export function addSlot(
    slots: readonly SlotDraft[],
    weekday: number,
): SlotDraft[] {
    return [
        ...slots,
        {
            key: crypto.randomUUID(),
            weekday,
            startsAt: '18:00',
            endsAt: '08:00',
            userIds: [],
        },
    ];
}

export function removeSlot(
    slots: readonly SlotDraft[],
    key: string,
): SlotDraft[] {
    return slots.filter((slot) => slot.key !== key);
}

export function addPerson(
    slots: readonly SlotDraft[],
    key: string,
    userId: string,
): SlotDraft[] {
    return slots.map((slot) =>
        slot.key === key && !slot.userIds.includes(userId)
            ? { ...slot, userIds: [...slot.userIds, userId] }
            : slot,
    );
}

export function removePerson(
    slots: readonly SlotDraft[],
    key: string,
    userId: string,
): SlotDraft[] {
    return slots.map((slot) =>
        slot.key === key
            ? {
                  ...slot,
                  userIds: slot.userIds.filter((id) => id !== userId),
              }
            : slot,
    );
}

/** Slots starting on a weekday, in start order, with their index in the whole list. */
export function slotsOfDay(
    slots: readonly SlotDraft[],
    weekday: number,
): { slot: SlotDraft; index: number }[] {
    return slots
        .map((slot, index) => ({ slot, index }))
        .filter(({ slot }) => slot.weekday === weekday)
        .sort((a, b) => a.slot.startsAt.localeCompare(b.slot.startsAt));
}

/** True while the slot's end falls on the next day (end at or before start). */
export function crossesMidnight(slot: {
    startsAt: string;
    endsAt: string;
}): boolean {
    return slot.endsAt <= slot.startsAt;
}

export function toPayload(slots: readonly SlotDraft[]): PatternPayload {
    return {
        slots: slots.map((slot) => ({
            weekday: slot.weekday,
            startsAt: slot.startsAt,
            endsAt: slot.endsAt,
            userIds: [...slot.userIds],
        })),
    };
}

/** The first error for a slot field, or for its people (`slots.N.userIds.M`). */
export function slotError(
    errors: Record<string, string | undefined>,
    index: number,
    field: 'weekday' | 'startsAt' | 'endsAt' | 'userIds',
): string | undefined {
    const key = `slots.${index}.${field}`;

    if (errors[key] !== undefined) {
        return errors[key];
    }

    return Object.entries(errors).find(([name]) =>
        name.startsWith(`${key}.`),
    )?.[1];
}
