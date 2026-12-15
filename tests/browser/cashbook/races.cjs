const assert = require('node:assert/strict');
const {spawn, execFileSync} = require('node:child_process');
const {once} = require('node:events');
const {createInterface} = require('node:readline');

const php = process.env.E2E_PHP_BINARY;
const script = 'tests/browser/cashbook/fixture.php';
const fixture = (...args) => JSON.parse(execFileSync(php, [script, ...args.map(String)], {encoding: 'utf8'}));
function worker(...args) {
    const child = spawn(php, [script, ...args.map(String)], {windowsHide: true, stdio: ['pipe', 'pipe', 'inherit']});
    const lines = createInterface({input: child.stdout})[Symbol.asyncIterator]();
    const done = once(child, 'close');
    const timeout = setTimeout(() => child.kill(), 20000);
    done.finally(() => clearTimeout(timeout));
    return {
        line: async () => (await lines.next()).value,
        send: s => child.stdin.end(s + '\n'),
        finish: async () => {
            const line = (await lines.next()).value;
            const [code] = await done;
            assert.equal(code, 0, 'PHP worker did not complete');
            return line;
        },
    };
}
(async () => {
    for (const first of ['currency', 'post']) {
        const f = fixture('seed');
        const holder = worker('holder', f.usd, first);
        assert.equal(await holder.line(), 'locked');
        const contender = worker('contender', f.usd, first === 'currency' ? 'post' : 'currency');
        assert.equal(await contender.line(), 'starting');
        holder.send('commit');
        assert.equal(await holder.finish(), 'committed');
        assert.deepEqual(JSON.parse(await contender.finish()), [first === 'currency' ? 'account_id' : 'currency']);
        const state = fixture('state', f.usd);
        assert.equal(state.currency, first === 'currency' ? 'VND' : 'USD');
        assert.equal(state.rows.length, first === 'currency' ? 0 : 1);
        if (state.rows.length) assert.equal(state.rows[0].currency_snapshot, state.currency);
        assert.equal(state.balance, first === 'currency' ? '0.000' : '-0.250');
        console.log('PASS', first, 'committed first;', state.currency, state.balance);
    }
    const f = fixture('seed');
    const workers = [worker('pay-worker', f.payment), worker('pay-worker', f.payment)];
    assert.deepEqual(await Promise.all(workers.map(w => w.line())), ['ready', 'ready']);
    workers.forEach(w => w.send('go'));
    assert.deepEqual(await Promise.all(workers.map(w => w.finish())), [String(f.payment), String(f.payment)]);
    const state = fixture('state', f.payment);
    assert.equal(state.rows.length, 1);
    assert.equal(state.rows[0].status, 'settled');
    assert.equal(state.balance, '700000.000');
    console.log('PASS two concurrent payments received the same result;', state.balance);
})().catch(e => {console.error(e); process.exitCode = 1;});
