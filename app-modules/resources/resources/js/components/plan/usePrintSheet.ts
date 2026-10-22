import { onBeforeUnmount, onMounted } from 'vue';

/**
 * What the beamer page does to the browser's print (D-RES-06: browser print,
 * no server-side PDF): lets the paper be as wide as the user's paper is but
 * always landscape — a plan is wider than it is tall — and prints in the
 * light theme.
 *
 * `@page` is global, so the rule is a `<style>` this page adds when it mounts
 * and removes when it goes: printing another console page later must not come
 * out landscape because the plan view was open once. The dark theme is a
 * class on `<html>` and its text colours are light, which on white paper with
 * backgrounds off would print as nothing: `beforeprint` takes the class off
 * and `afterprint` puts it back (`onPrint` runs first, for whoever needs the
 * moment — the page stamps the print time on the sheet).
 *
 * Browser only: nothing happens on the server, and every listener goes with
 * the component.
 */
export function usePrintSheet(onPrint?: () => void): void {
    let style: HTMLStyleElement | null = null;
    let wasDark = false;

    function beforePrint(): void {
        onPrint?.();
        wasDark = document.documentElement.classList.contains('dark');
        document.documentElement.classList.remove('dark');
    }

    function afterPrint(): void {
        if (wasDark) {
            document.documentElement.classList.add('dark');
        }

        wasDark = false;
    }

    onMounted(() => {
        style = document.createElement('style');
        style.dataset.planPrintSheet = '';
        style.textContent =
            '@media print { @page { size: landscape; margin: 10mm; } }';
        document.head.appendChild(style);

        window.addEventListener('beforeprint', beforePrint);
        window.addEventListener('afterprint', afterPrint);
    });

    onBeforeUnmount(() => {
        window.removeEventListener('beforeprint', beforePrint);
        window.removeEventListener('afterprint', afterPrint);
        afterPrint();
        style?.remove();
        style = null;
    });
}
