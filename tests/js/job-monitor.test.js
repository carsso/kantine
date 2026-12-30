import assert from 'node:assert/strict';
import { test } from 'node:test';
import { loadComponent } from './load.js';

const payload = (tenant) => ({ displayName: 'App\\Jobs\\UpdateMenusFromApiJob', data: { command: { tenant } } });

test('the history mixes both kinds of jobs, the last one first', async () => {
    const component = await loadComponent('JobMonitor');
    component.failedJobs = [{ id: 1, failed_at: '2026-03-02T10:00:00Z' }];
    component.successfulJobs = [{ id: 1, finished_at: '2026-03-02T11:00:00Z' }, { id: 2, finished_at: '2026-03-02T09:00:00Z' }];

    assert.deepEqual(component.recentJobs.map((job) => job.finished_at ?? job.failed_at), ['2026-03-02T11:00:00Z', '2026-03-02T10:00:00Z', '2026-03-02T09:00:00Z']);
    assert.equal(new Set(component.recentJobs.map((job) => job.key)).size, 3, 'two jobs with the same id stay apart');
});

test('a job shows its class and its tenant', async () => {
    const component = await loadComponent('JobMonitor');
    component.tenants = { 3: { name: 'Lille' } };

    assert.equal(component.getDisplayName(payload({ id: 3 })), 'UpdateMenusFromApiJob');
    assert.equal(component.getDisplayName(JSON.stringify(payload({ id: 3 }))), 'UpdateMenusFromApiJob');
    assert.equal(component.getTenantName(payload({ id: 3 })), 'Lille (ID: 3)');
    assert.equal(component.getTenantName(payload({ id: 9 })), 'Inconnu (ID: 9)');
    for (const unreadable of [null, '', 'pas du JSON', {}]) {
        assert.deepEqual([component.getDisplayName(unreadable), component.getTenantName(unreadable)], ['-', '-']);
    }
});

test('the logs are written one per line', async () => {
    const component = await loadComponent('JobMonitor');
    const logs = [
        { date: '2026-03-02T10:00:00', level: 'info', message: 'Début', data: [] },
        { date: '2026-03-02T10:00:05', level: 'error', message: 'Échec', data: { code: 500 } },
    ];
    const written = '[02/03/2026 10:00:00] INFO: Début\n[02/03/2026 10:00:05] ERROR: Échec {"code":500}';

    assert.equal(component.formatResult(logs), written);
    assert.equal(component.formatResult(JSON.stringify(logs)), written);
    assert.equal(component.formatResult({ ok: true }), '{\n  "ok": true\n}');
    assert.equal(component.formatResult('pas du JSON'), 'pas du JSON');
});

test('the long texts are cut until they are unfolded', async () => {
    const component = await loadComponent('JobMonitor');
    const long = 'x'.repeat(150);

    for (const truncate of ['truncatePayload', 'truncateResult', 'truncateException']) {
        assert.equal(component[truncate](long), 'x'.repeat(100) + '...', truncate);
        assert.equal(component[truncate]('court'), 'court', truncate);
        assert.equal(component[truncate](null), '', truncate);
    }
});

test('an exception is shown whatever its format', async () => {
    const component = await loadComponent('JobMonitor');

    assert.equal(component.formatException('RuntimeException: boom'), 'RuntimeException: boom');
    assert.equal(component.formatException('{"message":"boom"}'), '{\n  "message": "boom"\n}');
    assert.match(component.formatException('O:16:"RuntimeException":1:{s:4;i:500;}'), /^Classe: RuntimeException\nPropriétés:\n {2}s: 4\n {2}i: 500$/);
});

test('an unreachable server leaves the page as it was', async (t) => {
    const error = t.mock.method(console, 'error', () => {});
    t.mock.method(globalThis, 'fetch', async () => { throw new Error('offline'); });
    const component = await loadComponent('JobMonitor');
    component.pendingJobs = [{ id: 1 }];

    await component.fetchData();

    assert.deepEqual(component.pendingJobs, [{ id: 1 }]);
    assert.equal(error.mock.callCount(), 1);
});
