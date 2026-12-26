/* ==========================================================================
   MyPerformance charts - PRESETS
   Classic script, no modules. Every preset is
       MP.charts.<preset>(el, data, opts) -> ECharts option (already rendered into el)
   where `el` is a `.mp-chart` frame (or a selector for one). The preset draws
   into the frame's `.mp-chart__canvas` (created when missing), fills the
   averages row / legend / baseline note when asked, handles empty data, resizes
   with the container and respects prefers-reduced-motion.

   Shared opts (every preset):
     tone        a data-tone name or colour (default: the preset's family)
     averages    [{ label, value, unit, tone }]  -> .mp-chart__averages row above the chart
     legend      false to suppress the interactive legend (shown when > 1 series)
     baseline    0 to force a zero axis; 'auto' (default) lets the axis start above
                 zero but then prints "Osa počinje od X, ne od 0" under the chart
                 (every built-in word is MP.charts.text(key): Serbian until
                 MP.charts.setLocale({ labels }) gives the app's own, see theme.js)
     labels      true | false | 'auto' (default) - print values on bars / ends
     height      px - overrides data-h for this chart (sets --mp-chart-h)
     window      text shown in the tooltip note, e.g. "Poslednjih 28 dana"
     empty       text for the empty state (default text('empty'), "Nema podataka")
     group       a name: every chart mounted with the same group shares one axis pointer and
                 tooltip (echarts.connect) - the activity's heart rate, pace and altitude
     onAxis      fn(x | null): the x value under the pointer (km or s), null when it leaves -
                 e.g. to move a marker along the route
     grid        merged into the preset's grid (one left/right for charts stacked on one x)

   Data: missing values are null (never 0) and draw as gaps.
   Each preset's data shape is in the comment above it.
   ========================================================================== */
(function () {
  'use strict';
  var MP = window.MP = window.MP || {};
  var C = MP.charts = MP.charts || {};
  var F = function () { return C.fmt; };
  var T = function (key, vars) { return C.text(key, vars); };

  /* ---- helpers --------------------------------------------------------- */
  function isNum(v) { return typeof v === 'number' && isFinite(v); }
  function nums(arr) { return (arr || []).filter(isNum); }
  function last(arr) { for (var i = arr.length - 1; i >= 0; i--) if (isNum(arr[i])) return { i: i, v: arr[i] }; return null; }
  function minOf(a) { return a.length ? Math.min.apply(null, a) : null; }
  function maxOf(a) { return a.length ? Math.max.apply(null, a) : null; }
  function mean(a) { var n = nums(a); return n.length ? n.reduce(function (s, v) { return s + v; }, 0) / n.length : null; }
  function assign(t) { for (var i = 1; i < arguments.length; i++) { var s = arguments[i]; if (s) for (var k in s) if (Object.prototype.hasOwnProperty.call(s, k)) t[k] = s[k]; } return t; }
  function niceStep(span, n) {
    var raw = span / Math.max(1, n), p = Math.pow(10, Math.floor(Math.log10(raw))), r = raw / p;
    return (r <= 1 ? 1 : r <= 2 ? 2 : r <= 2.5 ? 2.5 : r <= 5 ? 5 : 10) * p;
  }
  /** The decimals a step needs (0,25 -> 2; 0,5 -> 1; 5 -> 0): one precision for every label of an axis. */
  function stepDigits(step) {
    var d = 0;
    while (d < 4 && Math.abs(step * Math.pow(10, d) - Math.round(step * Math.pow(10, d))) > 1e-9) d++;
    return d;
  }
  function niceFloor(v, step) { return Math.floor(v / step) * step; }
  function niceCeil(v, step) { return Math.ceil(v / step) * step; }
  /** A round step for a seconds axis: 5, 10, 30 or 60 minutes. */
  function timeStep(T) { return T <= 1800 ? 300 : T <= 5400 ? 600 : T <= 10800 ? 1800 : 3600; }
  /** One activity's x: distance in km (`data.km`) when given, else seconds (`data.t`), else the index. */
  function trackX(data, n) {
    if (Array.isArray(data.km)) return { byKm: true, xs: data.km };
    if (Array.isArray(data.t)) return { byKm: false, xs: data.t };
    var xs = []; for (var i = 0; i < n; i++) xs.push(i);
    return { byKm: false, xs: xs };
  }
  /** The x axis every activity chart shares: km with round steps, or m:ss / h:mm:ss time. */
  function trackAxis(x) {
    var fm = F(), mx = maxOf(nums(x.xs)) || 0;
    if (x.byKm) return { type: 'value', min: 0, max: mx, splitNumber: 5, axisLabel: { formatter: function (v) { return fm.num(v, mx < 5 ? 1 : 0) + ' km'; }, showMaxLabel: false }, splitLine: { show: false } };
    return { type: 'value', min: 0, max: mx, interval: timeStep(mx), axisLabel: { formatter: function (v) { return fm.dur(v); }, showMaxLabel: false }, splitLine: { show: false } };
  }
  function trackTitle(x, v) { var fm = F(); return x.byKm ? fm.num(v, 1) + ' km' : fm.dur(v); }
  /** Track charts keep their tooltip at the top, beside the pointer line, so a finger or a
      stacked chart below never hides the trace (three charts in a group show three tips). */
  function besidePointer(point, params, dom, rect, size) {
    var w = size.contentSize[0], W = size.viewSize[0];
    var x = point[0] + 14;
    if (x + w > W) x = point[0] - w - 14;
    return [Math.max(0, x), 0];
  }
  function gradient(color, top, bottom) {
    return new echarts.graphic.LinearGradient(0, 0, 0, 1, [
      { offset: 0, color: C.rgba(color, top == null ? 0.38 : top) },
      { offset: 1, color: C.rgba(color, bottom == null ? 0 : bottom) }
    ]);
  }
  /** A quiet pill behind a mark label so it stays readable over the line. */
  function pill(extra) {
    var t = C.tokens();
    return assign({ backgroundColor: C.rgba(t.surface1, 0.86), padding: [2, 5], borderRadius: 4 }, extra);
  }
  function labelFont(size, weight) {
    var t = C.tokens();
    return { fontFamily: t.fontDisplay, fontSize: size || 11, fontWeight: weight || 600, color: t.text2 };
  }
  /** Halo series on one point: a soft disc + a solid dot with a surface ring. */
  function halo(x, y, color, extra) {
    var t = C.tokens();
    var c = C.tone(color);
    return [
      assign({ type: 'scatter', silent: true, z: 6, tooltip: { show: false }, data: [[x, y]], symbolSize: 22, itemStyle: { color: C.rgba(c, 0.2) }, animation: false, legendHoverLink: false }, extra),
      assign({ type: 'scatter', silent: true, z: 7, tooltip: { show: false }, data: [[x, y]], symbolSize: 9, itemStyle: { color: c, borderColor: t.surface1, borderWidth: 2, shadowBlur: 14, shadowColor: C.rgba(c, 0.8) }, animation: false, legendHoverLink: false }, extra)
    ];
  }
  /** Honest y-range: zero unless the data lives far above it; then a nice floor and a note. */
  function yRange(values, opts) {
    var v = nums(values);
    if (!v.length) return { min: 0, max: null, note: null };
    var lo = minOf(v), hi = maxOf(v);
    var force0 = opts && opts.baseline === 0;
    if (force0 || lo <= 0 || (hi - lo) / hi > 0.45) {
      return { min: Math.min(0, niceFloor(lo, niceStep(Math.max(hi - Math.min(lo, 0), 1), 3))), max: null, note: null };
    }
    var step = niceStep(Math.max(hi - lo, 1), 3);
    var min = niceFloor(lo - step * 0.5, step);
    if (min < 0) min = 0;
    var f = (opts && opts.fmt) || F().num;
    /* opts.axisNote(min): this chart's own note; else the locale's text('axisFrom') */
    return { min: min, max: niceCeil(hi + step * 0.5, step), note: opts && typeof opts.axisNote === 'function' ? opts.axisNote(f(min)) : T('axisFrom', { v: f(min) }) };
  }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }

  /* ---- frame plumbing -------------------------------------------------- */
  function frameOf(el) {
    if (typeof el === 'string') el = document.querySelector(el);
    if (!el) throw new Error('MP.charts: element not found');
    var frame = el.classList.contains('mp-chart') ? el : (el.closest && el.closest('.mp-chart')) || el;
    if (!frame.classList.contains('mp-chart')) frame.classList.add('mp-chart');
    var canvas = null;
    for (var i = 0; i < frame.children.length; i++) if (frame.children[i].classList.contains('mp-chart__canvas')) { canvas = frame.children[i]; break; }
    if (!canvas) { canvas = document.createElement('div'); canvas.className = 'mp-chart__canvas'; frame.appendChild(canvas); }
    return { frame: frame, canvas: canvas };
  }
  function child(frame, cls, tag, before) {
    var el = null;
    for (var i = 0; i < frame.children.length; i++) if (frame.children[i].classList.contains(cls)) { el = frame.children[i]; break; }
    if (!el) { el = document.createElement(tag || 'div'); el.className = cls; el.setAttribute('data-auto', ''); if (before) frame.insertBefore(el, before); else frame.appendChild(el); }
    return el;
  }
  function setEmpty(frame, canvas, text) {
    frame.setAttribute('data-state', 'empty');
    var e = child(frame, 'mp-chart__empty');
    e.innerHTML = '<span class="mp-chart__empty-dash mp-num">' + F().DASH + '</span><span class="mp-chart__empty-text">' + esc(text || T('empty')) + '</span>';
    var inst = window.echarts && echarts.getInstanceByDom(canvas);
    if (inst) inst.clear();
  }
  function fillAverages(frame, canvas, list) {
    if (!list) return;
    var head = child(frame, 'mp-chart__head', 'div', frame.firstChild);
    var row = null;
    for (var i = 0; i < head.children.length; i++) if (head.children[i].classList.contains('mp-chart__averages')) { row = head.children[i]; break; }
    if (!row) { row = document.createElement('div'); row.className = 'mp-chart__averages'; head.appendChild(row); }
    row.innerHTML = list.map(function (a) {
      var v = a.value == null || a.value === F().DASH ? '<span class="mp-dash">' + F().DASH + '</span>' : esc(a.value) + (a.unit ? '<span class="mp-num__unit">' + esc(a.unit) + '</span>' : '');
      return '<span class="mp-chart__avg"' + (a.tone ? ' data-tone="' + esc(a.tone) + '"' : '') + '><span class="mp-chart__avg-label">' + esc(a.label) + '</span><span class="mp-chart__avg-value mp-num">' + v + '</span></span>';
    }).join('');
  }
  function fillBaseline(frame, note) {
    var el = null;
    for (var i = 0; i < frame.children.length; i++) if (frame.children[i].classList.contains('mp-chart__baseline')) { el = frame.children[i]; break; }
    if (!note) { if (el) el.remove(); return; }
    if (!el) { el = document.createElement('span'); el.className = 'mp-chart__baseline'; el.setAttribute('data-auto', ''); frame.appendChild(el); }
    el.textContent = note;
  }
  /** Interactive legend: one button per series; [aria-pressed] toggles it. items: [{name, tone|color, shape}] */
  function fillLegend(frame, chart, items, opts) {
    var el = null;
    for (var i = 0; i < frame.children.length; i++) if (frame.children[i].classList.contains('mp-legend')) { el = frame.children[i]; break; }
    if (opts && opts.legend === false) { if (el && el.hasAttribute('data-auto')) el.remove(); return; }
    if (!items || items.length < 2) { if (el && el.hasAttribute('data-auto')) el.remove(); return; }
    if (!el) { el = document.createElement('div'); el.className = 'mp-legend'; el.setAttribute('data-auto', ''); el.setAttribute('role', 'group'); el.setAttribute('aria-label', T('series')); frame.appendChild(el); }
    var isStatic = !!(opts && opts.legendStatic);
    el.innerHTML = items.map(function (it) {
      var toneAttr = it.tone ? ' data-tone="' + esc(it.tone) + '"' : (it.color ? ' style="--tone:' + esc(it.color) + '"' : '');
      var val = it.value != null ? '<span class="mp-legend__value mp-num">' + esc(it.value) + '</span>' : '';
      var inner = '<span class="mp-legend__dot"></span><span class="mp-legend__label">' + esc(it.name) + '</span>' + val;
      var shape = it.shape ? ' data-shape="' + esc(it.shape) + '"' : '';
      if (isStatic) return '<span class="mp-legend__item"' + toneAttr + shape + '>' + inner + '</span>';
      return '<button type="button" class="mp-legend__item" aria-pressed="true" data-series="' + esc(it.name) + '"' + toneAttr + shape + '>' + inner + '</button>';
    }).join('');
    el.onclick = isStatic ? null : function (ev) {
      var b = ev.target.closest('.mp-legend__item');
      if (!b || !chart) return;
      var on = b.getAttribute('aria-pressed') !== 'true';
      b.setAttribute('aria-pressed', on ? 'true' : 'false');
      chart.dispatchAction({ type: on ? 'legendSelect' : 'legendUnSelect', name: b.getAttribute('data-series') });
    };
  }

  var ro = null;
  var fitters = new WeakMap();
  function observe(canvas) {
    if (!('ResizeObserver' in window)) return;
    if (!ro) ro = new ResizeObserver(function (entries) {
      entries.forEach(function (en) {
        var inst = echarts.getInstanceByDom(en.target);
        if (!inst) return;
        var fit = fitters.get(en.target);
        if (fit) fit(en.contentRect.width);
        inst.resize();
      });
    });
    ro.observe(canvas);
  }
  function setHeight(frame, px, opts) {
    if (opts && isNum(opts.height)) px = opts.height;
    else if (frame.hasAttribute('data-h') && !(opts && opts.forceHeight)) return;
    if (isNum(px)) frame.style.setProperty('--mp-chart-h', Math.round(px) + 'px');
  }
  /** opts with a default height unless the frame carries data-h or opts.height. */
  function withHeight(f, opts, defH) {
    var o = assign({}, opts);
    if (!isNum(o.height) && !f.frame.hasAttribute('data-h')) o.height = defH;
    return o;
  }
  /** Stacked lanes in px: sets the height, then splits the real canvas height. */
  function laneLayout(f, n, opts, head, gap, bottom) {
    setHeight(f.frame, opts.height, opts);
    /* the height we just set: clientHeight may lag a frame (reduced-motion transitions) */
    var H = isNum(opts.height) ? opts.height : (f.canvas.clientHeight || 300);
    var lh = (H - bottom - n * head - (n - 1) * gap) / n;
    var lanes = [];
    for (var i = 0; i < n; i++) { var top = i * (head + lh + gap) + head; lanes.push({ top: top, height: lh, titleTop: top - head }); }
    return { H: H, lanes: lanes };
  }
  /** Render an option into a frame. Returns the ECharts instance. */
  function render(frame, canvas, option, opts) {
    C.theme();
    frame.removeAttribute('data-state');
    var e = null;
    for (var i = 0; i < frame.children.length; i++) if (frame.children[i].classList.contains('mp-chart__empty')) { e = frame.children[i]; break; }
    if (e) e.remove();
    var inst = echarts.getInstanceByDom(canvas) || echarts.init(canvas, 'mp', { renderer: 'canvas' });
    if (C.reducedMotion) option.animation = false;
    inst.setOption(option, { notMerge: true });
    observe(canvas);
    return inst;
  }
  function baseOption(opts) {
    var t = C.tokens();
    return {
      animation: !C.reducedMotion,
      animationDuration: 600,
      textStyle: { fontFamily: t.fontSans },
      tooltip: { trigger: 'axis', triggerOn: 'mousemove|click' },
      legend: { show: false }
    };
  }
  function legendOf(names) { return { show: false, data: names }; }

  C.instance = function (el) { var f = frameOf(el); return echarts.getInstanceByDom(f.canvas) || null; };
  C.dispose = function (el) { var f = frameOf(el); var i = echarts.getInstanceByDom(f.canvas); if (i) i.dispose(); if (ro) ro.unobserve(f.canvas); };
  C.mount = function (el, option, opts) {
    var f = frameOf(el);
    opts = opts || {};
    if (opts.averages) fillAverages(f.frame, f.canvas, opts.averages);
    setHeight(f.frame, opts.height, opts);
    var inst = render(f.frame, f.canvas, option, opts);
    /* always: a redraw without a legend removes the one a previous draw made (plan or comparison switched off) */
    fillLegend(f.frame, inst, opts.legendItems || null, opts);
    fillBaseline(f.frame, opts.baselineNote || null);
    link(inst, opts);
    return inst;
  };
  /** opts.group: one axis pointer across charts (echarts.connect); opts.onAxis: the x under it. */
  function link(inst, opts) {
    inst.group = opts.group || undefined;
    if (opts.group) echarts.connect(opts.group);
    inst.off('updateAxisPointer');
    inst.off('globalout');
    if (typeof opts.onAxis !== 'function') return;
    var cb = opts.onAxis;
    inst.on('updateAxisPointer', function (e) {
      var a = e && e.axesInfo && e.axesInfo[0];
      cb(a && isNum(a.value) ? a.value : null);
    });
    inst.on('globalout', function () { cb(null); });
  }
  C.empty = function (el, text) { var f = frameOf(el); fillBaseline(f.frame, null); setEmpty(f.frame, f.canvas, text); return null; };
  C.loading = function (el, on) { var f = frameOf(el); if (on === false) f.frame.removeAttribute('data-state'); else f.frame.setAttribute('data-state', 'loading'); };

  function categoryX(labels, extra) {
    return assign({ type: 'category', data: labels, boundaryGap: true, axisLabel: { hideOverlap: true, interval: 'auto' } }, extra);
  }
  function dateLabels(dates) {
    var f = F();
    return (dates || []).map(function (d) { return f.date(d); });
  }
  /** The x labels: `data.labels` (already formatted, any language) over the dates, else `data.x`. */
  function xLabels(data, n) {
    if (data.labels) return data.labels;
    if (data.dates) return dateLabels(data.dates);
    if (data.x) return data.x;
    var out = []; for (var i = 0; i < n; i++) out.push(i + 1);
    return out;
  }
  function xTipTitle(data, idx) {
    var f = F();
    if (data.titles && data.titles[idx] != null) return String(data.titles[idx]);
    if (data.dates && data.dates[idx] != null) return f.dateWeekday(data.dates[idx]);
    if (data.x && data.x[idx] != null) return String(data.x[idx]);
    return '';
  }
  /** Extra tooltip rows a screen passes per point (`data.tips[i]`: [{ label, value, unit, tone }]). */
  function tipExtra(data, idx) {
    var rows = data.tips && data.tips[idx];
    return Array.isArray(rows) ? rows : [];
  }

  /* =======================================================================
     1. area / sparkline
     data: { x: [label...] | dates: [ISO...], y: [n|null...], range: {low, high, label}, goal: n,
             labels: [axis label...], titles: [tooltip title...], tips: [[extra row...]...] (optional) }
     opts: tone, unit, fmt, labels ('ends'), bare (sparkline), baseline, axisNote
     ======================================================================= */
  C.area = function (el, data, opts) {
    opts = opts || {};
    var f = frameOf(el), fm = F();
    var y = data.y || [];
    if (!nums(y).length) return C.empty(f.frame, opts.empty);
    var tone = opts.tone || 'volume', c = C.tone(tone), t = C.tokens();
    var labels = xLabels(data, y.length);
    var vf = opts.fmt || function (v) { return fm.num(v); };
    var unit = opts.unit || '';
    var all = y.slice(); if (data.range) all.push(data.range.low, data.range.high); if (isNum(data.goal)) all.push(data.goal);
    var yr = yRange(all, assign({ fmt: vf }, opts));
    var lp = last(y);
    var bare = !!opts.bare;
    var series = [{
      type: 'line', name: opts.name || T('value'), data: y, smooth: 0.3, symbol: 'none', connectNulls: false, z: 3,
      lineStyle: { width: bare ? 2 : 2.5, color: c }, itemStyle: { color: c },
      areaStyle: { color: gradient(c, bare ? 0.35 : 0.4, 0) },
      markLine: isNum(data.goal) && !bare ? { silent: true, symbol: 'none', data: [{ yAxis: data.goal, label: pill({ formatter: data.goalLabel ? data.goalLabel + ' ' + vf(data.goal) : T('goalMark', { v: vf(data.goal) }), position: 'insideEndTop', color: t.text3, fontSize: 11 }), lineStyle: { color: t.border3, type: [4, 4] } }] } : undefined,
      markArea: data.range ? { silent: true, itemStyle: { color: C.rgba(c, 0.1) }, label: { show: !bare && data.range.label !== false, position: 'insideTopLeft', color: C.rgba(c, 0.9), fontSize: 11, fontWeight: 600, formatter: data.range.label || T('rangeMark', { lo: vf(data.range.low), hi: vf(data.range.high) }) }, data: [[{ yAxis: data.range.low }, { yAxis: data.range.high }]] } : undefined
    }];
    if (lp) series = series.concat(halo(lp.i, lp.v, c));
    var ends = opts.labels === 'ends' || (opts.labels !== false && !bare && y.length > 1);
    if (ends) {
      var fp = null; for (var i = 0; i < y.length; i++) if (isNum(y[i])) { fp = { i: i, v: y[i] }; break; }
      /* the start value only on request (the axis already says it); the end value always, right-aligned so it never leaves the canvas */
      if (opts.labels === 'ends' && fp && lp && fp.i !== lp.i) series.push({ type: 'scatter', silent: true, z: 8, tooltip: { show: false }, symbolSize: 0, data: [[fp.i, fp.v]], label: { show: true, position: 'top', align: 'left', distance: 10, formatter: vf(fp.v), color: t.text3, fontFamily: t.fontDisplay, fontSize: 11, fontWeight: 600 }, animation: false });
      /* above and left of the last point, clear of its 22 px halo, on a quiet pill so the line under it never cuts the digits */
      if (lp) series.push({ type: 'scatter', silent: true, z: 8, tooltip: { show: false }, symbolSize: 0, data: [[lp.i, lp.v]], label: pill({ show: true, position: 'top', align: 'right', offset: [-4, 0], distance: 17, formatter: vf(lp.v) + (unit ? ' ' + unit : ''), color: c, fontFamily: t.fontDisplay, fontSize: 13, fontWeight: 700 }), animation: false });
    }
    var opt = assign(baseOption(opts), {
      grid: bare ? { left: 2, right: 8, top: 8, bottom: 2, containLabel: false } : { left: 4, right: 24, top: ends ? 36 : 16, bottom: 4, containLabel: true },
      xAxis: categoryX(labels, { boundaryGap: false, show: !bare, axisLabel: { showMinLabel: true, showMaxLabel: true, hideOverlap: true } }),
      yAxis: { type: 'value', show: !bare, min: yr.min, max: yr.max, splitNumber: 3, axisLabel: { formatter: function (v) { return vf(v); } } },
      tooltip: bare ? { show: false } : {
        trigger: 'axis', triggerOn: 'mousemove|click',
        formatter: function (ps) {
          var p = ps[0]; if (!p) return '';
          return C.tip(xTipTitle(data, p.dataIndex), [{ color: c, label: opts.name || T('value'), value: vf(y[p.dataIndex]), unit: unit }].concat(tipExtra(data, p.dataIndex)), opts.window);
        }
      },
      series: series
    });
    C.mount(f.frame, opt, assign({}, opts, { baselineNote: bare ? null : yr.note, height: opts.height }));
    return opt;
  };
  C.sparkline = function (el, data, opts) {
    var f = frameOf(el);
    if (!f.frame.hasAttribute('data-h')) f.frame.setAttribute('data-h', 'xs');
    return C.area(el, data, assign({ bare: true, labels: false, legend: false }, opts));
  };

  /* =======================================================================
     2. loadLanes - fitness / fatigue / form / daily load, each its own lane
     data: { dates: [...], fitness: [...], fatigue: [...], form: [...], load: [...],
             formBand: { low, high, label } (optional: a tinted band in the form lane, its label
             beside the lane's title),
             labels, titles, tips (optional, as in `area`) }
     opts: names { fitness, fatigue, form, load } (lane titles in the screen's language),
           num(v, digits) (number formatter, default fmt.num),
           valueText(key, v) (a lane's current value and its tooltip row as text, e.g. form
           signed; default num(v, form ? 1 : 0))
     ======================================================================= */
  C.loadLanes = function (el, data, opts) {
    opts = opts || {};
    var f = frameOf(el), fm = F(), t = C.tokens();
    if (!nums(data.fitness || []).length && !nums(data.load || []).length) return C.empty(f.frame, opts.empty);
    var labels = xLabels(data, (data.dates || data.fitness || data.load || []).length);
    var names = opts.names || {};
    var nf = typeof opts.num === 'function' ? opts.num : fm.num;
    var vt = typeof opts.valueText === 'function' ? opts.valueText : function (key, v) { return nf(v, key === 'form' ? 1 : 0); };
    var lanes = [
      { key: 'fitness', name: names.fitness || T('fitness'), tone: 'fitness', type: 'line' },
      { key: 'fatigue', name: names.fatigue || T('fatigue'), tone: 'fatigue', type: 'line' },
      { key: 'form', name: names.form || T('form'), tone: 'form', type: 'line', zero: true },
      { key: 'load', name: names.load || T('dailyLoad'), tone: 'fatigue', type: 'bar' }
    ].filter(function (l) { return data[l.key] && data[l.key].length; });
    var band = data.formBand && isNum(data.formBand.low) && isNum(data.formBand.high) ? data.formBand : null;
    var n = lanes.length;
    opts = withHeight(f, opts, n * 96 + 16);
    var L = laneLayout(f, n, opts, 24, 14, 22);
    var grids = [], xAxes = [], yAxes = [], series = [], titles = [], legendItems = [];
    lanes.forEach(function (l, i) {
      var lane = L.lanes[i];
      var c = C.tone(l.tone), vals = data[l.key];
      grids.push({ left: 4, right: 24, top: lane.top, height: lane.height, containLabel: true });
      xAxes.push(categoryX(labels, { gridIndex: i, boundaryGap: l.type === 'bar', show: i === n - 1, axisLabel: { showMinLabel: true, showMaxLabel: true } }));
      var yr = l.zero ? { min: null, max: null } : yRange(vals, { baseline: l.type === 'bar' ? 0 : 'auto' });
      var tiny = lane.height < 60;
      /* the form lane keeps its band in view, so the tint is never cut off at the lane's edge */
      var zmin = null, zmax = null;
      if (l.zero && band) { var fv = nums(vals); zmin = Math.min(band.low, minOf(fv)); zmax = Math.max(band.high, maxOf(fv)); }
      yAxes.push({ type: 'value', gridIndex: i, scale: !!l.zero, min: l.zero && band ? Math.floor(zmin - 2) : yr.min, max: l.zero && band ? Math.ceil(zmax + 2) : yr.max, splitNumber: tiny ? 1 : 2, axisLabel: { show: !tiny, showMinLabel: false, showMaxLabel: true, fontSize: 10, formatter: function (v) { return nf(v, 0); } }, splitLine: { show: true } });
      var lp = last(vals);
      /* the band is named in the lane's title row, beside the lane's name, in the band's tone: inside
         the lane its label would sit wherever the line happens to pass */
      var bandText = l.zero && band && band.label && !tiny ? String(band.label).replace(/[{}]/g, '') : '';
      titles.push({
        text: bandText ? '{name|' + l.name.toUpperCase() + '}{band|' + bandText + '}' : l.name.toUpperCase(), left: 6, top: lane.titleTop + 2,
        textStyle: { color: t.text2, fontSize: 10, fontWeight: 600, letterSpacing: 1, rich: bandText ? { name: { color: t.text2, fontSize: 10, fontWeight: 600 }, band: { color: C.rgba(c, 0.9), fontSize: 10, fontWeight: 600, padding: [0, 0, 0, 10] } } : undefined }
      });
      titles.push({ text: lp ? vt(l.key, lp.v) : fm.DASH, right: 10, top: lane.titleTop - 2, textStyle: { color: lp ? c : t.textDisabled, fontFamily: t.fontDisplay, fontSize: 15, fontWeight: 700 } });
      if (l.type === 'bar') {
        series.push({ type: 'bar', name: l.name, xAxisIndex: i, yAxisIndex: i, data: vals, barMaxWidth: 14, itemStyle: { color: C.rgba(c, 0.72), borderRadius: [3, 3, 0, 0] }, z: 2 });
        if (lp) series.push({ type: 'bar', name: T('today', { name: l.name }), xAxisIndex: i, yAxisIndex: i, silent: true, tooltip: { show: false }, data: vals.map(function (v, k) { return k === lp.i ? v : null; }), barMaxWidth: 14, barGap: '-100%', itemStyle: { color: c, borderRadius: [3, 3, 0, 0], shadowBlur: 12, shadowColor: C.rgba(c, 0.7) }, z: 3 });
      } else {
        series.push({
          type: 'line', name: l.name, xAxisIndex: i, yAxisIndex: i, data: vals, smooth: 0.3, symbol: 'none', connectNulls: false, z: 3,
          lineStyle: { width: 2, color: c }, itemStyle: { color: c }, areaStyle: { color: gradient(c, 0.28, 0) },
          markLine: l.zero ? { silent: true, symbol: 'none', data: [{ yAxis: 0 }], lineStyle: { color: t.border3, type: [3, 3] }, label: { show: false } } : undefined,
          markArea: l.zero && band ? { silent: true, itemStyle: { color: C.rgba(c, 0.1) }, label: { show: false }, data: [[{ yAxis: band.low }, { yAxis: band.high }]] } : undefined
        });
        if (lp) series = series.concat(halo(lp.i, lp.v, c, { xAxisIndex: i, yAxisIndex: i }));
      }
      legendItems.push({ name: l.name, tone: l.tone, shape: l.type === 'bar' ? 'bar' : 'line' });
    });
    var opt = assign(baseOption(opts), {
      grid: grids, xAxis: xAxes, yAxis: yAxes, title: titles, series: series,
      axisPointer: { link: [{ xAxisIndex: 'all' }], lineStyle: { color: t.border3 } },
      legend: legendOf(lanes.map(function (l) { return l.name; })),
      tooltip: {
        trigger: 'axis', triggerOn: 'mousemove|click',
        formatter: function (ps) {
          var idx = ps[0].dataIndex;
          return C.tip(xTipTitle(data, idx), lanes.map(function (l) { return { tone: l.tone, label: l.name, value: isNum(data[l.key][idx]) ? vt(l.key, data[l.key][idx]) : null }; }).concat(tipExtra(data, idx)), opts.window);
        }
      }
    });
    C.mount(f.frame, opt, assign({ legendItems: legendItems }, opts));
    return opt;
  };

  /* =======================================================================
     3. weeklyVolume - km per week, current week glows, plan as a step line
     data: { weeks: [{ label, km | value, plan, prev, faint, title }], current: index (default last;
             -1 = no bar glows), tips: [[extra tooltip row...]...] (optional) }
       prev   the comparison period's value over the same days: a dotted step line
       faint  the bucket is cut by the window: drawn lighter
     opts: name, currentName, planName, prevName, diffName, prevDiffName (series names, default
           Serbian), unit ('km'), fmt(v) the value in the tooltip, short(v) on the bars and the axis
           (defaults: Serbian, 1 and 0 decimals) - the same chart for time, climb or load;
           integer: true keeps a count's axis on whole steps (sessions per week)
     The season (Plan -> Sezona) adds two optional layers:
       data.phases: [{ from, to, tone, label }]  week indexes (inclusive): a band tinted in the tone
                    behind those weeks, its label inside the top (a plan's blocks: build, taper...);
                    the axis gets headroom so a bar never runs into the label
       data.marks:  [{ index, label, tone }]  a dashed vertical line through one week with a short
                    label (a race, a life event); with phases it stops under the band's label and
                    its own label sits at its top end, without them it runs the plot's height and
                    the label sits above it; words, never a verdict
     ======================================================================= */
  C.weeklyVolume = function (el, data, opts) {
    opts = opts || {};
    var f = frameOf(el), fm = F(), t = C.tokens();
    var weeks = data.weeks || [];
    var km = weeks.map(function (w) { return isNum(w.value) ? w.value : (isNum(w.km) ? w.km : null); });
    if (!nums(km).length) return C.empty(f.frame, opts.empty);
    var c = C.tone(opts.tone || 'volume');
    var cur = isNum(data.current) ? data.current : weeks.length - 1;
    var unit = opts.unit == null ? 'km' : opts.unit;
    var full = typeof opts.fmt === 'function' ? opts.fmt : function (v) { return fm.num(v, 1); };
    var short = typeof opts.short === 'function' ? opts.short : function (v) { return fm.num(v, 0); };
    var signedFull = function (d) { return (d > 0 ? '+' : d < 0 ? fm.MINUS : '') + full(Math.abs(d)); };
    var N = {
      main: opts.name || T('volume'), cur: opts.currentName || T('thisWeek'), plan: opts.planName || T('plan'),
      prev: opts.prevName || T('previous'), diffPlan: opts.diffName || T('fromPlan'), diffPrev: opts.prevDiffName || T('difference')
    };
    var plan = weeks.map(function (w) { return isNum(w.plan) ? w.plan : null; });
    var prev = weeks.map(function (w) { return isNum(w.prev) ? w.prev : null; });
    var hasPlan = nums(plan).length > 0, hasPrev = nums(prev).length > 0;
    var showLabels = opts.labels === true || (opts.labels !== false && weeks.length <= 10);
    var series = [
      { type: 'bar', name: N.main, data: km.map(function (v, i) { return i === cur || v === null ? null : (weeks[i].faint ? { value: v, itemStyle: { color: C.rgba(c, 0.3) } } : v); }), itemStyle: { color: C.rgba(c, 0.62), borderRadius: [5, 5, 0, 0] }, barMaxWidth: 34, label: { show: showLabels, position: 'top', formatter: function (p) { return short(p.value); }, color: t.text2, fontFamily: t.fontDisplay, fontSize: 11, fontWeight: 600 }, z: 2 },
      { type: 'bar', name: N.cur, data: km.map(function (v, i) { return i === cur ? v : null; }), barGap: '-100%', barMaxWidth: 34, itemStyle: { color: c, borderRadius: [5, 5, 0, 0], shadowBlur: 18, shadowColor: C.rgba(c, 0.6) }, label: { show: true, position: 'top', formatter: function (p) { return short(p.value); }, color: c, fontFamily: t.fontDisplay, fontSize: 13, fontWeight: 700 }, z: 3 }
    ];
    if (hasPlan) series.push({ type: 'line', name: N.plan, data: plan, step: 'middle', symbol: 'none', lineStyle: { color: t.text2, width: 1.5, type: [5, 4] }, itemStyle: { color: t.text2 }, z: 4, tooltip: { show: false } });
    if (hasPrev) series.push({ type: 'line', name: N.prev, data: prev, step: 'middle', symbol: 'none', connectNulls: false, lineStyle: { color: t.text3, width: 2, type: [2, 3] }, itemStyle: { color: t.text3 }, z: 4, tooltip: { show: false } });
    var legendItems = [{ name: N.main, tone: opts.tone || 'volume', shape: 'bar' }];
    if (hasPlan) legendItems.push({ name: N.plan, color: t.text2, shape: 'dash' });
    if (hasPrev) legendItems.push({ name: N.prev, color: t.text3, shape: 'dash' });
    /* the season's layers: phase bands behind the weeks, marks through single weeks */
    var phases = (data.phases || []).filter(function (p) { return p && isNum(p.from) && isNum(p.to) && p.to >= p.from; });
    var marks = (data.marks || []).filter(function (m) { return m && isNum(m.index) && m.index >= 0 && m.index < weeks.length; });
    var weekW = Math.max(60, (f.canvas.clientWidth || 600) - 48) / Math.max(1, weeks.length);
    if (phases.length) series[0].markArea = { silent: true, animation: false, data: phases.map(function (p) {
      var pc = C.tone(p.tone || 'time');
      return [{ xAxis: p.from, itemStyle: { color: C.rgba(pc, 0.13) },
        label: { show: !!p.label, position: 'insideTop', distance: 6, formatter: String(p.label || ''), color: pc, fontSize: 11, fontWeight: 600,
          width: Math.max(0, weekW * (p.to - p.from + 1) - 8), overflow: 'truncate' } }, { xAxis: p.to }];
    }) };
    /* headroom for the phase labels (and the marks' under them): a round top on a round step */
    var peak = maxOf(nums(km.concat(plan))), headStep = null, headMax;
    var room = marks.length ? 1.5 : 1.32;
    if (phases.length && isNum(peak) && peak > 0) { headStep = niceStep(peak * room, 3); headMax = niceCeil(peak * room, headStep); }
    /* with phases a mark is a segment that stops under the band's label, its own label at its top end;
       without them the line runs the plot's height and the label sits above it */
    if (marks.length) series[0].markLine = { silent: true, symbol: 'none', animation: false, data: marks.map(function (m) {
      var mc = C.tone(m.tone || 'prediction');
      var label = { show: !!m.label, position: 'end', formatter: String(m.label || ''), color: mc, fontFamily: t.fontDisplay, fontSize: 11, fontWeight: 700 };
      var line = { color: mc, type: [4, 3], width: 1.5 };
      if (isNum(headMax)) return [{ xAxis: m.index, yAxis: 0, lineStyle: line, label: label }, { xAxis: m.index, yAxis: headMax * 0.84 }];
      return { xAxis: m.index, lineStyle: line, label: label };
    }) };
    var opt = assign(baseOption(opts), {
      grid: { left: 4, right: 8, top: marks.length && !isNum(headMax) ? 40 : 26, bottom: 4, containLabel: true },
      xAxis: categoryX(weeks.map(function (w) { return w.label; })),
      yAxis: { type: 'value', min: 0, max: headMax, interval: headStep || undefined, splitNumber: 3, minInterval: opts.integer ? 1 : undefined, axisLabel: { formatter: function (v) { return short(v); } } },
      legend: legendOf([N.main, N.cur, N.plan, N.prev]),
      tooltip: {
        trigger: 'axis', triggerOn: 'mousemove|click', axisPointer: { type: 'shadow' },
        formatter: function (ps) {
          var i = ps[0].dataIndex, w = weeks[i], v = km[i];
          var rows = [{ color: c, label: i === cur ? N.cur : N.main, value: isNum(v) ? full(v) : null, unit: unit }];
          if (isNum(w.plan)) rows.push({ color: t.text2, dash: true, label: N.plan, value: full(w.plan), unit: unit });
          if (isNum(w.plan) && isNum(v)) rows.push({ label: N.diffPlan, value: signedFull(v - w.plan), unit: unit });
          if (hasPrev) rows.push({ color: t.text3, dash: true, label: N.prev, value: isNum(w.prev) ? full(w.prev) : null, unit: unit });
          if (isNum(w.prev) && isNum(v)) rows.push({ label: N.diffPrev, value: signedFull(v - w.prev), unit: unit });
          return C.tip(w.title || w.label, rows.concat(tipExtra(data, i)), opts.window);
        }
      },
      series: series
    });
    C.mount(f.frame, opt, assign({ legendItems: hasPlan || hasPrev ? legendItems : null }, opts));
    return opt;
  };

  /* =======================================================================
     4. zonesStacked - minutes per zone per week; each segment prints its number
     data: { weeks: [label...], zones: [[z1..z5 minutes] per week], unit: 'min',
             titles: [tooltip title...], tips: [[extra row...]...] (optional) }
       a week whose zones are all null is a gap (no zone data), never a zero bar
     opts: fmt(v) number formatter (default Serbian, no decimals), totalName ('Ukupno')
     ======================================================================= */
  C.zonesStacked = function (el, data, opts) {
    opts = opts || {};
    var f = frameOf(el), fm = F(), t = C.tokens();
    var weeks = data.weeks || [], rows = data.zones || [];
    if (!rows.length) return C.empty(f.frame, opts.empty);
    var zf = typeof opts.fmt === 'function' ? opts.fmt : function (v) { return fm.num(v, 0); };
    var totals = rows.map(function (r) { var v = nums(r); return v.length ? v.reduce(function (s, x) { return s + x; }, 0) : null; });
    if (!nums(totals).length) return C.empty(f.frame, opts.empty);
    var maxT = maxOf(nums(totals)) || 1;
    var zoneCount = maxOf(rows.map(function (r) { return r.length; })) || 5;
    /* a segment prints its number only when it is tall enough for it: ~14 px of the plot height */
    var plotH = Math.max(60, (isNum(opts.height) ? opts.height : (f.canvas.clientHeight || 200)) - 44);
    var minShare = 14 / plotH;
    /* ...and wide enough: a bar under ~24 px (a dozen weeks on a phone) keeps its numbers in the tooltip */
    var plotW = Math.max(60, (f.canvas.clientWidth || 300) - 48);
    var wideBars = Math.min(36, plotW / Math.max(1, rows.length) * 0.7) >= 24;
    var series = [], names = [], items = [];
    for (var z = 0; z < zoneCount; z++) (function (z) {
      var tone = 'zone-' + (z + 1), c = C.tone(tone), name = 'Z' + (z + 1);
      names.push(name); items.push({ name: name, tone: tone, shape: 'bar' });
      series.push({
        type: 'bar', name: name, stack: 'zone', data: rows.map(function (r) { return isNum(r[z]) ? r[z] : null; }), barMaxWidth: 36,
        itemStyle: { color: c, borderColor: t.surface1, borderWidth: 1, borderRadius: 2 },
        emphasis: { focus: 'series' },
        label: { show: opts.labels !== false && (opts.labels === true || wideBars), position: 'inside', color: t.onColor, fontFamily: t.fontDisplay, fontSize: 11, fontWeight: 700,
          formatter: function (p) { return (p.value / maxT) >= minShare ? zf(p.value) : ''; } }
      });
    })(z);
    var opt = assign(baseOption(opts), {
      grid: { left: 4, right: 8, top: 14, bottom: 4, containLabel: true },
      xAxis: categoryX(weeks),
      yAxis: { type: 'value', min: 0, splitNumber: 3, axisLabel: { formatter: function (v) { return zf(v); } } },
      legend: legendOf(names),
      tooltip: {
        trigger: 'axis', triggerOn: 'mousemove|click', axisPointer: { type: 'shadow' },
        formatter: function (ps) {
          var i = ps[0].dataIndex, r = rows[i];
          var rr = names.map(function (n, z) { return { tone: 'zone-' + (z + 1), label: n, value: isNum(r[z]) ? zf(r[z]) : null, unit: data.unit || 'min' }; }).reverse();
          rr.push({ label: opts.totalName || T('total'), value: isNum(totals[i]) ? zf(totals[i]) : null, unit: data.unit || 'min' });
          return C.tip(data.titles && data.titles[i] != null ? String(data.titles[i]) : weeks[i], rr.concat(tipExtra(data, i)), opts.window);
        }
      },
      series: series
    });
    C.mount(f.frame, opt, assign({ legendItems: items }, opts));
    return opt;
  };

  /* =======================================================================
     4b. trend - one aggregate per period (a month's median) with its spread and its count
     data: { labels | x | dates, y: [n|null...],
             low: [...], high: [...]   optional spread per point (e.g. the middle half, p25-p75)
             n: [count|null...]        how many sessions back each point, printed under its label
             few: [bool...]            a hollow point: too few sessions to read on its own
             titles, tips              optional, as in `area` }
     opts: tone ('pace'), name, unit, fmt(v), axisFmt(v, step, digits) (axis labels; it gets the
           axis step and the decimals that step needs, so every tick has one precision - default
           fmt), step (axis step), invert (pace: faster is higher), bandName, nName, axisNote(min)
     A null point is a gap (no sessions, or before the data), never a zero.
     ======================================================================= */
  C.trend = function (el, data, opts) {
    opts = opts || {};
    var f = frameOf(el), fm = F(), t = C.tokens();
    var y = data.y || [];
    if (!nums(y).length) return C.empty(f.frame, opts.empty);
    var c = C.tone(opts.tone || 'pace');
    var vf = typeof opts.fmt === 'function' ? opts.fmt : function (v) { return fm.num(v); };
    var unit = opts.unit || '';
    var name = opts.name || T('median'), bandName = opts.bandName || T('middleHalf'), nName = opts.nName || T('sessions');
    var labels = xLabels(data, y.length);
    var low = data.low || [], high = data.high || [], few = data.few || [];
    var n = Array.isArray(data.n) ? data.n : null;
    var bandAt = function (i) { return isNum(low[i]) && isNum(high[i]) && isNum(y[i]); };
    var hasBand = y.some(function (_, i) { return bandAt(i); });
    var all = nums(y);
    if (hasBand) y.forEach(function (_, i) { if (bandAt(i)) all.push(low[i], high[i]); });
    /* an honest range of the values' own size (medians of ratios live in 1,1-1,3, paces in seconds) */
    var lo = minOf(all), hi = maxOf(all), span = hi - lo || Math.abs(hi) * 0.1 || 1;
    var step = isNum(opts.step) ? opts.step : niceStep(span, 3);
    var round = function (v) { return Math.round(v / step) * step; };
    var min = round(niceFloor(lo - step * 0.5, step)), max = round(niceCeil(hi + step * 0.5, step));
    if (lo >= 0 && min < 0) min = 0;
    var digits = stepDigits(step);
    var af = typeof opts.axisFmt === 'function' ? function (v) { return opts.axisFmt(v, step, digits); } : vf;
    var note = min > 0 ? (typeof opts.axisNote === 'function' ? opts.axisNote(af(min)) : T('axisFrom', { v: af(min) })) : null;
    var series = [];
    if (hasBand) {
      series.push({ type: 'line', name: '__band_base', stack: 'band', data: y.map(function (_, i) { return bandAt(i) ? low[i] : null; }), symbol: 'none', smooth: 0.25, connectNulls: false, lineStyle: { opacity: 0 }, silent: true, tooltip: { show: false }, z: 1, legendHoverLink: false });
      series.push({ type: 'line', name: bandName, stack: 'band', data: y.map(function (_, i) { return bandAt(i) ? high[i] - low[i] : null; }), symbol: 'none', smooth: 0.25, connectNulls: false, lineStyle: { opacity: 0 }, areaStyle: { color: C.rgba(c, 0.16) }, itemStyle: { color: C.rgba(c, 0.5) }, silent: true, tooltip: { show: false }, z: 1 });
    }
    series.push({
      type: 'line', name: name, smooth: 0.25, connectNulls: false, z: 3, showSymbol: true, symbol: 'circle', symbolSize: 9,
      lineStyle: { width: 2.5, color: c }, itemStyle: { color: c, borderColor: t.surface1, borderWidth: 2 },
      data: y.map(function (v, i) { return isNum(v) ? (few[i] ? { value: v, itemStyle: { color: t.surface1, borderColor: c, borderWidth: 2 } } : v) : null; })
    });
    var lp = null; for (var i = y.length - 1; i >= 0; i--) if (isNum(y[i])) { lp = { i: i, v: y[i] }; break; }
    if (lp && !few[lp.i]) series = series.concat(halo(lp.i, lp.v, c));
    var dense = labels.length > 13;
    var axisLabel = { interval: dense ? 'auto' : 0, hideOverlap: dense, showMinLabel: true, showMaxLabel: true };
    if (n) {
      axisLabel.formatter = function (v, idx) { var k = n[idx]; return '{l|' + v + '}\n{n|' + (isNum(k) ? String(k) : fm.DASH) + '}'; };
      axisLabel.rich = {
        l: { color: t.text3, fontFamily: t.fontSans, fontSize: 11, fontWeight: 500, lineHeight: 16 },
        n: { color: t.text2, fontFamily: t.fontDisplay, fontSize: 11, fontWeight: 600, lineHeight: 16 }
      };
    }
    var opt = assign(baseOption(opts), {
      grid: { left: 4, right: 12, top: 16, bottom: 4, containLabel: true },
      xAxis: categoryX(labels, { axisLabel: axisLabel }),
      yAxis: { type: 'value', inverse: !!opts.invert, min: min, max: max, interval: step, axisLabel: { formatter: function (v) { return af(v); } } },
      legend: legendOf(hasBand ? [name, bandName] : [name]),
      tooltip: {
        trigger: 'axis', triggerOn: 'mousemove|click',
        formatter: function (ps) {
          var k = ps[0].dataIndex;
          var rows = [{ color: c, label: name, value: isNum(y[k]) ? vf(y[k]) : null, unit: unit }];
          if (hasBand) rows.push({ color: C.rgba(c, 0.5), label: bandName, value: bandAt(k) ? vf(low[k]) + '–' + vf(high[k]) : null, unit: unit });
          if (n) rows.push({ label: nName, value: isNum(n[k]) ? String(n[k]) : null });
          return C.tip(xTipTitle(data, k), rows.concat(tipExtra(data, k)), opts.window);
        }
      },
      series: series
    });
    C.mount(f.frame, opt, assign({ legendItems: hasBand ? [{ name: name, tone: opts.tone || 'pace', shape: 'line' }, { name: bandName, color: C.rgba(c, 0.5), shape: 'bar' }] : null, baselineNote: note }, opts));
    return opt;
  };

  /* =======================================================================
     5. hrTrace - heart rate over time, line coloured by zone
     data: { t: [sec...] | km: [km...], hr: [bpm|null...], zones: [z1max, z2max, z3max, z4max] }
     opts.average: the session's average HR for the dashed line (else the mean of the points)
     x is time (`t`) or distance (`km`, to share an axis with paceWithGap / altitude)
     ======================================================================= */
  C.hrTrace = function (el, data, opts) {
    opts = opts || {};
    var f = frameOf(el), fm = F(), t = C.tokens();
    var hr = data.hr || [], x = trackX(data, hr.length), tt = x.xs;
    if (!nums(hr).length) return C.empty(f.frame, opts.empty);
    var bounds = data.zones || [];
    var zc = [1, 2, 3, 4, 5].map(function (z) { return C.tone('zone-' + z); });
    var pieces = [];
    for (var i = 0; i <= bounds.length; i++) {
      var p = { color: zc[Math.min(i, 4)] };
      if (i > 0) p.gte = bounds[i - 1];
      if (i < bounds.length) p.lt = bounds[i];
      pieces.push(p);
    }
    var vals = nums(hr), lo = minOf(vals), hi = maxOf(vals);
    /* a round step (20 / 25 / 50 ...) and bounds on it, so the axis prints 4-5 labels that never collide */
    var step = niceStep(Math.max(hi - lo + 14, 1), 4);
    var min = niceFloor(lo - 8, step), max = niceCeil(hi + 6, step);
    var pts = hr.map(function (v, i) { return [tt[i], v]; });
    /* the session's own average when the screen has it (time-weighted on the server); the mean of the bins otherwise */
    var avg = isNum(opts.average) ? opts.average : mean(hr);
    var maxIdx = hr.indexOf(hi);
    var opt = assign(baseOption(opts), {
      grid: assign({ left: 4, right: 30, top: 16, bottom: 4, containLabel: true }, opts.grid),
      xAxis: trackAxis(x),
      yAxis: { type: 'value', min: min, max: max, interval: step, axisLabel: { formatter: function (v) { return fm.num(v, 0); } } },
      visualMap: { show: false, type: 'piecewise', dimension: 1, seriesIndex: 0, pieces: pieces, outOfRange: { color: zc[0] } },
      tooltip: {
        trigger: 'axis', triggerOn: 'mousemove|click', position: besidePointer,
        formatter: function (ps) {
          var p = ps[0]; if (!p) return '';
          var v = p.value[1], z = 1; for (var k = 0; k < bounds.length; k++) if (v >= bounds[k]) z = k + 2;
          return C.tip(trackTitle(x, p.value[0]), [{ tone: 'zone-' + z, label: T('hrZone', { z: z }), value: fm.num(v, 0), unit: T('bpm') }], opts.window);
        }
      },
      series: [{
        type: 'line', name: T('hr'), data: pts, smooth: 0.2, symbol: 'none', connectNulls: false, sampling: 'lttb', z: 3,
        lineStyle: { width: 2 }, areaStyle: { opacity: 0.16 },
        markLine: {
          silent: true, symbol: 'none', animation: false,
          data: bounds.map(function (b, k) { return { yAxis: b, label: { formatter: 'Z' + (k + 2), position: 'end', color: C.rgba(zc[k + 1], 0.95), fontSize: 10, fontWeight: 700 }, lineStyle: { color: C.rgba(zc[k + 1], 0.45), type: [2, 4], width: 1 } }; })
            .concat(isNum(avg) ? [{ yAxis: avg, label: pill({ formatter: T('avgMark', { v: fm.num(avg, 0) }), position: 'insideStartTop', color: t.text2, fontSize: 11, fontWeight: 600 }), lineStyle: { color: t.text3, type: [4, 4], width: 1 } }] : [])
        },
        markPoint: maxIdx >= 0 ? { silent: true, symbol: 'circle', symbolSize: 8, animation: false, data: [{ coord: [tt[maxIdx], hi], itemStyle: { color: zc[4], borderColor: t.surface1, borderWidth: 2 }, label: { show: true, position: 'top', formatter: T('maxMark', { v: fm.num(hi, 0) }), color: t.text1, fontFamily: t.fontDisplay, fontSize: 11, fontWeight: 700 } }] } : undefined
      }]
    });
    C.mount(f.frame, opt, assign({ baselineNote: T('hrAxis', { lo: fm.num(min, 0), hi: fm.num(max, 0), unit: T('bpm') }) }, opts));
    return opt;
  };

  /* =======================================================================
     6. paceWithGap - pace line + GAP dashed, inverted axis (faster is higher)
     data: { km: [distance...] | t: [sec...], pace: [sec/km|null...], gap: [sec/km|null...] }
     opts.average / opts.averageGap: the session's own pace and GAP (else the mean of the points)
     ======================================================================= */
  C.paceWithGap = function (el, data, opts) {
    opts = opts || {};
    var f = frameOf(el), fm = F(), t = C.tokens();
    var pace = data.pace || [], gap = data.gap || [], x = trackX(data, pace.length), km = x.xs;
    if (!nums(pace).length) return C.empty(f.frame, opts.empty);
    var c = C.tone(opts.tone || 'pace');
    var all = nums(pace).concat(nums(gap)), lo = minOf(all), hi = maxOf(all);
    /* 30 s steps for a steady run; a wider span (walk breaks, hills) takes 1, 2 or 5 min steps */
    var span = hi - lo + 20, pstep = span <= 180 ? 30 : span <= 360 ? 60 : span <= 720 ? 120 : 300;
    var min = niceFloor(lo - 10, pstep), max = niceCeil(hi + 10, pstep);
    var pts = function (arr) { return arr.map(function (v, i) { return [km[i], v]; }); };
    /* the session's own averages when given (moving pace, GAP from the server); the mean of the bins otherwise */
    var avgP = isNum(opts.average) ? opts.average : mean(pace), avgG = isNum(opts.averageGap) ? opts.averageGap : mean(gap);
    var N = { pace: opts.name || T('pace'), gap: opts.gapName || T('gap') };
    var series = [
      { type: 'line', name: N.pace, data: pts(pace), smooth: 0.25, symbol: 'none', connectNulls: false, sampling: 'lttb', z: 3, lineStyle: { width: 2.5, color: c }, itemStyle: { color: c }, areaStyle: { color: gradient(c, 0.3, 0), origin: 'end' },
        markLine: isNum(avgP) ? { silent: true, symbol: 'none', animation: false, data: [{ yAxis: avgP, label: pill({ formatter: T('avgMark', { v: fm.pace(avgP) }), position: 'insideEndTop', color: t.text2, fontSize: 11, fontWeight: 600 }), lineStyle: { color: t.text3, type: [4, 4] } }] } : undefined }
    ];
    if (nums(gap).length) series.push({ type: 'line', name: N.gap, data: pts(gap), smooth: 0.25, symbol: 'none', connectNulls: false, sampling: 'lttb', z: 4, lineStyle: { width: 2, color: C.rgba(c, 0.85), type: [5, 5] }, itemStyle: { color: c } });
    var opt = assign(baseOption(opts), {
      grid: assign({ left: 4, right: 10, top: 16, bottom: 4, containLabel: true }, opts.grid),
      xAxis: trackAxis(x),
      yAxis: { type: 'value', inverse: true, min: min, max: max, interval: pstep, axisLabel: { formatter: function (v) { return fm.pace(v); } } },
      legend: legendOf([N.pace, N.gap]),
      tooltip: {
        trigger: 'axis', triggerOn: 'mousemove|click', position: besidePointer,
        formatter: function (ps) {
          var i = ps[0].dataIndex;
          var rows = [{ color: c, label: N.pace, value: fm.pace(pace[i]), unit: '/km' }];
          if (nums(gap).length) rows.push({ color: c, dash: true, label: T('gapLong'), value: fm.pace(gap[i]), unit: '/km' });
          return C.tip(trackTitle(x, km[i]), rows, opts.window);
        }
      },
      series: series
    });
    C.mount(f.frame, opt, assign({ legendItems: [{ name: N.pace, tone: 'pace', shape: 'line' }, { name: N.gap, tone: 'pace', shape: 'dash' }], baselineNote: isNum(avgG) ? T('paceAxisGap', { v: fm.pace(avgG) }) : T('paceAxis') }, opts));
    return opt;
  };

  /* =======================================================================
     6b. altitude - the elevation profile of one activity
     data: { km: [km...] | t: [sec...], alt: [m|null...], grade: [pct|null...] (optional) }
     Climb tone, a soft fill from the line down; altitude has no zero, so the axis spans the
     terrain and the note under the chart says where it starts. Shares the x of hrTrace and
     paceWithGap (pass the same `km` and opts.group to move one pointer across all three).
     ======================================================================= */
  C.altitude = function (el, data, opts) {
    opts = opts || {};
    var f = frameOf(el), fm = F(), t = C.tokens();
    var alt = data.alt || [], grade = data.grade || [], x = trackX(data, alt.length), xs = x.xs;
    if (!nums(alt).length) return C.empty(f.frame, opts.empty);
    var c = C.tone(opts.tone || 'climb');
    var v = nums(alt), lo = minOf(v), hi = maxOf(v);
    var step = niceStep(Math.max(hi - lo, 12), 3);
    var min = niceFloor(lo - step * 0.3, step), max = niceCeil(hi + step * 0.3, step);
    var pts = alt.map(function (a, i) { return [xs[i], a]; });
    var hiIdx = alt.indexOf(hi);
    var opt = assign(baseOption(opts), {
      grid: assign({ left: 4, right: 10, top: 16, bottom: 4, containLabel: true }, opts.grid),
      xAxis: trackAxis(x),
      yAxis: { type: 'value', min: min, max: max, interval: step, axisLabel: { formatter: function (val) { return fm.num(val, 0); } } },
      tooltip: {
        trigger: 'axis', triggerOn: 'mousemove|click', position: besidePointer,
        formatter: function (ps) {
          var i = ps[0].dataIndex;
          var rows = [{ color: c, label: opts.name || T('elevation'), value: fm.num(alt[i], 0), unit: 'm' }];
          if (isNum(grade[i])) rows.push({ color: c, label: T('grade'), value: fm.signed(grade[i], 1), unit: '%' });
          return C.tip(trackTitle(x, xs[i]), rows, opts.window);
        }
      },
      series: [{
        type: 'line', name: opts.name || T('elevation'), data: pts, smooth: 0.3, symbol: 'none', connectNulls: false, sampling: 'lttb', z: 3,
        lineStyle: { width: 2, color: c }, itemStyle: { color: c }, areaStyle: { color: gradient(c, 0.34, 0.03), origin: 'start' },
        markPoint: hiIdx >= 0 ? { silent: true, symbol: 'circle', symbolSize: 7, animation: false, data: [{ coord: [xs[hiIdx], hi], itemStyle: { color: c, borderColor: t.surface1, borderWidth: 2 }, label: { show: true, position: 'top', formatter: fm.num(hi, 0) + ' m', color: t.text1, fontFamily: t.fontDisplay, fontSize: 11, fontWeight: 700 } }] } : undefined
      }]
    });
    C.mount(f.frame, opt, assign({ baselineNote: T('altAxis', { lo: fm.num(min, 0), hi: fm.num(max, 0) }) }, opts));
    return opt;
  };

  /* =======================================================================
     7. splitsBars - one bar per km, length = speed, colour = HR zone, pace printed
     data: { splits: [{ km, pace, zone, hr (optional), climb (m, optional), label (optional) }] }
     ======================================================================= */
  C.splitsBars = function (el, data, opts) {
    opts = opts || {};
    var f = frameOf(el), fm = F(), t = C.tokens();
    var splits = data.splits || [];
    if (!nums(splits.map(function (s) { return s.pace; })).length) return C.empty(f.frame, opts.empty);
    var paces = splits.map(function (s) { return s.pace; });
    var fastest = minOf(nums(paces)), slowest = maxOf(nums(paces));
    var speed = paces.map(function (p) { return isNum(p) && p > 0 ? 3600 / p : null; });
    var opt = assign(baseOption(opts), {
      grid: { left: 4, right: 92, top: 2, bottom: 2, containLabel: true },
      xAxis: { type: 'value', min: 0, show: false },
      yAxis: { type: 'category', inverse: true, data: splits.map(function (s) { return s.label || (fm.num(s.km, 0)); }), axisLabel: { fontFamily: t.fontDisplay, fontWeight: 600, color: t.text2, margin: 8 } },
      tooltip: {
        trigger: 'axis', triggerOn: 'mousemove|click', axisPointer: { type: 'shadow' },
        formatter: function (ps) {
          var i = ps[0].dataIndex, s = splits[i];
          var rows = [{ tone: 'zone-' + (s.zone || 1), label: T('pace'), value: fm.pace(s.pace), unit: '/km' }];
          if (isNum(s.hr)) rows.push({ tone: 'hr', label: T('hr'), value: fm.num(s.hr, 0), unit: T('bpm') });
          if (isNum(s.climb)) rows.push({ tone: 'climb', label: T('climb'), value: fm.signed(s.climb, 0), unit: 'm' });
          return C.tip(T('kmTitle', { km: s.label || fm.num(s.km, 0), z: s.zone || 1 }), rows, opts.window);
        }
      },
      series: [{
        type: 'bar', name: T('pace'), data: speed.map(function (v, i) {
          var s = splits[i], c = C.tone('zone-' + (s.zone || 1));
          return { value: v, itemStyle: { color: c, borderRadius: [0, 5, 5, 0], shadowBlur: s.pace === fastest ? 12 : 0, shadowColor: C.rgba(c, 0.6) } };
        }),
        barCategoryGap: '28%', barMaxWidth: 22,
        label: { show: true, position: 'right', distance: 8, color: t.text1, fontFamily: t.fontDisplay, fontSize: 12, fontWeight: 700,
          formatter: function (p) { var s = splits[p.dataIndex]; var tag = s.pace === fastest ? '  ' + T('fastest') : s.pace === slowest ? '  ' + T('slowest') : ''; return '{v|' + fm.pace(s.pace) + '}{t|' + tag + '}'; },
          rich: { v: { color: t.text1, fontFamily: t.fontDisplay, fontSize: 12, fontWeight: 700 }, t: { color: t.text3, fontFamily: t.fontSans, fontSize: 10, fontWeight: 600 } } },
        z: 3
      }]
    });
    C.mount(f.frame, opt, assign({ height: splits.length * 30 + 8, forceHeight: true }, opts));
    return opt;
  };

  /* =======================================================================
     8. calendarHeatmap - weeks x weekdays, one hue ramp from --tone
     data: { start: ISO (a Monday), values: [n|null... one per day], today: ISO }
     ======================================================================= */
  C.calendarHeatmap = function (el, data, opts) {
    opts = opts || {};
    var f = frameOf(el), fm = F(), t = C.tokens();
    var vals = data.values || [];
    if (!vals.length) return C.empty(f.frame, opts.empty);
    var tone = opts.tone || 'fatigue', c = C.tone(tone);
    var start = fm.toDate(data.start);
    var weeks = Math.ceil(vals.length / 7);
    var cells = [], base = [], months = [], todayCell = null;
    var todayKey = data.today ? fm.toDate(data.today).toDateString() : null;
    for (var i = 0; i < vals.length; i++) {
      var d = new Date(start.getFullYear(), start.getMonth(), start.getDate() + i);
      var w = Math.floor(i / 7), wd = i % 7;
      base.push([w, wd, 0]);
      if (isNum(vals[i])) cells.push({ value: [w, wd, vals[i]], date: d });
      if (wd === 0) months.push(d.getDate() <= 7 ? fm.month(d) : '');
      if (todayKey && d.toDateString() === todayKey) todayCell = [w, wd];
    }
    var hi = maxOf(nums(vals)) || 1;
    var opt = assign(baseOption(opts), {
      grid: { left: 4, right: 4, top: 22, bottom: 2, containLabel: true },
      xAxis: { type: 'category', position: 'top', data: months, axisLabel: { interval: 0, margin: 6 }, splitLine: { show: false } },
      yAxis: { type: 'category', inverse: true, data: [0, 1, 2, 3, 4, 5, 6].map(function (k) { var s = fm.weekday1(new Date(start.getFullYear(), start.getMonth(), start.getDate() + k)); return s.charAt(0).toUpperCase() + s.slice(1); }), axisLabel: { margin: 6, fontWeight: 600 } },
      visualMap: { show: false, min: 0, max: hi, seriesIndex: 1, inRange: { color: [C.rgba(c, 0.22), C.rgba(c, 0.6), c] } },
      tooltip: {
        trigger: 'item', triggerOn: 'mousemove|click',
        formatter: function (p) {
          if (p.seriesIndex !== 1) return '';
          var cell = cells[p.dataIndex];
          return C.tip(fm.dateWeekday(cell.date), [{ color: c, label: opts.name || T('load'), value: fm.num(cell.value[2], 0), unit: opts.unit || '' }], opts.window);
        }
      },
      series: [
        { type: 'heatmap', name: '__empty', data: base, silent: true, itemStyle: { color: t.surface3, borderColor: t.surface1, borderWidth: 2, borderRadius: 4 }, emphasis: { disabled: true }, z: 1 },
        { type: 'heatmap', name: opts.name || T('load'), data: cells, itemStyle: { borderColor: t.surface1, borderWidth: 2, borderRadius: 4 }, emphasis: { itemStyle: { borderColor: t.text1 } }, z: 2 },
        todayCell ? { type: 'scatter', silent: true, symbol: 'roundRect', data: [todayCell], symbolSize: function () { return [0, 0]; }, z: 3, tooltip: { show: false } } : null
      ].filter(Boolean)
    });
    var fit = function (width) {
      var cell = Math.max(14, Math.min(40, (width - 24) / weeks));
      setHeight(f.frame, cell * 7 + 24, { forceHeight: true });
      if (todayCell) { var inst = echarts.getInstanceByDom(f.canvas); if (inst) inst.setOption({ series: [{}, {}, { symbolSize: [cell - 3, cell - 3], itemStyle: { color: 'transparent', borderColor: t.accent, borderWidth: 2 } }] }); }
    };
    fitters.set(f.canvas, fit);
    C.mount(f.frame, opt, assign({ height: Math.max(14, Math.min(40, (f.canvas.clientWidth - 24) / weeks)) * 7 + 24, forceHeight: true }, opts));
    fit(f.canvas.clientWidth || 320);
    return opt;
  };

  /* =======================================================================
     9. macroDonut - protein / carbs / fat ring, kcal in the centre
     data: { protein: g, carbs: g, fat: g, kcal: n, goal: n }
     ======================================================================= */
  C.macroDonut = function (el, data, opts) {
    opts = opts || {};
    var f = frameOf(el), fm = F(), t = C.tokens();
    var macros = [
      { name: T('protein'), tone: 'protein', g: data.protein, kcalPerG: 4 },
      { name: T('carbs'), tone: 'carbs', g: data.carbs, kcalPerG: 4 },
      { name: T('fat'), tone: 'fat', g: data.fat, kcalPerG: 9 }
    ];
    if (!nums(macros.map(function (m) { return m.g; })).length) return C.empty(f.frame, opts.empty);
    var total = macros.reduce(function (s, m) { return s + (isNum(m.g) ? m.g * m.kcalPerG : 0); }, 0) || 1;
    var kcal = isNum(data.kcal) ? data.kcal : Math.round(total);
    var opt = assign(baseOption(opts), {
      tooltip: { trigger: 'item', triggerOn: 'mousemove|click', formatter: function (p) { var m = macros[p.dataIndex]; return C.tip(m.name, [{ tone: m.tone, label: T('grams'), value: fm.num(m.g, 0), unit: 'g' }, { label: T('energy'), value: fm.num(m.g * m.kcalPerG, 0), unit: 'kcal' }, { label: T('share'), value: fm.num(p.percent, 0), unit: '%' }], opts.window); } },
      title: [
        { text: fm.num(kcal, 0), left: 'center', top: '40%', textStyle: { color: t.text1, fontFamily: t.fontDisplay, fontSize: 28, fontWeight: 700 } },
        { text: isNum(data.goal) ? T('ofGoalKcal', { v: fm.num(data.goal, 0) }) : 'kcal', left: 'center', top: '58%', textStyle: { color: t.text3, fontFamily: t.fontSans, fontSize: 12, fontWeight: 500 } }
      ],
      legend: legendOf(macros.map(function (m) { return m.name; })),
      series: [{
        type: 'pie', radius: ['60%', '92%'], center: ['50%', '50%'], avoidLabelOverlap: false, padAngle: 2,
        itemStyle: { borderRadius: 6, borderColor: t.surface1, borderWidth: 0 },
        label: { show: true, position: 'inside', color: t.onColor, fontFamily: t.fontDisplay, fontSize: 11, fontWeight: 700, formatter: function (p) { return p.percent >= 10 ? fm.num(p.percent, 0) + ' %' : ''; } },
        labelLine: { show: false },
        emphasis: { scale: true, scaleSize: 4 },
        data: macros.map(function (m) { return { name: m.name, value: isNum(m.g) ? m.g * m.kcalPerG : 0, itemStyle: { color: C.tone(m.tone) } }; })
      }]
    });
    C.mount(f.frame, opt, assign({ legendItems: macros.map(function (m) { return { name: m.name, tone: m.tone, value: isNum(m.g) ? fm.num(m.g, 0) + ' g' : fm.DASH }; }), height: 200 }, opts));
    return opt;
  };

  /* =======================================================================
     10. kcalVsGoal - daily (or weekly) kcal bars against the goal line
     data: { dates: [...] | x: [label...], kcal: [n|null...], goal: n | [n|null...],
             floor: [bool...]  (a meal still waits to be costed: the bar is a floor, "≥"),
             titles: [tooltip title...], tips: [[extra row...]...] (optional) }
     A bar over its goal stays in the kcal colour, hatched - never red; a floor is hatched and
     paler. A missing day (null) is a gap, never a zero bar.
     ======================================================================= */
  function hatch(color) { return { symbol: 'rect', symbolSize: 1, dashArrayX: [1, 0], dashArrayY: [3, 3], rotation: -Math.PI / 4, color: color }; }
  C.kcalVsGoal = function (el, data, opts) {
    opts = opts || {};
    var f = frameOf(el), fm = F(), t = C.tokens();
    var kcal = data.kcal || [];
    if (!nums(kcal).length) return C.empty(f.frame, opts.empty);
    var c = C.tone(opts.tone || 'kcal');
    var labels = data.labels || (data.dates ? data.dates.map(function (d) { return kcal.length <= 10 ? fm.weekday(d) : fm.date(d); }) : (data.x || []));
    var goals = Array.isArray(data.goal) ? data.goal : kcal.map(function () { return data.goal; });
    var floors = data.floor || [];
    var showLabels = opts.labels === true || (opts.labels !== false && kcal.length <= 10);
    /* a floor is not a day's intake: it stays out of the mean */
    var avg = mean(kcal.map(function (v, i) { return floors[i] ? null : v; }));
    var lp = last(kcal);
    var isOver = function (i) { return isNum(kcal[i]) && isNum(goals[i]) && kcal[i] > goals[i]; };
    /* the average line is labelled only when no averages row already says it (the pill would sit on the bar labels) */
    var avgLabelled = !(opts.averages || f.frame.querySelector('.mp-chart__averages'));
    var opt = assign(baseOption(opts), {
      grid: { left: 4, right: 8, top: 28, bottom: 4, containLabel: true },
      xAxis: categoryX(labels),
      yAxis: { type: 'value', min: 0, splitNumber: 3, axisLabel: { formatter: function (v) { return fm.num(v, 0); } } },
      legend: legendOf([T('eaten'), T('goal')]),
      tooltip: {
        trigger: 'axis', triggerOn: 'mousemove|click', axisPointer: { type: 'shadow' },
        formatter: function (ps) {
          var i = ps[0].dataIndex, g = goals[i], v = kcal[i], floor = !!floors[i];
          var rows = [{ color: c, label: T('eaten'), value: isNum(v) ? (floor ? '≥ ' : '') + fm.num(v, 0) : null, unit: 'kcal' }];
          if (isNum(g)) {
            rows.push({ color: t.text2, dash: true, label: T('goal'), value: fm.num(g, 0), unit: 'kcal' });
            if (isNum(v) && !floor) rows.push({ label: v > g ? T('overGoal') : T('toGoal'), value: fm.num(Math.abs(v - g), 0), unit: 'kcal' });
          }
          rows = rows.concat(tipExtra(data, i));
          var note = floor ? T('floorNote') + (opts.window ? ' · ' + opts.window : '') : opts.window;
          return C.tip(xTipTitle(data, i) || labels[i], rows, note);
        }
      },
      series: [
        { type: 'bar', name: T('eaten'), data: kcal.map(function (v, i) {
            var today = lp && i === lp.i, floor = !!floors[i], over = !floor && isOver(i);
            var style = { color: floor ? C.rgba(c, 0.38) : today ? c : C.rgba(c, 0.66), shadowBlur: today && !floor ? 14 : 0, shadowColor: C.rgba(c, 0.55) };
            if (floor) style.decal = hatch(C.rgba(c, 0.9));
            else if (over) style.decal = hatch(C.rgba(t.surface1, 0.5));
            return { value: v, itemStyle: style, label: today ? { color: c, fontSize: 12, fontWeight: 700 } : undefined };
          }), barMaxWidth: 30, itemStyle: { borderRadius: [5, 5, 0, 0] },
          /* values above the bars (never on the goal line); today's in the tone, the rest text-2; a floor reads "≥" */
          label: { show: showLabels, position: 'top', distance: 4, color: t.text2, fontFamily: t.fontDisplay, fontSize: 11, fontWeight: 600, backgroundColor: t.surface1, padding: [1, 3], borderRadius: 3, formatter: function (p) { return (floors[p.dataIndex] ? '≥ ' : '') + fm.num(p.value, 0); } },
          labelLayout: { hideOverlap: true }, z: 5,
          /* the average line only when it can carry its own label; with an averages row the number is already in the head */
          markLine: isNum(avg) && avgLabelled ? { silent: true, symbol: 'none', animation: false, data: [{ yAxis: avg, label: pill({ formatter: T('avgMark', { v: fm.num(avg, 0) }), position: 'insideStartTop', color: t.text3, fontSize: 10 }), lineStyle: { color: C.rgba(t.text3, 0.6), type: [2, 4] } }] } : undefined },
        { type: 'line', name: T('goal'), data: goals, step: 'middle', symbol: 'none', connectNulls: false, lineStyle: { color: t.text2, width: 1.5, type: [5, 4] }, itemStyle: { color: t.text2 }, z: 4, tooltip: { show: false } }
      ]
    });
    C.mount(f.frame, opt, assign({ legendItems: [{ name: T('eaten'), tone: 'kcal', shape: 'bar' }, { name: T('goal'), color: t.text2, shape: 'dash' }] }, opts));
    return opt;
  };

  /* =======================================================================
     11. weightTrend - daily points + 7-day moving average
     data: { dates: [...], weight: [kg|null...], avg7: [kg|null...] (computed when absent) }
     opts.connect: false leaves a gap in the average where it has no measurement (a null avg7)
     ======================================================================= */
  function movingAvg(arr, n) {
    return arr.map(function (_, i) {
      var w = nums(arr.slice(Math.max(0, i - n + 1), i + 1));
      return w.length >= Math.min(3, n) ? w.reduce(function (s, v) { return s + v; }, 0) / w.length : null;
    });
  }
  C.weightTrend = function (el, data, opts) {
    opts = opts || {};
    var f = frameOf(el), fm = F(), t = C.tokens();
    var w = data.weight || [];
    if (!nums(w).length) return C.empty(f.frame, opts.empty);
    var c = C.tone(opts.tone || 'weight');
    var avg = data.avg7 || movingAvg(w, 7);
    var labels = dateLabels(data.dates);
    var yr = yRange(nums(w).concat(nums(avg)), assign({ fmt: function (v) { return fm.num(v, 1); } }, opts));
    var lp = last(avg);
    var series = [
      { type: 'scatter', name: T('measurements'), data: w, symbolSize: 7, itemStyle: { color: C.rgba(c, 0.55) }, z: 2 },
      { type: 'line', name: T('avg7'), data: avg, smooth: 0.4, symbol: 'none', connectNulls: opts.connect !== false, lineStyle: { width: 2.5, color: c }, itemStyle: { color: c }, areaStyle: { color: gradient(c, 0.18, 0) }, z: 3 }
    ];
    if (lp) series = series.concat(halo(lp.i, lp.v, c));
    var opt = assign(baseOption(opts), {
      grid: { left: 4, right: 24, top: 16, bottom: 4, containLabel: true },
      xAxis: categoryX(labels, { boundaryGap: false }),
      yAxis: { type: 'value', min: yr.min, max: yr.max, splitNumber: 3, axisLabel: { formatter: function (v) { return fm.num(v, 1); } } },
      legend: legendOf([T('measurements'), T('avg7')]),
      tooltip: {
        trigger: 'axis', triggerOn: 'mousemove|click',
        formatter: function (ps) {
          var i = ps[0].dataIndex;
          return C.tip(xTipTitle(data, i), [{ color: c, label: T('measurement'), value: fm.num(w[i], 1), unit: 'kg' }, { color: c, dash: true, label: T('avg7'), value: fm.num(avg[i], 1), unit: 'kg' }], opts.window);
        }
      },
      series: series
    });
    C.mount(f.frame, opt, assign({ legendItems: [{ name: T('measurements'), tone: 'weight', shape: 'dot' }, { name: T('avg7'), tone: 'weight', shape: 'line' }], baselineNote: yr.note }, opts));
    return opt;
  };

  /* =======================================================================
     12. sleepHrv - two lanes: HRV line inside its normal band, sleep bars
     data: { dates, hrv: [ms|null], hrvRange: {low, high}, sleep: [hours|null], sleepGoal: hours }
     ======================================================================= */
  C.sleepHrv = function (el, data, opts) {
    opts = opts || {};
    var f = frameOf(el), fm = F(), t = C.tokens();
    var hrv = data.hrv || [], sleep = data.sleep || [];
    if (!nums(hrv).length && !nums(sleep).length) return C.empty(f.frame, opts.empty);
    var c = C.tone(opts.tone || 'recovery');
    var labels = dateLabels(data.dates);
    var lanes = []; if (hrv.length) lanes.push('hrv'); if (sleep.length) lanes.push('sleep');
    var n = lanes.length;
    opts = withHeight(f, opts, n * 124 + 16);
    var L = laneLayout(f, n, opts, 24, 16, 22);
    var grids = [], xAxes = [], yAxes = [], series = [], titles = [];
    lanes.forEach(function (key, i) {
      var lane = L.lanes[i], top = lane.titleTop;
      grids.push({ left: 4, right: 24, top: lane.top, height: lane.height, containLabel: true });
      xAxes.push(categoryX(labels, { gridIndex: i, boundaryGap: key === 'sleep', show: i === n - 1, axisLabel: { showMinLabel: true, showMaxLabel: true } }));
      if (key === 'hrv') {
        var all = nums(hrv); if (data.hrvRange) all.push(data.hrvRange.low, data.hrvRange.high);
        var yr = yRange(all, { fmt: function (v) { return fm.num(v, 0); } });
        yAxes.push({ type: 'value', gridIndex: i, min: yr.min, max: yr.max, splitNumber: 2, axisLabel: { fontSize: 10, formatter: function (v) { return fm.num(v, 0); } } });
        var lp = last(hrv);
        titles.push({ text: T('hrvTitle').toUpperCase(), left: 6, top: top + 2, textStyle: { color: t.text2, fontSize: 10, fontWeight: 600, letterSpacing: 1 } });
        titles.push({ text: lp ? fm.num(lp.v, 0) + ' ms' : fm.DASH, right: 10, top: top - 2, textStyle: { color: lp ? c : t.textDisabled, fontFamily: t.fontDisplay, fontSize: 15, fontWeight: 700 } });
        series.push({
          type: 'line', name: T('hrv'), xAxisIndex: i, yAxisIndex: i, data: hrv, smooth: 0.3, symbol: 'none', connectNulls: false, z: 3,
          lineStyle: { width: 2.5, color: c }, itemStyle: { color: c },
          markArea: data.hrvRange ? { silent: true, itemStyle: { color: C.rgba(c, 0.12) }, label: { show: true, position: 'insideBottomLeft', color: C.rgba(c, 0.95), fontSize: 10, fontWeight: 600, formatter: T('yourRange', { lo: fm.num(data.hrvRange.low, 0), hi: fm.num(data.hrvRange.high, 0) }) }, data: [[{ yAxis: data.hrvRange.low }, { yAxis: data.hrvRange.high }]] } : undefined
        });
        if (lp) series = series.concat(halo(lp.i, lp.v, c, { xAxisIndex: i, yAxisIndex: i }));
      } else {
        yAxes.push({ type: 'value', gridIndex: i, min: 0, max: Math.max(9, niceCeil(maxOf(nums(sleep)) || 8, 1)), interval: 3, axisLabel: { fontSize: 10, formatter: function (v) { return fm.num(v, 0) + ' h'; } } });
        var ls = last(sleep);
        titles.push({ text: T('sleepTitle').toUpperCase(), left: 6, top: top + 2, textStyle: { color: t.text2, fontSize: 10, fontWeight: 600, letterSpacing: 1 } });
        titles.push({ text: ls ? fm.hours(ls.v) + ' h' : fm.DASH, right: 10, top: top - 2, textStyle: { color: ls ? c : t.textDisabled, fontFamily: t.fontDisplay, fontSize: 15, fontWeight: 700 } });
        series.push({
          type: 'bar', name: T('sleep'), xAxisIndex: i, yAxisIndex: i, data: sleep.map(function (v, k) { return { value: v, itemStyle: { color: ls && k === ls.i ? c : C.rgba(c, 0.55), shadowBlur: ls && k === ls.i ? 12 : 0, shadowColor: C.rgba(c, 0.6) } }; }), barMaxWidth: 18, itemStyle: { borderRadius: [4, 4, 0, 0] }, z: 2,
          markLine: isNum(data.sleepGoal) ? { silent: true, symbol: 'none', animation: false, data: [{ yAxis: data.sleepGoal, label: pill({ formatter: T('goalMark', { v: fm.hours(data.sleepGoal) }), position: 'insideEndTop', color: t.text3, fontSize: 10 }), lineStyle: { color: t.border3, type: [4, 4] } }] } : undefined
        });
      }
    });
    var opt = assign(baseOption(opts), {
      grid: grids, xAxis: xAxes, yAxis: yAxes, title: titles, series: series,
      axisPointer: { link: [{ xAxisIndex: 'all' }] },
      legend: legendOf([T('hrv'), T('sleep')]),
      tooltip: {
        trigger: 'axis', triggerOn: 'mousemove|click',
        formatter: function (ps) {
          var i = ps[0].dataIndex, rows = [];
          if (hrv.length) rows.push({ color: c, label: T('hrv'), value: fm.num(hrv[i], 0), unit: 'ms' });
          if (sleep.length) rows.push({ color: C.rgba(c, 0.6), label: T('sleep'), value: fm.hours(sleep[i]), unit: 'h' });
          var note = opts.window; if (data.hrvRange && isNum(hrv[i])) note = T(hrv[i] < data.hrvRange.low ? 'hrvBelow' : hrv[i] > data.hrvRange.high ? 'hrvAbove' : 'hrvIn') + (opts.window ? ' · ' + opts.window : '');
          return C.tip(xTipTitle(data, i), rows, note);
        }
      }
    });
    C.mount(f.frame, opt, opts);
    return opt;
  };

  /* =======================================================================
     13. racePrediction - one lane per distance: band low–high, prediction, PB
     data: { targets: [{ name, km, pred, low, high, pb }] }   (all times in seconds)
     ======================================================================= */
  C.racePrediction = function (el, data, opts) {
    opts = opts || {};
    var f = frameOf(el), fm = F(), t = C.tokens();
    var targets = (data.targets || []).filter(function (x) { return isNum(x.pred); });
    if (!targets.length) return C.empty(f.frame, opts.empty);
    var c = C.tone(opts.tone || 'prediction');
    var n = targets.length;
    opts = assign(withHeight(f, opts, n * 86), { forceHeight: true });
    var L = laneLayout(f, n, opts, 30, 14, 14);
    var grids = [], xAxes = [], yAxes = [], series = [], titles = [];
    targets.forEach(function (r, i) {
      var lane = L.lanes[i];
      var lo = isNum(r.low) ? r.low : r.pred, hi = isNum(r.high) ? r.high : r.pred;
      var all = [lo, hi, r.pred]; if (isNum(r.pb)) all.push(r.pb);
      var span = Math.max(maxOf(all) - minOf(all), r.pred * 0.06);
      var min = minOf(all) - span * 0.45, max = maxOf(all) + span * 0.45;
      grids.push({ left: 8, right: 8, top: lane.top, height: lane.height, containLabel: false });
      xAxes.push({ type: 'value', gridIndex: i, min: min, max: max, show: false });
      yAxes.push({ type: 'category', gridIndex: i, data: [''], show: false });
      titles.push({ text: r.name + (isNum(r.km) ? '  ·  ' + fm.num(r.km, 1) + ' km' : ''), left: 6, top: lane.titleTop + 6, textStyle: { color: t.text1, fontSize: 13, fontWeight: 600 } });
      titles.push({ text: fm.dur(r.pred), right: 6, top: lane.titleTop + 2, textStyle: { color: c, fontFamily: t.fontDisplay, fontSize: 18, fontWeight: 700 } });
      // track
      series.push({ type: 'bar', name: 'track', xAxisIndex: i, yAxisIndex: i, silent: true, tooltip: { show: false }, stack: 'tr' + i, data: [min], itemStyle: { color: 'transparent' }, barWidth: 8, animation: false });
      series.push({ type: 'bar', name: 'track2', xAxisIndex: i, yAxisIndex: i, silent: true, tooltip: { show: false }, stack: 'tr' + i, data: [max - min], itemStyle: { color: t.surface3, borderRadius: 4 }, barWidth: 8, animation: false });
      // band
      series.push({ type: 'bar', name: 'base', xAxisIndex: i, yAxisIndex: i, silent: true, tooltip: { show: false }, stack: 'b' + i, data: [lo], itemStyle: { color: 'transparent' }, barWidth: 8 });
      series.push({ type: 'bar', name: T('range'), xAxisIndex: i, yAxisIndex: i, stack: 'b' + i, data: [hi - lo], itemStyle: { color: C.rgba(c, 0.45), borderRadius: 4 }, barWidth: 8, z: 2,
        label: { show: true, position: 'bottom', distance: 12, color: t.text3, fontFamily: t.fontDisplay, fontSize: 11, fontWeight: 600, formatter: fm.dur(lo) + '  –  ' + fm.dur(hi) },
        tooltip: { formatter: function () { return C.tip(r.name, [{ color: c, label: T('prediction'), value: fm.dur(r.pred) }, { color: C.rgba(c, 0.5), label: T('range'), value: fm.dur(lo) + ' – ' + fm.dur(hi) }, isNum(r.pb) ? { color: t.text2, label: T('pb'), value: fm.dur(r.pb) } : null], r.basis || opts.window); } } });
      // prediction point
      series = series.concat(halo(r.pred, 0, c, { xAxisIndex: i, yAxisIndex: i }));
      // PB
      if (isNum(r.pb)) series.push({ type: 'scatter', name: T('pb'), xAxisIndex: i, yAxisIndex: i, data: [[r.pb, 0]], symbol: 'diamond', symbolSize: 11, itemStyle: { color: t.text1, borderColor: t.surface1, borderWidth: 2 }, z: 8,
        label: { show: true, position: 'top', distance: 8, color: t.text2, fontFamily: t.fontSans, fontSize: 10, fontWeight: 600, formatter: T('pbMark', { v: fm.dur(r.pb) }) },
        tooltip: { formatter: function () { return C.tip(r.name, [{ color: t.text1, label: T('pb'), value: fm.dur(r.pb) }, { color: c, label: T('prediction'), value: fm.dur(r.pred) }, { label: T('difference'), value: (r.pred <= r.pb ? '−' : '+') + fm.dur(Math.abs(r.pred - r.pb)) }]); } } });
    });
    var opt = assign(baseOption(opts), {
      grid: grids, xAxis: xAxes, yAxis: yAxes, title: titles, series: series,
      tooltip: { trigger: 'item', triggerOn: 'mousemove|click' }
    });
    C.mount(f.frame, opt, assign({ legendItems: [{ name: T('prediction'), tone: 'prediction', shape: 'dot' }, { name: T('predictionRange'), tone: 'prediction', shape: 'bar' }, { name: T('pb'), color: t.text1, shape: 'diamond' }] }, opts, { legendStatic: true }));
    return opt;
  };

  /* =======================================================================
     liftProgress - one movement over time: a single line of its best
     data: { dates: [ISO...] (oldest first), y: [value|null...] (the estimated maximum, or each
             session's best set, in the chart's unit; null = nothing to plot that day: the line
             stops there, never a zero),
             breaks: [bool...] (optional; true = the line does not reach this point from the one
             before it: the pause between them was too long to join),
             mark: { date: ISO, value, label } (optional: the best real set of the window, a gold
             dot with its label over it, or under it where the line passes above the dot),
             titles, tips (optional) }
     opts: tone ('strength'), name, unit, fmt, tipFmt (the tooltip's value where it is written
           otherwise than on the axis: an estimate rounded and marked, "≈ 142"; default fmt),
           from / to (ISO dates: the ends of the x axis,
           default the first and the last date), window, empty, axisNote(min) (the note of an
           axis that does not start at 0 is printed only when this is given: the axis is
           labelled, and the card this chart lives in carries no other words)
     Time runs evenly along x, so a pause is as wide as it was long; the ticks are month starts,
     or weeks when the window is two months or less. The line is never smoothed (every corner is
     a session) and has a soft fade under it, a dot on the latest point and a small dot on any
     point that stands alone between two pauses.
     ======================================================================= */
  var DAY_MS = 864e5;
  function dayNo(d) { var x = F().toDate(d); return Math.round(Date.UTC(x.getFullYear(), x.getMonth(), x.getDate()) / DAY_MS); }
  function dayDate(n) { var u = new Date(n * DAY_MS); return new Date(u.getUTCFullYear(), u.getUTCMonth(), u.getUTCDate()); }
  /** The ticks of a date axis, in day numbers: month starts thinned to what the width holds, or
      whole weeks back from the end when the window is two months or less. */
  function dateTicks(from, to, width) {
    var fm = F(), out = [], span = to - from, d;
    if (span <= 62) {
      var step = span <= 35 ? 7 : 14;
      for (d = to; d >= from; d -= step) out.unshift({ x: d, text: fm.date(dayDate(d)) });
      return out;
    }
    var a = dayDate(from), m = new Date(a.getFullYear(), a.getMonth(), 1), months = [];
    for (;;) { d = dayNo(m); if (d > to) break; if (d >= from) months.push(m); m = new Date(m.getFullYear(), m.getMonth() + 1, 1); }
    var every = Math.max(1, Math.ceil(months.length / Math.max(2, Math.floor(width / 38))));
    months.forEach(function (mm, i) { if ((months.length - 1 - i) % every === 0) out.push({ x: dayNo(mm), text: fm.month(mm) }); });
    return out;
  }
  /** The pixels to the right of liftProgress's plot. */
  var GRID_RIGHT = 14;
  var ruler = null;
  /** The width of a text on the canvas, in pixels; `font` as in CSS. */
  function textWidth(text, font) {
    ruler = ruler || document.createElement('canvas').getContext('2d');
    ruler.font = font;
    return ruler.measureText(text).width;
  }
  C.liftProgress = function (el, data, opts) {
    opts = opts || {};
    var f = frameOf(el), fm = F(), t = C.tokens();
    var y = data.y || [], dates = data.dates || [];
    var known = [];
    y.forEach(function (v, i) { if (isNum(v) && dates[i] != null) known.push(i); });
    if (!known.length) return C.empty(f.frame, opts.empty);
    var tone = opts.tone || 'strength', c = C.tone(tone), gold = C.tone('gold');
    var vf = typeof opts.fmt === 'function' ? opts.fmt : function (v) { return fm.num(v); };
    var tf = typeof opts.tipFmt === 'function' ? opts.tipFmt : vf;
    var unit = opts.unit || '';
    var name = opts.name || T('value');
    var breaks = Array.isArray(data.breaks) ? data.breaks : [];
    var xs = dates.map(function (d) { return d == null ? null : dayNo(d); });
    /* runs of points the line joins: a pause (breaks[i]) or a day without a value ends one */
    var runs = [], run = [];
    known.forEach(function (i, k) {
      if (k > 0 && (breaks[i] || known[k - 1] !== i - 1)) { runs.push(run); run = []; }
      run.push(i);
    });
    runs.push(run);
    var lastI = known[known.length - 1];
    var from = opts.from != null ? dayNo(opts.from) : xs[known[0]];
    var to = opts.to != null ? dayNo(opts.to) : xs[lastI];
    if (to - from < 6) { from -= 3; to += 3; }
    var mark = data.mark && isNum(data.mark.value) && data.mark.date != null ? { x: dayNo(data.mark.date), v: data.mark.value, label: data.mark.label == null ? vf(data.mark.value) : String(data.mark.label) } : null;
    if (mark && (mark.x < from || mark.x > to)) mark = null;
    /* an even scale: round steps from a round floor (zero when the values spread over most of
       the way down to it), with a little air above the highest point for the mark's label */
    var vals = known.map(function (i) { return y[i]; }).concat(mark ? [mark.v] : []);
    var lo = minOf(vals), hi = maxOf(vals), fromZero = opts.baseline === 0 || lo <= 0 || (hi - lo) / hi > 0.45;
    var step = niceStep(fromZero ? hi : Math.max(hi - lo, hi * 0.08), 3);
    var yMin = fromZero ? Math.min(0, niceFloor(lo, step)) : Math.max(0, niceFloor(lo - step * 0.25, step));
    var yMax = niceCeil(hi + step * 0.25, step);
    /* the line's height where the mark stands (between two joined points), null where there is no line */
    var lineAt = function (x) {
      for (var r = 0; r < runs.length; r++) {
        for (var k = 0; k < runs[r].length; k++) {
          var i = runs[r][k], j = runs[r][k + 1];
          if (xs[i] === x) return y[i];
          if (j != null && xs[i] < x && x < xs[j]) return y[i] + (y[j] - y[i]) * (x - xs[i]) / (xs[j] - xs[i]);
        }
      }
      return null;
    };
    var series = runs.filter(function (r) { return r.length > 1; }).map(function (r) {
      return {
        type: 'line', name: name, data: r.map(function (i) { return [xs[i], y[i], i]; }), smooth: false, symbol: 'none', z: 3,
        lineStyle: { width: 2.25, color: c }, itemStyle: { color: c }, areaStyle: { color: gradient(c, 0.3, 0) }, emphasis: { disabled: true }
      };
    });
    var lone = runs.filter(function (r) { return r.length === 1 && r[0] !== lastI; }).map(function (r) { return [xs[r[0]], y[r[0]], r[0]]; });
    if (lone.length) series.push({ type: 'scatter', name: name, data: lone, symbolSize: 6, itemStyle: { color: c, opacity: 1 }, z: 4, emphasis: { disabled: true } });
    if (mark) {
      var under = lineAt(mark.x), below = under != null && under > mark.v;
      /* the label is centred on its dot; near the right end of the axis, where only the grid's
         margin is left beside the dot, it moves inwards by what the canvas would cut off, and stays 2 px clear of its edge */
      var room = GRID_RIGHT - 2 + (to - mark.x) / (to - from) * Math.max(0, (f.canvas.clientWidth || 320) - 48);
      var inwards = Math.max(0, textWidth(mark.label, '600 11px ' + t.fontDisplay) / 2 - room);
      series.push({
        type: 'scatter', silent: true, z: 8, tooltip: { show: false }, animation: false, data: [[mark.x, mark.v]], symbolSize: 11,
        itemStyle: { color: gold, opacity: 1, borderColor: t.surface1, borderWidth: 2 },
        label: { show: true, position: below ? 'bottom' : 'top', distance: 6, offset: [-inwards, 0], formatter: mark.label, color: gold, fontFamily: t.fontDisplay, fontSize: 11, fontWeight: 600 }
      });
    }
    /* the latest point: on its own run it is the only sign of that session, so it answers the pointer */
    var lastAlone = runs[runs.length - 1].length === 1;
    series.push({ type: 'scatter', name: name, silent: !lastAlone, z: 7, tooltip: lastAlone ? undefined : { show: false }, animation: false, data: [[xs[lastI], y[lastI], lastI]], symbolSize: 10, itemStyle: { color: c, opacity: 1, borderColor: t.surface1, borderWidth: 2 }, emphasis: { disabled: true } });
    var ticks = dateTicks(from, to, (f.canvas.clientWidth || 320) - 48), tickText = {};
    ticks.forEach(function (k) { tickText[k.x] = k.text; });
    var opt = assign(baseOption(opts), {
      /* the date labels are placed by hand (customValues), so the grid leaves their line itself
         and a label that stands on an end of the axis is drawn inwards */
      grid: { left: 4, right: GRID_RIGHT, top: 26, bottom: 24, containLabel: true },
      xAxis: {
        type: 'value', min: from, max: to, splitLine: { show: false },
        axisLabel: { customValues: ticks.map(function (k) { return k.x; }), formatter: function (v) { return tickText[v] || ''; }, hideOverlap: true, alignMinLabel: ticks.length && ticks[0].x === from ? 'left' : null, alignMaxLabel: ticks.length && ticks[ticks.length - 1].x === to ? 'right' : null },
        axisPointer: { snap: true }
      },
      yAxis: { type: 'value', min: yMin, max: yMax, interval: step, axisLabel: { formatter: function (v) { return vf(v); } } },
      tooltip: {
        trigger: 'axis', triggerOn: 'mousemove|click',
        formatter: function (ps) {
          var p = ps && ps[0]; if (!p || !Array.isArray(p.value)) return '';
          var i = p.value[2];
          return C.tip(xTipTitle(data, i), [{ color: c, label: name, value: tf(y[i]), unit: unit }].concat(tipExtra(data, i)), opts.window);
        }
      },
      series: series
    });
    C.mount(f.frame, opt, assign({}, opts, { baselineNote: yMin > 0 && typeof opts.axisNote === 'function' ? opts.axisNote(vf(yMin)) : null }));
    return opt;
  };

  /* Small wrappers for the Vue layer: mount by name, update in place, destroy. */
  C.draw = function (name, el, data, opts) { if (typeof C[name] !== 'function') throw new Error('MP.charts: unknown preset ' + name); return C[name](el, data, opts); };
  C.presets = ['area', 'sparkline', 'loadLanes', 'weeklyVolume', 'zonesStacked', 'trend', 'hrTrace', 'paceWithGap', 'altitude', 'splitsBars', 'calendarHeatmap', 'macroDonut', 'kcalVsGoal', 'weightTrend', 'sleepHrv', 'racePrediction', 'liftProgress'];
})();
