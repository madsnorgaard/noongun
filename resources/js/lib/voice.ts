/**
 * Every line of the interface that speaks of the gun, in one place. Where
 * these may stand and where they may not is in docs/design.md, under "The
 * noon gun".
 */
export const voice = {
    /** The choice next to a time field that sets it to the next 12:00. */
    atNoon: 'At noon',
    /** The working list of the queue with nothing in it. */
    emptyQueue: 'Nothing loaded. The gun stays quiet.',
    /** The history of the queue with nothing in it. */
    emptyHistory: 'Nothing fired yet.',
    /** Said after the plain sentence about an attempt that is tried again. */
    secondGun: 'The second gun is loaded.',
    /** The figure on the dashboard, and what stands there without one. */
    misfireLabel: 'Days since the last misfire',
    noMisfire: 'No misfire on record.',
    /** The page for an address that leads nowhere. */
    notFound: 'Nothing on this hill.',
    /**
     * Starts the line of a text that is on its platform. The page adds the
     * time and the day it went out: "Fired at 12:00 on Wed 25 Nov 2026."
     */
    firedAt: 'Fired at',
    /** While another version of a text is being written. */
    reloading: 'Reloading.',
    /** Next to a proposed rewrite, beside the two plain buttons. */
    secondShot: 'Second shot. Keep the one that lands.',
} as const;

/**
 * The time field set to twelve: on the day it holds, or on the next day
 * that still has a noon ahead when it holds none or that noon has passed.
 * Both values are wall-clock times of the workspace ("2026-11-25T12:00"),
 * which compare as text.
 */
export function atNoon(current: string, nextNoon: string): string {
    const chosen = /^\d{4}-\d{2}-\d{2}/.exec(current)?.[0];

    if (chosen === undefined) {
        return nextNoon;
    }

    const noon = `${chosen}T12:00`;

    return noon > nextNoon ? noon : nextNoon;
}
