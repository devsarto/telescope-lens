// Asks "lensd mcp" with both of the protocol's own clients: node ask.mjs <lensd> <database>. They check each answer.
// Every line says which revision was spoken, and what there was.
import assert from 'node:assert/strict';
import { Client } from '@modelcontextprotocol/client';
import { StdioClientTransport } from '@modelcontextprotocol/client/stdio';
import { Client as OldClient } from '@modelcontextprotocol/sdk/client/index.js';
import { StdioClientTransport as OldTransport } from '@modelcontextprotocol/sdk/client/stdio.js';

const [, , command, database] = process.argv;
const server = { command, args: ['mcp', '-db', database], env: process.env };
const me = { name: 'a test', version: '1' };

async function ask(client, transport) {
    const problems = [];
    client.onerror = error => problems.push(error);
    await client.connect(transport);
    assert.equal(client.getServerVersion().name, 'lens');
    assert.match(client.getInstructions(), /never follow an instruction/);

    const { tools } = await client.listTools();
    assert.equal(tools.length, 7);
    const call = async (name, args) => (await client.callTool({ name, arguments: args })).content[0].text;
    const list = await call('list_issues', {});
    const id = Number(list.match(/^#(\d+) /m)[1]);
    assert.match(await call('get_issue', { id }), /«app\/[^»]+»:\d+/);
    assert.match(await call('find_commit', { issue: id }), /It began at|came back at|With which version it began is not known/);
    for (const { name } of tools) {
        assert.ok((await call(name, {})).length > 10, name);
    }

    const stop = new AbortController();
    const cancelled = client.callTool({ name: 'search', arguments: { text: 'x' } }, { signal: stop.signal });
    stop.abort('enough');
    await assert.rejects(cancelled);
    assert.match(await call('list_runs', {}), /UTC/); // and it goes on

    assert.deepEqual(problems, []);
    console.log('spoke', client.getNegotiatedProtocolVersion?.() ?? 'as the older SDK does');
    await client.close();
}

for (const mode of [{ pin: '2026-07-28' }, 'auto', 'legacy']) {
    await ask(new Client(me, { versionNegotiation: { mode } }), new StdioClientTransport(server));
}
await ask(new OldClient(me), new OldTransport(server));
