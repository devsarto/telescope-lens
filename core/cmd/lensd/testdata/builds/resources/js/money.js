const pattern = /^["'`}{\/]*(\d+)(?:[.,](\d\d))?$/;

export function readTotal(text) {
    const found = pattern.exec(text);
    if (!found) {
        throw new SyntaxError(`not an amount: ${text}`);
    }
    return Number(found[1]) * 100 + Number(found[2] ?? 0);
}
