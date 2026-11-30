/* Exercise the history evidence drawer with a redirect chain from a saved scan. */
const fs = require('fs');
const vm = require('vm');
const source = fs.readFileSync('assets/js/admin.js', 'utf8');
const start = source.indexOf('function renderHistoryEvidence(data) {');
const end = source.indexOf('\n\tfunction setDrawerBackgroundHidden(', start);
if (start < 0 || end < 0) throw new Error('History evidence renderer not found');
const drawer = { innerHTML: '', className: '', querySelector: () => null, setAttribute: () => {} };
const render = vm.runInNewContext('(' + source.slice(start, end).trim() + ')', {
  root: { appendChild: () => {} },
  state: {},
  document: { createElement: () => drawer, body: { style: {} } },
  t: value => value,
  displayStatus: value => String(value),
  escapeHtml: value => String(value == null ? '' : value).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'),
  translateMarkup: value => value,
  setDrawerBackgroundHidden: () => {}
});
render({
  url: 'https://example.com/old',
  status: 'redirect',
  final_url: 'https://example.com/new',
  redirect_chain: [{ from: 'https://example.com/old', status: 301, to: 'https://example.com/new' }],
  request_history: [{ method: 'HEAD', status: 301, duration: 0.2 }],
  occurrences: []
});
if (drawer.innerHTML.includes('[object Object]')) throw new Error('Redirect chain rendered a raw object instead of its URLs');
if (!drawer.innerHTML.includes('https://example.com/new')) throw new Error('Redirect destination is missing from saved evidence');
if (!drawer.innerHTML.includes('https://example.com/old')) throw new Error('Redirect source is missing from saved evidence');
console.log('Saved-scan evidence renders redirect source and destination.');
