// Says where places of a script came from, with a decoder and a parser that are not ours: for builds_test.go.
// node expect.mjs <script> <how many places> prints a JSON list of {line, column, source, toLine, toColumn, inBody, name}:
// columns from 0, name is the real name of the function around the place, or empty. inBody is false among the parameters
// of a function, where the two do not need to agree.
import { readFileSync } from 'node:fs';
import { TraceMap, originalPositionFor, sourceContentFor, traceSegment } from '@jridgewell/trace-mapping';
import { parse } from 'acorn';

const [, , file, count] = process.argv;
const script = readFileSync(file, 'utf8');
const map = new TraceMap(readFileSync(`${file}.map`, 'utf8'));

const functions = []; // {from, body, to, name}
function nameOf(node, parent) {
    if (node.id) return node.id;
    if (parent.type === 'VariableDeclarator' && parent.id.type === 'Identifier') return parent.id;
    if (parent.type === 'AssignmentExpression' && parent.operator === '=' && parent.right === node) {
        if (parent.left.type === 'Identifier') return parent.left;
        if (parent.left.type === 'MemberExpression' && !parent.left.computed) return parent.left.property;
    }
    if (parent.type === 'AssignmentPattern' && parent.left.type === 'Identifier') return parent.left;
    if (['Property', 'MethodDefinition', 'PropertyDefinition'].includes(parent.type) && parent.value === node && !parent.computed && parent.key.type !== 'Literal') return parent.key;
    return null;
}
function walk(node, parent) {
    if (/Function/.test(node.type)) {
        const isMethod = parent.type === 'MethodDefinition' || parent.method || parent.kind === 'get' || parent.kind === 'set';
        functions.push({ from: isMethod ? parent.start : node.start, body: node.body.start, to: node.end, name: nameOf(node, parent)?.start ?? null });
    }
    if (node.type === 'ClassBody') functions.push({ from: node.start, body: node.start, to: node.end, name: null });
    for (const value of Object.values(node)) {
        for (const child of Array.isArray(value) ? value : [value]) {
            if (child && typeof child.type === 'string') walk(child, node);
        }
    }
}
const tree = parse(script, { ecmaVersion: 'latest', sourceType: 'module' });
walk(tree, tree);
functions.sort((a, b) => a.from - b.from || b.to - a.to);

const starts = [0];
for (let i = 0; i < script.length; i++) if (script[i] === '\n') starts.push(i + 1);
function placeOf(at) {
    let line = starts.length - 1;
    while (starts[line] > at) line--;
    return [line, at - starts[line]];
}

// realName is empty when the text of the function came from elsewhere than its name.
function realName(around, place) {
    if (!around || around.name === null || place.source === null) return '';
    const [line, column] = placeOf(around.name);
    const segment = traceSegment(map, line, column);
    if (!segment || segment[0] !== column || segment.length === 1) return '';
    const [, source, toLine, toColumn, name] = segment;
    if (map.resolvedSources[source] !== place.source || toLine + 1 > place.line) return '';
    if (name !== undefined) return map.names[name];
    const text = sourceContentFor(map, map.sources[source]).split('\n')[toLine]?.slice(toColumn);
    return /^#?[\p{L}$_][\p{L}\p{N}$_]*/u.exec(text)?.[0] ?? '';
}

const places = [];
const step = Math.max(1, script.length / count);
for (let n = 0; n * step < script.length; n++) {
    const at = Math.floor(n * step);
    if (script[at] === '\n') continue;
    const [line, column] = placeOf(at);
    const found = originalPositionFor(map, { line: line + 1, column });
    const around = functions.filter((f) => f.from <= at && at < f.to).pop();
    const one = { line, column, source: found.source, toLine: found.line, toColumn: found.column };
    one.inBody = !around || at >= around.body;
    one.name = realName(around, found);
    places.push(one);
}
console.log(JSON.stringify(places));
