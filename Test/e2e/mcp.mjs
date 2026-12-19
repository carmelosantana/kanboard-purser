// Live check of Purser's MCP tools over real HTTP: a throwaway Kanboard on loopback with McpServer 0.7.0 or later
// and this checkout mounted read-only. Made-up data only.
//
//   KB_IMAGE=<local Kanboard image> MCPSERVER=<McpServer checkout> KB_ENTRY=<suite>/testing/entrypoint-dev.sh \
//     node Test/e2e/mcp.mjs
//
// PORT picks the loopback port (default 18262). SUBNET=10.21x.y.0/24 is for hosts whose Docker address pools are used up.
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {resolve} from 'node:path';
import {setTimeout as wait} from 'node:timers/promises';

const {KB_IMAGE, MCPSERVER, KB_ENTRY, SUBNET} = process.env;
assert.ok(KB_IMAGE && MCPSERVER && KB_ENTRY, 'set KB_IMAGE, MCPSERVER and KB_ENTRY');
const PLUGIN = 'Purser', PREFIX = 'purser_';
const port = Number(process.env.PORT || 18262);
const origin = 'http://127.0.0.1:' + port;
const name = 'purser-mcp-' + process.pid;
const root = resolve(import.meta.dirname, '../..');
const SECRETS = ['kbmcp_', 'request-id-1', 'private-profile'];

const docker = (...args) => execFileSync('docker', args, {encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe']});
const php = code => execFileSync('docker', ['exec', '-i', '-u', 'nginx', name, 'php'], {
    encoding: 'utf8', input: "<?php require '/var/www/app/app/common.php'; $c = $container;\n" + code, stdio: ['pipe', 'pipe', 'inherit'],
});
let tokens;

async function post(who, path, method, params = {}) {
    const response = await fetch(origin + path, {
        method: 'POST', redirect: 'error', signal: AbortSignal.timeout(90000),
        headers: {'Content-Type': 'application/json', Authorization: 'Bearer ' + tokens[who]},
        body: JSON.stringify({jsonrpc: '2.0', id: 1, method, params}),
    });
    const text = await response.text();
    for (const secret of SECRETS) assert.ok(!text.includes(secret), `${method} ${JSON.stringify(params)} leaked ${secret}`);
    return {status: response.status, text};
}
const list = async (who, path = '/mcp/admin') => JSON.parse((await post(who, path, 'tools/list')).text).result.tools.filter(t => t.name.startsWith(PREFIX));
async function call(who, tool, args) {
    const {status, text} = await post(who, '/mcp/admin', 'tools/call', {name: tool, arguments: args});
    assert.equal(status, 200, text);
    const {result, error} = JSON.parse(text);
    if (error) return {error: error.message};
    return result.isError ? {error: result.content[0].text} : {value: JSON.parse(result.content[0].text)};
}
async function ok(tool, args, who = 'admin') {
    const {value, error} = await call(who, tool, args);
    assert.equal(error, undefined, `${tool} ${args.action}: ${error}`);
    return value;
}
async function refused(tool, args, pattern, who = 'admin') {
    const {error} = await call(who, tool, args);
    assert.match(error ?? 'it was accepted', pattern, `${tool} ${JSON.stringify(args)}`);
}
/** Kanboard's own pages, as the admin sees them. */
async function signIn() {
    let cookie = '';
    const page = async (path, init = {}) => {
        const response = await fetch(origin + path, {redirect: 'manual', ...init, headers: {...init.headers, Cookie: cookie}});
        for (const set of response.headers.getSetCookie()) cookie = set.split(';')[0];
        return response;
    };
    const csrf = (await (await page('/?controller=AuthController&action=login')).text()).match(/name="csrf_token" value="([^"]+)"/)[1];
    const login = await page('/?controller=AuthController&action=check', {method: 'POST', body: new URLSearchParams({csrf_token: csrf, username: 'admin', password: 'admin'})});
    assert.equal(login.status, 302, 'sign in');
    return async path => {
        const response = await page(path);
        assert.equal(response.status, 200, path);
        return response.text();
    };
}
/** A throwaway Kanboard on loopback with McpServer, this checkout and the fixture plugins, all read-only. */
async function start(extra = []) {
    docker('network', 'create', ...(SUBNET ? ['--subnet', SUBNET] : []), name);
    docker('run', '--pull=never', '-d', '--name', name, '--network', name, '-p', `127.0.0.1:${port}:80`, '-e', 'LOG_DRIVER=stderr',
        '-v', name + ':/var/www/app/data', '--tmpfs', '/var/www/app/plugins:mode=0777',
        '-v', resolve(MCPSERVER) + ':/var/www/app/plugins/McpServer:ro', '-v', `${root}:/var/www/app/plugins/${PLUGIN}:ro`, ...extra,
        '-v', resolve(KB_ENTRY) + ':/tmp/entry.sh:ro', '--entrypoint', '/bin/bash', KB_IMAGE, '/tmp/entry.sh');
    for (let i = 0; ; ++i) {
        const up = await fetch(origin + '/mcp/health').then(r => r.ok, () => false);
        if (up) break;
        assert.ok(i < 120, 'Kanboard did not start: ' + docker('logs', '--tail', '20', name));
        await wait(500);
    }
    tokens = JSON.parse(php(`
        $tokens = new Kanboard\\Plugin\\McpServer\\Auth\\TokenStore($c['db']);
        $member = $c['userModel']->create(['username' => 'member', 'password' => bin2hex(random_bytes(8)), 'role' => 'app-manager']);
        $c['configModel']->save(['application_url' => '${origin}/']);
        $issue = static fn (string $name, int $id, string $scope): string => $name . ':' . $tokens->issue($id, 'live', $scope, null)['token'];
        echo json_encode(['admin' => $issue('admin', 1, 'write'), 'reader' => $issue('admin', 1, 'read'), 'member' => $issue('member', $member, 'write')]);`));
}
function stop() {
    for (const args of [['rm', '-fv', name], ['volume', 'rm', name], ['network', 'rm', name]]) {
        try { docker(...args); } catch { /* not created */ }
    }
}
const SPENDING = 'purser_spending', BUDGET = 'purser_budget';
const micro = usd => Math.round(Number(usd) * 1e6);
try {
    await start();
    // Priced, unpriced and local calls this month (from its first second), and one last month. The app timezone is not UTC.
    const dates = JSON.parse(php(`
        $c['configModel']->save(['application_timezone' => 'America/New_York']);
        $tz = new DateTimeZone('America/New_York');
        $start = new DateTimeImmutable('first day of this month 00:00', $tz);
        $call = static fn (array $row) => $c['db']->table('purser_calls')->persist($row + ['created_at' => $start->getTimestamp(), 'vendor' => 'anthropic',
            'provider' => 'anthropic', 'requested_model' => 'm-1', 'model' => 'm-1', 'operation' => 'chat', 'plugin' => 'Kensho', 'feature' => 'kensho.reflect',
            'user_id' => 1, 'request_id' => 'request-id-1', 'profile_id' => 'private-profile', 'outcome' => 'ok', 'usage_complete' => 1,
            'input' => 1000, 'output' => 100, 'value_micro_usd' => 2340000, 'priced' => 'priced']) ?: exit('not saved');
        $call([]);
        $call(['created_at' => time(), 'vendor' => 'openai', 'model' => 'm-2', 'value_micro_usd' => 1]);
        $call(['created_at' => time(), 'vendor' => 'openrouter', 'model' => 'mystery', 'value_micro_usd' => null, 'priced' => 'unpriced']);
        $call(['created_at' => time(), 'vendor' => 'ollama-local', 'provider' => 'ollama', 'model' => 'llama', 'value_micro_usd' => 0, 'priced' => 'local']);
        $call(['created_at' => $start->getTimestamp() - 1, 'value_micro_usd' => 9000000]);
        echo json_encode(['first' => $start->format('Y-m-d'), 'today' => (new DateTimeImmutable('now', $tz))->format('Y-m-d')]);`));

    // Who sees what.
    const all = await list('admin');
    assert.deepEqual(all.map(t => t.name).sort(), [BUDGET, SPENDING]);
    for (const tool of all) assert.ok(JSON.stringify(tool.inputSchema).length < 5000, tool.name);
    assert.deepEqual((await list('reader')).map(t => t.name), [SPENDING]);
    assert.equal((await post('member', '/mcp/admin', 'tools/list')).status, 403);
    for (const who of ['admin', 'member']) assert.deepEqual(await list(who, '/mcp'), []);
    await refused(BUDGET, {action: 'set', scope: 'all', monthly_limit_usd: '5'}, /unknown tool/, 'reader');
    console.log('PASS tool lists: admin 2, read-only admin 1, app manager 403 on /mcp/admin, none on /mcp');

    // Reads, with the read-only token, next to the panel for the same dates.
    const summary = await ok(SPENDING, {action: 'summary'}, 'reader');
    assert.deepEqual(summary.total, {value_usd: '2.340001', calls: 4, tokens: 4400, unpriced_calls: 1, local_calls: 1});
    assert.deepEqual([summary.from, summary.to, summary.timezone, summary.recording, summary.budgets], [dates.first, dates.today, 'America/New_York', false, []]);
    assert.deepEqual(summary.unpriced_models, [{vendor: 'openrouter', model: 'mystery', unpriced_calls: 1, has_rate: false}]);
    const page = await signIn();
    const panel = await page(`/?controller=PurserController&action=index&plugin=Purser&from=${dates.first}&to=${dates.today}`);
    assert.match(panel, /data-card="value"[\s\S]*?\$2\.34/);
    for (const by of ['vendor', 'model', 'plugin', 'feature', 'project', 'user']) {
        const out = await ok(SPENDING, {action: 'breakdown', by}, 'reader');
        assert.deepEqual(out.total, summary.total, by);
        assert.equal(out.rows.reduce((sum, row) => sum + micro(row.value_usd ?? 0), 0), 2340001, by);
        for (const row of out.rows) {
            if (row.label !== null) assert.ok(panel.includes(String(row.label)), `the panel shows ${by} ${row.label}`);
        }
    }
    const vendors = Object.fromEntries((await ok(SPENDING, {action: 'breakdown', by: 'vendor'}, 'reader')).rows.map(r => [r.key, r.value_usd]));
    assert.deepEqual(vendors, {anthropic: '2.340000', openai: '0.000001', openrouter: null, 'ollama-local': '0.000000'});
    const daily = await ok(SPENDING, {action: 'daily'}, 'reader');
    assert.equal(daily.rows.reduce((sum, row) => sum + micro(row.value_usd), 0), micro(daily.total.value_usd));
    assert.equal(daily.rows[0].date, dates.first);
    console.log('PASS summary, 6 breakdowns and daily agree with each other and the panel');

    // The budget.
    assert.equal((await ok(BUDGET, {action: 'set', scope: 'all', monthly_limit_usd: '2.50'})).previous, null);
    assert.equal((await ok(BUDGET, {action: 'set', scope: 'all', monthly_limit_usd: '2.40', first_warning_percent: 50})).previous.limit_usd, '2.500000');
    const [budget] = (await ok(SPENDING, {action: 'summary'}, 'reader')).budgets;
    assert.deepEqual([budget.limit_usd, budget.remaining_usd, budget.first_warning_percent, budget.level], ['2.400000', '0.059999', 50, 'second_warning']);
    assert.match(await page('/?controller=PurserBudgetController&action=index&plugin=Purser'), /data-scope="all"[\s\S]*?\$2\.40[\s\S]*?50% · 95%/);
    console.log('PASS set, and the summary and the Budgets page show the new limit');

    // Refusals.
    await refused(BUDGET, {action: 'set', scope: 'all', monthly_limit_usd: '12.505'}, /Enter a positive amount in dollars/);
    await refused(BUDGET, {action: 'set', scope: 'nobody', monthly_limit_usd: '5'}, /vendor id/);
    await refused(BUDGET, {action: 'set', scope: 'all', monthly_limit_usd: '5', second_warning_percent: 101}, /second_warning_percent/);
    await refused(SPENDING, {action: 'breakdown', by: 'request_id'}, /by/);
    await refused(SPENDING, {action: 'breakdown', by: 'model', from: '2026-02-31'}, /real days/);
    await refused(SPENDING, {action: 'daily', from: '2026-03-02', to: '2026-03-01'}, /backwards/);
    await refused(SPENDING, {action: 'daily', from: '2026-01-01', to: '2026-06-01'}, /at most 92 days/);
    assert.equal((await ok(SPENDING, {action: 'summary'})).budgets[0].limit_usd, '2.400000');
    console.log('PASS 7 refusals with their own messages, the budget unchanged');
} finally {
    stop();
}
