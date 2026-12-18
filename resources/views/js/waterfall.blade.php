/**
 * The bar of each timeline entry: its own measured duration against one common scale, drawn from
 * the left edge. Telescope stores times to the second, so there are no real start offsets to draw;
 * the bars say how long each entry took, in the order entries are listed, and nothing about when.
 * No positions are inferred and no durations are added up.
 *
 * `state` tells a duration that was not measured ("missing": nothing is drawn) from one that was
 * measured as zero ("zero": a hairline). Plain JavaScript on purpose: tests load this file as it is.
 *
 * @param {Array<{uuid: string, duration_own_ms: ?number}>} entries
 * @param {?string} primaryUuid  The request, command or job itself: its time is the scale, not a bar.
 * @param {?number} measuredMs   The primary entry's measured duration; null when it was not measured.
 * @returns {Record<string, {state: 'missing'|'zero'|'timed', width: number}>}
 */
function lensTimelineBars(entries, primaryUuid, measuredMs) {
    const list = (entries || []).filter((e) => e.uuid !== primaryUuid);
    const own  = (e) => (e.duration_own_ms === null || e.duration_own_ms === undefined || Number.isNaN(Number(e.duration_own_ms)) ? null : Math.max(0, Number(e.duration_own_ms)));

    // The measured request time when there is one; otherwise the longest entry, so the longest bar fills the lane.
    let scale = Number(measuredMs) > 0 ? Number(measuredMs) : 0;
    for (const e of list) scale = Math.max(scale, own(e) ?? 0);

    const bars = {};
    for (const e of list) {
        const ms = own(e);
        if (ms === null) bars[e.uuid] = { state: 'missing', width: 0 };
        else if (ms === 0 || scale === 0) bars[e.uuid] = { state: 'zero', width: 0.6 };
        else bars[e.uuid] = { state: 'timed', width: Number(Math.min(100, Math.max(0.6, ms / scale * 100)).toFixed(2)) };
    }

    return bars;
}
