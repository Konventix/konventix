export type PushState = 'up' | 'down';

/**
 * What the board's header says about the live ping (#374, D-RVB-06): "Live"
 * only while the socket is connected *and* the board channel is subscribed.
 * A dropped connection does not fire the channel's error callback, so the
 * connection state is read on its own; a refused subscription keeps it down
 * however healthy the socket is. `connection` is laravel-echo's
 * `ConnectionStatus` ('connected' | 'connecting' | 'reconnecting' |
 * 'disconnected' | 'failed'), taken as a string so this stays free of the
 * library for the node-only test run.
 */
export function pushState(subscribed: boolean, connection: string): PushState {
    return subscribed && connection === 'connected' ? 'up' : 'down';
}
