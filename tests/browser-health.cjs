const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

// CI-only observer. A failed network response is allowed only for a named, injected test case.
async function observe(page, output, expected = {}) {
  fs.mkdirSync(output, { recursive: true });
  const context = page.context();
  await context.tracing.start({ screenshots: true, snapshots: true, sources: true });
  const cdp = await context.newCDPSession(page);
  const events = [], errors = [], responses = [], logErrors = [], requests = new Map();
  const record = (type, event) => events.push({ type, ...event });
  cdp.on('Runtime.consoleAPICalled', e => {
    const message = e.args.map(a => a.value ?? a.description ?? a.type).join(' ');
    record('console', { level: e.type, message });
    if (e.type === 'error' || e.type === 'assert') errors.push('Console: ' + message);
  });
  cdp.on('Log.entryAdded', ({ entry }) => {
    record('devtools-log', { level: entry.level, source: entry.source, message: entry.text, url: entry.url, requestId: entry.networkRequestId });
    if (entry.level === 'error') logErrors.push(entry);
  });
  cdp.on('Network.requestWillBeSent', e => {
    requests.set(e.requestId, e.request.url);
  });
  cdp.on('Network.responseReceived', e => {
    record('network-response', { requestId: e.requestId, status: e.response.status, url: e.response.url, milliseconds: e.response.timing?.receiveHeadersEnd });
  });
  cdp.on('Network.loadingFailed', e => {
    const url = requests.get(e.requestId);
    // Chromium cancels obsolete fetches on navigation; retain these as evidence.
    record('network-failure', { requestId: e.requestId, url, error: e.errorText, canceled: e.canceled === true, blockedReason: e.blockedReason });
    if (!(e.canceled && e.errorText === 'net::ERR_ABORTED' && !e.blockedReason)) {
      errors.push('Network: ' + e.errorText + ' ' + url);
    }
  });
  page.on('pageerror', error => errors.push('Uncaught: ' + error.message));
  page.on('response', r => {
    if (r.status() >= 400) responses.push({ url: r.url(), status: r.status(), method: r.request().method(), marker: r.headers()['x-ci-expected-error'] });
  });
  for (const domain of ['Runtime', 'Log', 'Network']) await cdp.send(domain + '.enable');
  return {
    async finish(failed = false) {
      // Only explicitly injected response(s) and their matching network log entries are exempt.
      const counts = {};
      const allowed = [];
      for (const response of responses) {
        const rule = expected[response.marker];
        if (rule && (typeof rule.url === 'function' ? rule.url(response.url) : rule.url === response.url) && rule.status === response.status && rule.method === response.method && (counts[response.marker] || 0) < rule.count) {
          counts[response.marker] = (counts[response.marker] || 0) + 1;
          allowed.push(response);
        } else errors.push('HTTP ' + response.status + ' ' + response.method + ' ' + response.url);
      }
      for (const message of logErrors) {
        if (message.source === 'network') {
          const status = Number(message.text.match(/status of (\d{3})/)?.[1]);
          const url = message.url || requests.get(message.networkRequestId);
          const match = allowed.findIndex(r => r.url === url && r.status === status);
          if (match >= 0) { allowed.splice(match, 1); continue; }
          const canceled = events.some(e => e.type === 'network-failure' && e.canceled && e.error === 'net::ERR_ABORTED' && e.requestId === message.networkRequestId);
          if (canceled) continue;
        }
        errors.push('DevTools ' + message.source + ': ' + message.text + ' ' + (message.url || ''));
      }
      if (!failed) for (const [name, rule] of Object.entries(expected)) {
        if (counts[name] !== rule.count) errors.push('Expected synthetic response missing: ' + name);
      }
      fs.writeFileSync(path.join(output, 'devtools.json'), JSON.stringify({ events, failures: errors, expectedResponses: counts }, null, 2));
      if (failed || errors.length) {
        await page.screenshot({ path: path.join(output, 'failure.png'), fullPage: true }).catch(() => {});
      }
      await context.tracing.stop({ path: path.join(output, 'trace.zip') });
      assert.deepEqual(errors, [], 'Unexpected DevTools console/network failures (see devtools.json)');
    }
  };
}
async function checkViewport(page, selector, output, name) {
  const content = page.locator(selector);
  await content.waitFor({ state: 'visible' });
  const measurement = await content.evaluate(el => {
    const r = el.getBoundingClientRect(), root = document.documentElement;
    const timing = performance.getEntriesByType('navigation')[0];
    return { viewport: innerWidth, pageWidth: root.scrollWidth, left: r.left, right: r.right,
      overflow: el.scrollWidth - el.clientWidth, navigationMs: timing?.duration, resources: performance.getEntriesByType('resource').length };
  });
  console.log(name + ': ' + JSON.stringify(measurement));
  assert.ok(measurement.pageWidth <= measurement.viewport + 2 && measurement.left >= -2 && measurement.right <= measurement.viewport + 2 && measurement.overflow <= 2, 'Horizontal overflow: ' + name);
  await page.screenshot({ path: path.join(output, name + '.png'), fullPage: true });
}
module.exports = { observe, checkViewport };
