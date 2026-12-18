/*!
 * WP Performance Observability — browser RUM v1.1.0
 * No dependencies, no cookies, no storage, no identifiers that persist beyond one page view.
 * Metric definitions follow the web-vitals library (v4/v5 semantics) in simplified form; see docs/browser-rum.md.
 * Written in ES5 so it runs on old mobile browsers.
 */
(function (w, d) {
	'use strict';

	var cfg = w.wpoRumConfig;
	if (!cfg || !cfg.endpoint || w.__wpoRum) { return; }
	w.__wpoRum = 1;

	var now = Date.now ? Date.now() : new Date().getTime();
	if (!cfg.expires || now > cfg.expires * 1000) { return; }
	var perf = w.performance;
	if (!perf || !perf.getEntriesByType || !w.JSON) { return; }

	// Capability tier for sampling only; the server computes the recorded tier with the same rules.
	function tier(cores, mem, ect) {
		var slow = ect === '2g' || ect === 'slow-2g';
		if (!cores && !mem) { return slow ? 'low' : 'unknown'; }
		if (cores && mem) {
			if (mem <= 2 || cores <= 2 || (mem <= 3 && cores <= 4) || slow) { return 'low'; }
			return mem >= 8 && cores >= 8 ? 'high' : 'medium';
		}
		if (mem) { return mem <= 2 || slow ? 'low' : (mem >= 8 ? 'high' : 'medium'); }
		return cores <= 2 || slow ? 'low' : (cores >= 8 ? 'high' : 'medium');
	}

	// The highest matching segment rate replaces the base rate.
	function sampleRate() {
		var seg = cfg.seg;
		if (!seg) { return cfg.sample; }
		var dev = device(), nav = navEntry(), st = serverTiming(nav), best = null;
		var values = {
			page: cfg.pt || '',
			device: dev.type,
			tier: tier(dev.cores, dev.mem, dev.ect),
			net: dev.ect || '',
			nav: nav && nav.type ? String(nav.type).replace('-', '_') : '',
			cache: st ? (now / 1000 - st.ts > (cfg.cachedAge || 30) ? 'cached' : 'uncached') : ''
		};
		for (var k in values) {
			if (values.hasOwnProperty(k) && seg[k] && seg[k][values[k]] !== undefined) {
				var r = Number(seg[k][values[k]]);
				if (best === null || r > best) { best = r; }
			}
		}
		return best === null ? cfg.sample : Math.min(Math.max(best, 0), 1);
	}

	var rate = sampleRate();
	if (!(Math.random() < rate)) { return; }

	function consented() {
		var c = String(cfg.consent || 'none');
		try {
			if (c === 'none') { return true; }
			if (c === 'complianz') {
				return typeof w.cmplz_has_consent === 'function' ? !!w.cmplz_has_consent('statistics') : false;
			}
			if (c.indexOf('cookie:') === 0) {
				return new RegExp('(?:^|; )' + c.slice(7).replace(/[^\w\-]/g, '') + '=').test(d.cookie);
			}
			if (c.indexOf('function:') === 0) {
				var parts = c.slice(9).split('.'), fn = w;
				for (var i = 0; i < parts.length && fn; i++) { fn = fn[parts[i]]; }
				return typeof fn === 'function' ? !!fn() : false;
			}
		} catch (e) { return false; }
		return false;
	}

	var state = {
		lcp: null, lcpEl: '', lcpRes: null, lcpFinal: false,
		cls: 0, clsWin: 0, clsFirst: 0, clsLast: 0,
		inpMap: {}, inpList: [], inpCount: 0, fid: null,
		fcp: null,
		ltN: 0, ltTotal: 0, ltMax: 0, ltTbt: 0,
		errs: 0,
		sent: false,
		visStart: d.visibilityState || ''
	};

	function round(v, p) { var m = Math.pow(10, p || 0); return Math.round(v * m) / m; }

	function activationStart() {
		var nav = navEntry();
		return nav && nav.activationStart > 0 ? nav.activationStart : 0;
	}

	function navEntry() {
		try {
			var n = perf.getEntriesByType('navigation');
			return n && n[0] ? n[0] : null;
		} catch (e) { return null; }
	}

	function observe(type, cb, opts) {
		try {
			if (!w.PerformanceObserver || !PerformanceObserver.supportedEntryTypes || PerformanceObserver.supportedEntryTypes.indexOf(type) < 0) { return null; }
			var po = new PerformanceObserver(function (list) { cb(list.getEntries()); });
			var o = { type: type, buffered: true };
			if (opts) { for (var k in opts) { if (opts.hasOwnProperty(k)) { o[k] = opts[k]; } } }
			po.observe(o);
			return po;
		} catch (e) { return null; }
	}

	// FCP.
	observe('paint', function (entries) {
		for (var i = 0; i < entries.length; i++) {
			if (entries[i].name === 'first-contentful-paint' && state.fcp === null) {
				state.fcp = Math.max(entries[i].startTime - activationStart(), 0);
			}
		}
	});

	// LCP: last candidate before the first input or hidden.
	observe('largest-contentful-paint', function (entries) {
		if (state.lcpFinal) { return; }
		var e = entries[entries.length - 1];
		if (!e) { return; }
		state.lcp = Math.max(e.startTime - activationStart(), 0);
		var el = e.element ? String(e.element.tagName || '').toLowerCase() : '';
		state.lcpEl = el === 'img' || el === 'image' ? 'img' : (el === 'video' ? 'video' : (el === 'svg' ? 'svg' : (el ? 'text' : 'other')));
		if (el && el !== 'img' && el !== 'image' && el !== 'video' && e.url) { state.lcpEl = 'img'; } // background image
		state.lcpRes = !!e.url;
	});
	function finalLcp() { state.lcpFinal = true; }
	try {
		w.addEventListener('keydown', finalLcp, { once: true, capture: true });
		w.addEventListener('pointerdown', finalLcp, { once: true, capture: true });
	} catch (e) {}

	// CLS: largest session window (gap < 1 s, window < 5 s).
	observe('layout-shift', function (entries) {
		for (var i = 0; i < entries.length; i++) {
			var e = entries[i];
			if (e.hadRecentInput) { continue; }
			if (state.clsWin && e.startTime - state.clsLast < 1000 && e.startTime - state.clsFirst < 5000) {
				state.clsWin += e.value;
			} else {
				state.clsWin = e.value;
				state.clsFirst = e.startTime;
			}
			state.clsLast = e.startTime;
			if (state.clsWin > state.cls) { state.cls = state.clsWin; }
		}
	});

	// INP: worst interaction latency, p98 approximation (one outlier ignored per 50 interactions).
	function addInteraction(id, dur) {
		if (!id) { return; }
		if (state.inpMap[id] === undefined) { state.inpCount++; state.inpMap[id] = dur; }
		else if (dur > state.inpMap[id]) { state.inpMap[id] = dur; }
		else { return; }
		var list = state.inpList, found = false;
		for (var i = 0; i < list.length; i++) { if (list[i].id === id) { list[i].d = state.inpMap[id]; found = true; break; } }
		if (!found) { list.push({ id: id, d: dur }); }
		list.sort(function (a, b) { return b.d - a.d; });
		if (list.length > 10) { list.length = 10; }
	}
	observe('event', function (entries) {
		for (var i = 0; i < entries.length; i++) { addInteraction(entries[i].interactionId, entries[i].duration); }
	}, { durationThreshold: 40 });
	observe('first-input', function (entries) {
		var e = entries[0];
		if (e && state.fid === null) {
			state.fid = Math.max(e.processingStart - e.startTime, 0);
			addInteraction(e.interactionId, e.duration);
		}
	});
	function inp() {
		if (!state.inpList.length) { return null; }
		var idx = Math.min(state.inpList.length - 1, Math.floor(state.inpCount / 50));
		return state.inpList[idx].d;
	}

	// Long tasks (Chromium only). TBT here is an estimate: blocking time of long tasks after FCP.
	observe('longtask', function (entries) {
		for (var i = 0; i < entries.length; i++) {
			var dur = entries[i].duration;
			state.ltN++;
			state.ltTotal += dur;
			if (dur > state.ltMax) { state.ltMax = dur; }
			if (state.fcp === null || entries[i].startTime >= state.fcp) { state.ltTbt += Math.max(dur - 50, 0); }
		}
	});

	// JavaScript error count only (never messages, files or stacks).
	try {
		w.addEventListener('error', function (ev) { if (ev && ev.message !== undefined && !(ev.target && ev.target !== w)) { state.errs++; } }, true);
		w.addEventListener('unhandledrejection', function () { state.errs++; });
	} catch (e) {}

	function resources() {
		if (!cfg.res) { return null; }
		var out = {}, slowN = 0, third = 0, thirdKb = 0, thirdMs = 0, host = location.host, totals = {};
		var list;
		try { list = perf.getEntriesByType('resource'); } catch (e) { return null; }
		var max = Math.min(list.length, cfg.maxRes || 400);
		for (var i = 0; i < max; i++) {
			var r = list[i], t = r.initiatorType, name = String(r.name || '');
			var type = 'other';
			// Order matters: CSS can initiate fonts and background images.
			if (t === 'script') { type = 'js'; }
			else if (t === 'fetch' || t === 'xmlhttprequest' || t === 'beacon') { type = 'xhr'; }
			else if (/\.(woff2?|ttf|otf|eot)(\?|$)/i.test(name)) { type = 'font'; }
			else if (t === 'img' || t === 'image' || /\.(png|jpe?g|gif|webp|avif|svg)(\?|$)/i.test(name)) { type = 'img'; }
			else if (t === 'link' || t === 'css') { type = 'css'; }
			var o = out[type] || (out[type] = { n: 0, kb: 0, max_ms: 0, ms: 0 });
			o.n++;
			if (r.transferSize) { o.kb += r.transferSize / 1024; }
			o.ms += r.duration;
			if (r.duration > o.max_ms) { o.max_ms = r.duration; }
			if (r.duration > 1000) { slowN++; }
			totals[type] = (totals[type] || 0) + r.duration;
			try {
				if (name.indexOf('//') >= 0 && name.split('/')[2] !== host) {
					third++;
					thirdMs += r.duration;
					if (r.transferSize) { thirdKb += r.transferSize / 1024; }
				}
			} catch (e) {}
		}
		var slowest = '', best = 0;
		for (var k in out) {
			if (out.hasOwnProperty(k)) {
				out[k].kb = round(out[k].kb, 1);
				out[k].max_ms = round(out[k].max_ms, 0);
				out[k].ms = round(out[k].ms, 0);
				if (totals[k] > best) { best = totals[k]; slowest = k; }
			}
		}
		out.slow_n = slowN;
		out.slowest = slowest;
		out.third = third;
		out.third_kb = round(thirdKb, 1);
		out.third_ms = round(thirdMs, 0);
		return out;
	}

	function device() {
		var ua = navigator.userAgent || '';
		var type = /ipad|tablet|kindle|silk\//i.test(ua) || (/android/i.test(ua) && !/mobile/i.test(ua)) || (/macintosh/i.test(ua) && navigator.maxTouchPoints > 1) ? 'tablet'
			: (/mobi|iphone|ipod|android.*mobile|opera mini|iemobile|windows phone/i.test(ua) ? 'mobile' : 'desktop');
		var vw = w.innerWidth || (d.documentElement && d.documentElement.clientWidth) || 0;
		var br = /samsungbrowser/i.test(ua) ? 'samsung' : (/edg\//i.test(ua) ? 'edge' : (/opr\/|opera/i.test(ua) ? 'opera' : (/ucbrowser/i.test(ua) ? 'uc' :
			(/firefox|fxios/i.test(ua) ? 'firefox' : (/chrome|crios|chromium/i.test(ua) ? 'chrome' : (/safari/i.test(ua) ? 'safari' : 'other'))))));
		var c = navigator.connection || {};
		var os = /android/i.test(ua) ? 'android' : (/iphone|ipad|ipod/i.test(ua) || (/macintosh/i.test(ua) && navigator.maxTouchPoints > 1) ? 'ios' :
			(/windows/i.test(ua) ? 'windows' : (/cros/i.test(ua) ? 'chromeos' : (/mac os x|macintosh/i.test(ua) ? 'macos' : (/linux/i.test(ua) ? 'linux' : 'other')))));
		var dev = { type: type, os: os, vw: vw < 480 ? 'xs' : vw < 768 ? 'sm' : vw < 1024 ? 'md' : vw < 1440 ? 'lg' : 'xl', br: br };
		if (navigator.hardwareConcurrency) { dev.cores = navigator.hardwareConcurrency; }
		if (navigator.deviceMemory) { dev.mem = navigator.deviceMemory; }
		if (c.effectiveType) { dev.ect = c.effectiveType; }
		if (c.saveData !== undefined) { dev.save = !!c.saveData; }
		return dev;
	}

	function serverTiming(nav) {
		var st = nav && nav.serverTiming, out = {};
		if (!st || !st.length) { return null; }
		for (var i = 0; i < st.length; i++) {
			if (st[i].name === 'wpo-rid') { out.rid = st[i].description; }
			else if (st[i].name === 'wpo-ts') { out.ts = parseInt(st[i].description, 10); }
			else if (st[i].name === 'wpo-m') { out.m = st[i].description; }
		}
		return out.rid && out.ts ? out : null;
	}

	function navigation() {
		var nav = navEntry(), a = activationStart(), o = {};
		if (nav) {
			var t = nav.type === 'back_forward' ? 'back_forward' : (nav.type || 'navigate');
			if (d.prerendering || a > 0) { t = 'prerender'; }
			o.type = t.replace('-', '_');
			o.ttfb = round(Math.max(nav.responseStart - a, 0), 1);
			o.dcl = nav.domContentLoadedEventEnd > 0 ? round(nav.domContentLoadedEventEnd - a, 1) : undefined;
			o.load = nav.loadEventEnd > 0 ? round(nav.loadEventEnd - a, 1) : undefined;
			o.dur = nav.duration > 0 ? round(nav.duration, 1) : undefined;
			o.dns = round(Math.max(nav.domainLookupEnd - nav.domainLookupStart, 0), 1);
			o.tcp = round(Math.max(nav.connectEnd - nav.connectStart, 0), 1);
			o.req = round(Math.max(nav.responseStart - nav.requestStart, 0), 1);
			if (nav.transferSize) { o.transfer = nav.transferSize; }
			if (nav.decodedBodySize) { o.decoded = nav.decodedBodySize; }
		} else if (perf.timing) {
			var pt = perf.timing, s = pt.navigationStart;
			o.type = 'unknown';
			o.ttfb = Math.max(pt.responseStart - s, 0);
			o.dcl = pt.domContentLoadedEventEnd > 0 ? pt.domContentLoadedEventEnd - s : undefined;
			o.load = pt.loadEventEnd > 0 ? pt.loadEventEnd - s : undefined;
		}
		if (state.fcp !== null) { o.fcp = round(state.fcp, 1); }
		return { o: o, st: serverTiming(nav) };
	}

	function nid() {
		var a = new Uint8Array(8), s = '';
		try { (w.crypto || w.msCrypto).getRandomValues(a); } catch (e) { for (var j = 0; j < 8; j++) { a[j] = Math.floor(Math.random() * 256); } }
		for (var i = 0; i < a.length; i++) { s += (a[i] < 16 ? '0' : '') + a[i].toString(16); }
		return s;
	}
	var navId = nid();

	function payload() {
		var n = navigation(), cwv = {};
		if (state.lcp !== null) { cwv.lcp = round(state.lcp, 1); cwv.lcp_el = state.lcpEl; cwv.lcp_res = state.lcpRes; }
		cwv.cls = round(state.cls, 4);
		var i = inp();
		if (i !== null) { cwv.inp = i; cwv.inp_n = state.inpCount; }
		if (state.fid !== null) { cwv.fid = round(state.fid, 1); }
		if (state.restored) { n = { o: { type: 'restore' }, st: null }; }
		var p = {
			v: 1, nid: navId, sr: rate, exp: cfg.expires, pt: cfg.pt || '',
			path: location.pathname,
			t: round((perf.now ? perf.now() : 0), 0),
			vis: state.visStart,
			nav: n.o, cwv: cwv,
			lt: { n: state.ltN, total: round(state.ltTotal, 0), max: round(state.ltMax, 0), tbt_est: round(state.ltTbt, 0) },
			dom: d.getElementsByTagName('*').length,
			err: state.errs,
			dev: device()
		};
		var r = state.restored ? null : resources();
		if (r) { p.res = r; }
		if (n.st) { p.st = n.st; }
		return p;
	}

	function send() {
		if (state.sent) { return; }
		if (!consented()) { return; }
		state.sent = true;
		finalLcp();
		var body;
		try { body = JSON.stringify(payload()); } catch (e) { return; }
		try {
			if (navigator.sendBeacon && navigator.sendBeacon(cfg.endpoint, new Blob([body], { type: 'application/json' }))) { return; }
		} catch (e) {}
		try {
			if (w.fetch) {
				fetch(cfg.endpoint, { method: 'POST', body: body, keepalive: true, credentials: 'omit', headers: { 'Content-Type': 'application/json' } });
			}
		} catch (e) {}
	}

	// Report once, when the page is hidden or unloaded (covers mobile tab switches and bfcache).
	d.addEventListener('visibilitychange', function () { if (d.visibilityState === 'hidden') { send(); } }, true);
	w.addEventListener('pagehide', send, true);

	// A back/forward cache restore is a new navigation: new id, fresh interaction metrics,
	// and no load timings or server timing, which belong to the original navigation.
	w.addEventListener('pageshow', function (ev) {
		if (!ev || !ev.persisted) { return; }
		navId = nid();
		state.restored = true;
		state.sent = false;
		state.lcp = null; state.lcpFinal = true; state.fcp = null; state.fid = null;
		state.cls = 0; state.clsWin = 0;
		state.inpMap = {}; state.inpList = []; state.inpCount = 0;
		state.ltN = 0; state.ltTotal = 0; state.ltMax = 0; state.ltTbt = 0;
		state.errs = 0;
	}, true);

	// Test hook (no effect in production).
	w.__wpoRumFlush = send;
})(window, document);
