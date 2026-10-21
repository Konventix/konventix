import { trans } from 'laravel-vue-i18n';

type SignupState = Konventix.Competition.Enums.SignupState;

/**
 * The words the page-builder blocks print for a competition's signup state
 * (D-CMP-46, `SignupState`). Looked up when asked for, never at import time:
 * the catalog is loaded after the modules are imported. An unknown value falls
 * through as itself, so a case added on the server is visible before it is
 * named here.
 */
export function signupStateLabel(state: SignupState): string {
    const labels: Record<SignupState, string> = {
        upcoming: trans('Signup not open yet'),
        open: trans('Signup open'),
        full: trans('Full'),
        closed: trans('Signup closed'),
        running: trans('Running'),
        finished: trans('Finished'),
        cancelled: trans('Called off'),
    };

    return labels[state] ?? state;
}

/**
 * The semantic text colour of a state's chip. Colour never carries the state
 * alone: the label is always printed beside it.
 */
export function signupStateTone(state: SignupState): string {
    switch (state) {
        case 'open':
        case 'running':
            return 'text-success';
        case 'full':
            return 'text-warning';
        case 'cancelled':
            return 'text-danger';
        default:
            return 'text-text-muted';
    }
}

/**
 * The call to action of a competition's card: "sign up" only while a person
 * can; every other state points at the page without promising anything. There
 * is no waiting list to offer (D-CMP-38).
 */
export function signupCallToAction(state: SignupState): string {
    return state === 'open'
        ? trans('Sign up for this tournament')
        : trans('To the tournament');
}

/**
 * Whether a competition's signup is still running down — the states a
 * "closes at" line and a countdown make sense in.
 */
export function signupIsRunning(state: SignupState): boolean {
    return state === 'open' || state === 'full';
}
