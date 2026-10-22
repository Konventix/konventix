import { computed } from 'vue';
import { operatorFields } from './nameTag';
import type { DoorLists } from './useDoorLists';
import type { ScanPipeline } from './useScanPipeline';

/**
 * The door's pickup mode (ADR-0087 point 6): whether this device offers it
 * (its checkpoint is a pickup point, as the delta says) and opening and
 * closing the sheet. The sheet itself holds the order while it is on screen
 * and nothing else does: nothing here reads or writes a store, and a reset or
 * a wipe closes the sheet with the rest of the pipeline's transient state
 * (`resetTransient`). Online only: there is no queue for handovers.
 */
export function useDoorPickup(pipeline: ScanPipeline, lists: DoorLists) {
    /** The name tag as it is now, sent with every lookup and handover. */
    const operatorTag = computed(() => operatorFields(lists.nameTag.value));

    /** The "Pickup" button: the sheet opens with an empty code field. */
    function openPickup(): void {
        if (!pipeline.handsOverPickups.value) {
            return;
        }

        pipeline.pickupScan.value = null;
        // Set before the sheet mounts and takes focus, so the wedge input does
        // not pull it back.
        pipeline.pickupOpen.value = true;
    }

    function closePickup(): void {
        pipeline.pickupOpen.value = false;
        pipeline.pickupScan.value = null;
    }

    return {
        handsOverPickups: pipeline.handsOverPickups,
        operatorTag,
        openPickup,
        closePickup,
    };
}

export type DoorPickup = ReturnType<typeof useDoorPickup>;
