/* Exercise the history evidence drawer with saved redirects, including hostile values. */
const fs = require('fs');
const vm = require('vm');
const source = fs.readFileSync('assets/js/admin.js', 'utf8');

function extract(name, nextName) {
	const start = source.indexOf('function ' + name + '(');
	const end = source.indexOf('\n\tfunction ' + nextName + '(', start);
	if (start < 0 || end < 0) throw new Error(name + ' not found');
	return source.slice(start, end).trim();
}

const escapeHtml = vm.runInNewContext('(' + extract('escapeHtml', 'displayStatus') + ')');
const drawers = [];
const render = vm.runInNewContext('(' + extract('renderHistoryEvidence', 'setDrawerBackgroundHidden') + ')', {
	root: { appendChild: () => {} },
	state: {},
	document: {
		activeElement: null,
		body: { style: {} },
		createElement: () => {
			const drawer = { innerHTML: '', className: '', querySelector: () => null, setAttribute: () => {} };
			drawers.push(drawer);
			return drawer;
		}
	},
	t: value => value,
	displayStatus: value => String(value),
	escapeHtml,
	translateMarkup: value => value,
	setDrawerBackgroundHidden: () => {}
});

function renderHtml(data) {
	render(data);
	return drawers[drawers.length - 1].innerHTML;
}

const html = renderHtml({
	url: 'https://example.com/old',
	status: 'redirect',
	final_url: 'https://example.com/new',
	redirect_chain: [{ from: 'https://example.com/old', status: 301, to: 'https://example.com/new' }],
	request_history: [{ method: 'HEAD', status: 301, duration: 0.2 }],
	occurrences: []
});
if (html.includes('[object Object]')) throw new Error('Redirect chain rendered a raw object instead of its URLs');
if (!html.includes('https://example.com/new')) throw new Error('Redirect destination is missing from saved evidence');
if (!html.includes('https://example.com/old')) throw new Error('Redirect source is missing from saved evidence');

// A remote redirect destination is untrusted input; it must not become markup.
const hostile = renderHtml({
	url: 'https://example.com/old',
	status: 'redirect',
	redirect_chain: [{ from: 'https://example.com/old', status: 301, to: 'https://evil.test/"><img src=x onerror=alert(1)>' }],
	request_history: [{ method: 'HEAD', status: 301, message: '<script>alert(2)</script>', duration: 0.1 }],
	occurrences: []
});
if (hostile.includes('<img') || hostile.includes('<script>')) throw new Error('Remote redirect or response text was rendered as markup');
if (!hostile.includes('&lt;img')) throw new Error('Escaped redirect payload was not preserved as text');

console.log('Saved-scan evidence renders redirect hops and escapes hostile remote values.');
