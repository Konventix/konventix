import { getState, putState } from './store';

export type FeedbackKind = 'accept' | 'refuse';

export function feedbackPlan(
    kind: FeedbackKind,
    soundOn: boolean,
): { tones: number[]; vibrate: number | number[] } {
    return kind === 'accept'
        ? { tones: soundOn ? [880] : [], vibrate: 60 }
        : { tones: soundOn ? [220, 220] : [], vibrate: [120, 80, 120] };
}

type AudioLike = {
    currentTime: number;
    state?: string;
    destination: unknown;
    createOscillator(): {
        connect(to: unknown): void;
        start(at?: number): void;
        stop(at?: number): void;
        frequency: { value: number };
        type: string;
    };
    createGain(): { connect(to: unknown): void; gain: { value: number } };
};

type Env = {
    vibrate: ((pattern: number | number[]) => boolean) | undefined;
    audio: AudioLike | null;
};

let sharedAudio: AudioLike | null | undefined;

function defaultEnv(): Env {
    if (sharedAudio === undefined) {
        const Ctor = (
            globalThis as unknown as { AudioContext?: new () => AudioLike }
        ).AudioContext;

        try {
            sharedAudio = Ctor === undefined ? null : new Ctor();
        } catch {
            sharedAudio = null;
        }
    }

    return {
        vibrate:
            typeof navigator !== 'undefined' && 'vibrate' in navigator
                ? navigator.vibrate.bind(navigator)
                : undefined,
        audio: sharedAudio,
    };
}

/** Beep and buzz for one verdict. Every failure is swallowed: feedback is a courtesy. */
export function playFeedback(
    kind: FeedbackKind,
    soundOn: boolean,
    env: Env = defaultEnv(),
): void {
    const plan = feedbackPlan(kind, soundOn);

    try {
        env.vibrate?.(plan.vibrate);
    } catch {
        // No vibration motor, or refused.
    }

    const audio = env.audio;

    if (audio === null || audio.state === 'suspended') {
        return;
    }

    try {
        plan.tones.forEach((frequency, index) => {
            const start = audio.currentTime + index * 0.22;
            const oscillator = audio.createOscillator();
            const gain = audio.createGain();

            oscillator.type = 'sine';
            oscillator.frequency.value = frequency;
            gain.gain.value = 0.2;
            oscillator.connect(gain);
            gain.connect(audio.destination);
            oscillator.start(start);
            oscillator.stop(start + 0.15);
        });
    } catch {
        // Autoplay policy or no audio hardware.
    }
}

/** Resume a suspended AudioContext; call from a user tap (autoplay policy). */
export function unlockAudio(audio: unknown = defaultEnv().audio): void {
    try {
        void (audio as { resume?: () => Promise<void> } | null)?.resume?.();
    } catch {
        // No audio.
    }
}

export async function getSoundEnabled(): Promise<boolean> {
    return (await getState<boolean>('sound_enabled')) ?? true;
}

export async function setSoundEnabled(on: boolean): Promise<void> {
    await putState('sound_enabled', on);
}
