/**
 * The join password as the desk's match board shows it (#424): dots until the
 * desk asks for it, always the same number of them so the length of the
 * password is not given away.
 */
export function displayPassword(password: string, revealed: boolean): string {
    return revealed ? password : '••••••••';
}
