/*
 * A vonalkódolvasó billentyűzetként ír: gyors karaktersorozat, a végén Enter. Ez a modul különbözteti meg a szándékos
 * billentyűtől, hogy egy szkennelés ne nyomhassa meg egy nyitott ablak gombját.
 */

/** Ennél hosszabb szünet után a következő billentyű már nem ugyanannak a szkennelésnek a része. */
export const SCAN_GAP_MS = 300;

let lastCharacterAt = -Infinity;
/** Igaz: az ablak szkennelés közben nyílt meg, a kód maradéka a mezőibe sem kerülhet. */
let isDroppingTail = false;
let hasDroppedSpace = false;

/** @returns {'character'|'enter'|null} */
export function scanKey(event) {
    if (event.isComposing) {
        return null;
    }
    if (event.key === 'Enter') {
        return 'enter';
    }
    const isShortcut = (event.ctrlKey || event.altKey || event.metaKey) && !event.getModifierState('AltGraph');
    return event.key.length === 1 && !isShortcut ? 'character' : null;
}

/** Olyan elem, amely maga fogadja a begépelt karaktereket. */
export function isTextField(element) {
    return element instanceof HTMLElement && element.matches(
        'input:not([type="checkbox"], [type="radio"], [type="button"], [type="submit"]), textarea, select, [contenteditable]',
    );
}

/** Egy szkennelés billentyűjének elnyelése: a fókuszált gombot sem nyomhatja meg. */
export function dropKey(event) {
    event.preventDefault();
    event.stopPropagation();
    hasDroppedSpace ||= event.key === ' ';
}

/** Ablak megnyitásakor hívandó: ha éppen szkennelnek, a kód vége elvész. */
export function dropScanTail() {
    isDroppingTail = performance.now() - lastCharacterAt < SCAN_GAP_MS;
}

// A stopPropagation a window többi figyelőjét nem érinti: a mobile/scan.js is látja az ablakban elnyelt karaktereket.
addEventListener('keydown', (event) => {
    const kind = scanKey(event);
    const isContinued = event.timeStamp - lastCharacterAt < SCAN_GAP_MS;
    isDroppingTail &&= isContinued;
    if (kind === null) {
        if (event.key === 'Tab') {
            lastCharacterAt = -Infinity;
        }
        return;
    }
    // Magában álló szóköz vagy Enter szándékos: így kezelhető a gomb billentyűzettel.
    const isDropped = document.querySelector('dialog[open]') !== null
        && (isDroppingTail || (!isTextField(event.target) && (isContinued || (kind === 'character' && event.key !== ' '))));
    if (isDropped) {
        dropKey(event);
    }
    if (kind === 'enter') {
        lastCharacterAt = -Infinity;
        isDroppingTail = false;
    } else if (isDropped || event.key !== ' ' || isTextField(event.target)) {
        lastCharacterAt = event.timeStamp;
    }
}, { capture: true });

// A gombot a szóköz felengedése nyomja meg.
addEventListener('keyup', (event) => {
    if (event.key === ' ' && hasDroppedSpace) {
        hasDroppedSpace = false;
        event.preventDefault();
        event.stopPropagation();
    }
}, { capture: true });
