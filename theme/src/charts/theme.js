/* ==========================================================================
   MyPerformance charts - THEME
   Classic script, no modules or imports, so the showcase can inline it. Loads
   after echarts.min.js, in any order with presets.js (the two only touch
   window.MP.charts at call time).

   What it gives:
     MP.charts.token('--metric-fitness')  -> '#FF8A2A'   (read from CSS at runtime, never a literal)
     MP.charts.tone('fitness')            -> '#FF8A2A'   (any data-tone name from tokens.css §4, or a colour)
     MP.charts.rgba(color, 0.2)           -> 'rgba(255,138,42,0.2)'
     MP.charts.tokens()                   -> { surface0, surface1, surface2, surface3, inset, border1..3,
                                              text1..3, textDisabled, accent, fontSans, fontDisplay, fontMono }
     MP.charts.theme()                    -> builds + registers echarts theme 'mp' once, returns it
     MP.charts.refresh()                  -> forget cached colours (after a theme switch)
     MP.charts.tip(title, rows)           -> HTML for the .mp-chart-tip tooltip
     MP.charts.fmt.*                      -> formatters (num, km, pace, dur, date ...), English
                                             until setLocale() hands them the app's own
     MP.charts.setLocale({ num, date, dateLong, weekday, weekday1, dateWeekday, month, labels })
                                          -> the language every preset prints in (see below)
     MP.charts.text(key, vars)            -> one of the presets' built-in words, in that language
     MP.charts.labelKeys()                -> every key text() knows (for a catalogue to fill)
     MP.charts.reducedMotion              -> boolean (prefers-reduced-motion)
   ========================================================================== */
(function () {
  'use strict';
  var MP = window.MP = window.MP || {};
  var C = MP.charts = MP.charts || {};

  /* ---- Token access --------------------------------------------------- */
  var cache = {};
  /* A fresh probe per read: a reused element would *transition* to the new
     colour (base.css sets transition-duration 0.01ms under reduced motion) and
     getComputedStyle would hand back the previous value. */
  function withProbe(fn) {
    var p = document.createElement('span');
    p.setAttribute('aria-hidden', 'true');
    p.className = 'mp-chart-probe';
    p.style.cssText = 'position:absolute;width:0;height:0;overflow:hidden;pointer-events:none;visibility:hidden';
    p.style.setProperty('transition', 'none', 'important');
    p.style.setProperty('animation', 'none', 'important');
    (document.body || document.documentElement).appendChild(p);
    try { return fn(p); } finally { p.remove(); }
  }
  function pad2(n) { n = Math.round(n).toString(16); return n.length < 2 ? '0' + n : n; }
  /* 'rgb(1, 2, 3)' | 'rgba(1,2,3,.5)' | 'color(srgb 0 0 0 / 1)' | '#abc' -> '#RRGGBB' */
  function toHex(c) {
    if (!c) return null;
    c = String(c).trim();
    var m;
    if ((m = /^#([0-9a-f]{3})$/i.exec(c))) return ('#' + m[1][0] + m[1][0] + m[1][1] + m[1][1] + m[1][2] + m[1][2]).toUpperCase();
    if ((m = /^#([0-9a-f]{6})([0-9a-f]{2})?$/i.exec(c))) return ('#' + m[1]).toUpperCase();
    if ((m = /^rgba?\(\s*([\d.]+)[,\s]+([\d.]+)[,\s]+([\d.]+)/i.exec(c))) return ('#' + pad2(+m[1]) + pad2(+m[2]) + pad2(+m[3])).toUpperCase();
    if ((m = /^color\(srgb\s+([\d.]+)\s+([\d.]+)\s+([\d.]+)/i.exec(c))) return ('#' + pad2(m[1] * 255) + pad2(m[2] * 255) + pad2(m[3] * 255)).toUpperCase();
    return null;
  }
  /* Resolve any CSS colour expression (var(), color-mix()) through a real element. */
  function resolveColor(expr, toneName) {
    return withProbe(function (p) {
      if (toneName) p.setAttribute('data-tone', toneName);
      p.style.color = expr;
      var c = getComputedStyle(p).color;
      return toHex(c) || c;
    });
  }
  function rgbOf(hex) {
    var h = toHex(hex);
    if (!h) return [0, 0, 0];
    return [parseInt(h.slice(1, 3), 16), parseInt(h.slice(3, 5), 16), parseInt(h.slice(5, 7), 16)];
  }

  /** A custom property, resolved to '#RRGGBB' when it is a colour, otherwise its raw string. */
  C.token = function (name) {
    if (cache[name] != null) return cache[name];
    var raw = getComputedStyle(document.documentElement).getPropertyValue(name).trim();
    var hex = toHex(raw);
    var v = hex || (/^(var|color-mix|rgb|hsl|oklab|oklch|color)\(/.test(raw) ? resolveColor('var(' + name + ')') : raw);
    cache[name] = v;
    return v;
  };
  /** The colour of a data-tone name (see tokens.css §4), or a colour string passed through. */
  C.tone = function (name) {
    if (!name) return C.token('--accent');
    if (/^(#|rgb|hsl|oklab|oklch|color\()/i.test(name)) return toHex(name) || name;
    var key = 'tone:' + name;
    if (cache[key] != null) return cache[key];
    var v = resolveColor('var(--tone)', name);
    cache[key] = v;
    return v;
  };
  C.rgba = function (color, a) {
    var c = rgbOf(C.tone(color));
    return 'rgba(' + c[0] + ',' + c[1] + ',' + c[2] + ',' + (a == null ? 1 : a) + ')';
  };
  /** Mix two colours in sRGB (t 0..1 towards b) - for ramps that stay in one hue. */
  C.mix = function (a, b, t) {
    var x = rgbOf(C.tone(a)), y = rgbOf(C.tone(b));
    return ('#' + pad2(x[0] + (y[0] - x[0]) * t) + pad2(x[1] + (y[1] - x[1]) * t) + pad2(x[2] + (y[2] - x[2]) * t)).toUpperCase();
  };
  C.refresh = function () { cache = {}; themeBuilt = null; };

  function family(prop) {
    return withProbe(function (p) {
      p.style.fontFamily = 'var(' + prop + ')';
      return getComputedStyle(p).fontFamily || 'system-ui, sans-serif';
    });
  }
  C.tokens = function () {
    if (cache.__tokens) return cache.__tokens;
    var t = cache.__tokens = {
      surface0: C.token('--surface-0'), surface1: C.token('--surface-1'), surface2: C.token('--surface-2'),
      surface3: C.token('--surface-3'), inset: C.token('--surface-inset'),
      border1: C.token('--border-1'), border2: C.token('--border-2'), border3: C.token('--border-3'),
      text1: C.token('--text-1'), text2: C.token('--text-2'), text3: C.token('--text-3'), textDisabled: C.token('--text-disabled'),
      accent: C.token('--accent'), onColor: C.token('--text-on-color'),
      fontSans: family('--font-sans'), fontDisplay: family('--font-display'), fontMono: family('--font-mono')
    };
    return t;
  };

  C.reducedMotion = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);

  /* ---- Formatters ------------------------------------------------------
     The built-in ones are English (the showcase's language). An app in more than one language
     hands its own to setLocale() - number and date formatters that read its current locale on
     every call, and every built-in word (labels) from its message catalogue - so no preset ever
     prints an English word or a decimal point in a Serbian screen. Months and days are the ones
     Intl gives for en-GB, so "Sept" has four letters. */
  var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sept', 'Oct', 'Nov', 'Dec'];
  var DAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
  var DAYS1 = ['M', 'T', 'W', 'T', 'F', 'S', 'S'];
  var DASH = '—';
  var MINUS = '−';
  function toDate(d) {
    if (d instanceof Date) return d;
    if (typeof d === 'number') return new Date(d);
    var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(d));
    if (m) return new Date(+m[1], +m[2] - 1, +m[3]);
    return new Date(d);
  }
  function isNum(v) { return typeof v === 'number' && isFinite(v); }
  function group(s) { return s.replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
  function z2(n) { return (n < 10 ? '0' : '') + n; }
  var fmt = C.fmt = {
    DASH: DASH,
    MINUS: MINUS,
    /** 2,340 · 42.2 · −0.7 ; d = decimals (default: 1 below 10 when fractional, else 0) */
    num: function (v, d) {
      if (!isNum(v)) return DASH;
      if (d == null) d = (Math.abs(v) < 10 && v % 1 !== 0) ? 1 : 0;
      if (L.num) return L.num(v, d);
      var parts = Math.abs(v).toFixed(d).split('.');
      parts[0] = group(parts[0]);
      return (v < 0 && Number(parts.join('.')) !== 0 ? MINUS : '') + parts.join('.');
    },
    /** +1.2 / −0.7 / 0 */
    signed: function (v, d) { if (!isNum(v)) return DASH; return (v > 0 ? '+' : '') + fmt.num(v, d); },
    unit: function (v, u, d) { return isNum(v) ? fmt.num(v, d) + ' ' + u : DASH; },
    km: function (v, d) { return fmt.unit(v, 'km', d == null ? 1 : d); },
    m: function (v) { return fmt.unit(v, 'm', 0); },
    kg: function (v) { return fmt.unit(v, 'kg', 1); },
    g: function (v) { return fmt.unit(v, 'g', 0); },
    kcal: function (v) { return fmt.unit(v, 'kcal', 0); },
    bpm: function (v) { return fmt.unit(v, C.text('bpm'), 0); },
    ms: function (v) { return fmt.unit(v, 'ms', 0); },
    /** 47% ; the space before the sign is the language's own, so the sign is a word (text('percent')) */
    pct: function (v, d) { return isNum(v) ? C.text('percent', { v: fmt.num(v, d == null ? 0 : d) }) : DASH; },
    /** seconds per km -> 5:12 */
    pace: function (sec) {
      if (!isNum(sec) || sec <= 0) return DASH;
      var m = Math.floor(sec / 60), s = Math.round(sec - m * 60);
      if (s === 60) { m += 1; s = 0; }
      return m + ':' + z2(s);
    },
    paceKm: function (sec) { return isNum(sec) ? fmt.pace(sec) + ' /km' : DASH; },
    /** seconds -> 1:09:17 or 47:12 */
    dur: function (sec) {
      if (!isNum(sec)) return DASH;
      sec = Math.round(sec);
      var h = Math.floor(sec / 3600), m = Math.floor((sec % 3600) / 60), s = sec % 60;
      return h > 0 ? h + ':' + z2(m) + ':' + z2(s) : m + ':' + z2(s);
    },
    /** seconds -> 1:09 h (hours and minutes, for sleep and weekly time) */
    hm: function (sec) {
      if (!isNum(sec)) return DASH;
      var h = Math.floor(sec / 3600), m = Math.round((sec % 3600) / 60);
      if (m === 60) { h += 1; m = 0; }
      return h + ':' + z2(m);
    },
    /** hours as a decimal (7.85) -> 7:51 */
    hours: function (h) { return isNum(h) ? fmt.hm(h * 3600) : DASH; },
    date: function (d) { d = toDate(d); return L.date ? L.date(d) : d.getDate() + ' ' + MONTHS[d.getMonth()]; },
    dateLong: function (d) { d = toDate(d); return L.dateLong ? L.dateLong(d) : d.getDate() + ' ' + MONTHS[d.getMonth()] + ' ' + d.getFullYear(); },
    weekday: function (d) { d = toDate(d); return L.weekday ? L.weekday(d) : DAYS[(d.getDay() + 6) % 7]; },
    weekday1: function (d) { d = toDate(d); return L.weekday1 ? L.weekday1(d) : DAYS1[(d.getDay() + 6) % 7]; },
    dateWeekday: function (d) { return L.dateWeekday ? L.dateWeekday(toDate(d)) : fmt.weekday(d) + ' ' + fmt.date(d); },
    month: function (d) { d = toDate(d); return L.month ? L.month(d) : MONTHS[d.getMonth()]; },
    toDate: toDate,
    isNum: isNum,
    months: MONTHS,
    days: DAYS
  };

  /* ---- The presets' own words -------------------------------------------
     Every word a preset prints by itself (a series name, an axis note, a tooltip row, a marker
     label) is a key here; `{name}` is filled from text()'s vars. English is the built-in
     language; setLocale({ labels }) replaces any key with a string or a function(vars), e.g.
     labels.avgMark = (vars) => i18n.t('charts.avgMark', vars). A screen's own opts (name,
     names, axisNote, totalName ...) still win over these for that one chart. */
  var WORDS = {
    empty: 'No data',
    series: 'Series',
    value: 'Value',
    axisFrom: 'Axis starts at {v}, not at 0',
    goalMark: 'goal {v}',
    rangeMark: 'range {lo}–{hi}',
    today: '{name} (today)',
    fitness: 'Fitness',
    fatigue: 'Fatigue',
    form: 'Form',
    dailyLoad: 'Daily load',
    load: 'Load',
    volume: 'Distance',
    thisWeek: 'This week',
    plan: 'Plan',
    previous: 'Previous period',
    fromPlan: 'Against plan',
    difference: 'Difference',
    total: 'Total',
    median: 'Median',
    middleHalf: 'Middle half',
    sessions: 'Sessions',
    hr: 'Heart rate',
    hrZone: 'Heart rate · Z{z}',
    bpm: 'bpm',
    percent: '{v}%',
    avgMark: 'avg {v}',
    maxMark: 'max {v}',
    hrAxis: 'Heart-rate axis from {lo} to {hi} {unit}',
    pace: 'Pace',
    gap: 'GAP',
    gapLong: 'GAP · grade-adjusted pace',
    paceAxis: 'The axis is inverted: higher is faster',
    paceAxisGap: 'The axis is inverted: higher is faster · average GAP {v} /km',
    elevation: 'Elevation',
    grade: 'Grade',
    altAxis: 'Elevation axis from {lo} to {hi} m',
    climb: 'Climb',
    kmTitle: 'Kilometre {km} · Z{z}',
    fastest: 'fastest',
    slowest: 'slowest',
    protein: 'Protein',
    carbs: 'Carbohydrates',
    fat: 'Fat',
    grams: 'Grams',
    energy: 'Energy',
    share: 'Share',
    ofGoalKcal: 'of {v} kcal',
    eaten: 'Eaten',
    goal: 'Goal',
    overGoal: 'Over the goal',
    toGoal: 'To the goal',
    floorNote: 'A meal is waiting: a floor',
    measurements: 'Measurements',
    measurement: 'Measurement',
    avg7: '7-day average',
    hrvTitle: 'HRV · heart-rate variability',
    hrv: 'HRV',
    sleep: 'Sleep',
    sleepTitle: 'Sleep',
    yourRange: 'your range {lo}–{hi}',
    hrvBelow: 'HRV below your range',
    hrvAbove: 'HRV above your range',
    hrvIn: 'HRV within your range',
    prediction: 'Prediction',
    predictionRange: 'Prediction range',
    range: 'Range',
    pb: 'Personal best',
    pbMark: 'PB {v}'
  };
  /* The active language: formatter overrides (null = the English built-ins) and words. */
  var L = { labels: {} };
  C.setLocale = function (cfg) {
    cfg = cfg || {};
    var next = { labels: cfg.labels || {} };
    ['num', 'date', 'dateLong', 'weekday', 'weekday1', 'dateWeekday', 'month'].forEach(function (k) {
      if (typeof cfg[k] === 'function') next[k] = cfg[k];
    });
    L = next;
  };
  C.labelKeys = function () { return Object.keys(WORDS); };
  C.text = function (key, vars) {
    var w = Object.prototype.hasOwnProperty.call(L.labels, key) ? L.labels[key] : WORDS[key];
    vars = vars || {};
    if (typeof w === 'function') return String(w(vars));
    return String(w == null ? key : w).replace(/\{(\w+)\}/g, function (m, k) { return vars[k] == null ? '' : String(vars[k]); });
  };

  /* ---- Tooltip HTML (styled by .mp-chart-tip in charts.css) ------------
     rows: [{ color|tone, label, value, unit, dash }] */
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  C.tip = function (title, rows, note) {
    var h = '';
    if (title) h += '<div class="mp-chart-tip__title">' + esc(title) + '</div>';
    (rows || []).forEach(function (r) {
      if (!r) return;
      var color = r.color || (r.tone ? C.tone(r.tone) : null);
      var dot = color ? '<span class="mp-chart-tip__dot"' + (r.dash ? ' data-shape="dash"' : '') + ' style="--tone:' + esc(color) + '"></span>' : '<span class="mp-chart-tip__dot" data-shape="none"></span>';
      var val = r.value == null || r.value === DASH ? '<span class="mp-dash">' + DASH + '</span>' : esc(r.value) + (r.unit ? '<span class="mp-chart-tip__unit">' + esc(r.unit) + '</span>' : '');
      h += '<div class="mp-chart-tip__row">' + dot + '<span class="mp-chart-tip__label">' + esc(r.label) + '</span><span class="mp-chart-tip__value mp-num">' + val + '</span></div>';
    });
    if (note) h += '<div class="mp-chart-tip__note">' + esc(note) + '</div>';
    return '<div class="mp-chart-tip__box">' + h + '</div>';
  };

  /* ---- The ECharts theme 'mp' ------------------------------------------ */
  var themeBuilt = null;
  C.theme = function () {
    if (themeBuilt) return themeBuilt;
    var t = C.tokens();
    var axisLabel = { color: t.text3, fontFamily: t.fontSans, fontSize: 11, fontWeight: 500, margin: 10, hideOverlap: true };
    var valueLabel = { color: t.text3, fontFamily: t.fontDisplay, fontSize: 11, fontWeight: 500, margin: 8, hideOverlap: true };
    var theme = {
      color: ['volume', 'pace', 'hr', 'climb', 'fitness', 'fatigue', 'form', 'prediction', 'recovery'].map(C.tone),
      backgroundColor: 'transparent',
      textStyle: { fontFamily: t.fontSans, color: t.text2, fontSize: 12 },
      title: {
        textStyle: { color: t.text2, fontFamily: t.fontSans, fontSize: 12, fontWeight: 600 },
        subtextStyle: { color: t.text3, fontFamily: t.fontSans, fontSize: 11 }
      },
      legend: { show: false },
      grid: { left: 4, right: 8, top: 18, bottom: 4, containLabel: true },
      line: { smooth: 0.3, symbol: 'none', showSymbol: false, lineStyle: { width: 2, cap: 'round', join: 'round' }, emphasis: { focus: 'none', lineStyle: { width: 2 } } },
      bar: { barMaxWidth: 28, itemStyle: { borderRadius: [4, 4, 0, 0] } },
      scatter: { symbolSize: 8 },
      pie: { label: { color: t.text1 }, labelLine: { lineStyle: { color: t.border3 } } },
      categoryAxis: { axisLine: { show: false }, axisTick: { show: false }, axisLabel: axisLabel, splitLine: { show: false }, splitArea: { show: false } },
      valueAxis: {
        axisLine: { show: false }, axisTick: { show: false }, axisLabel: valueLabel,
        splitLine: { show: true, lineStyle: { color: t.border1, width: 1 } }, splitNumber: 3, splitArea: { show: false }
      },
      timeAxis: { axisLine: { show: false }, axisTick: { show: false }, axisLabel: axisLabel, splitLine: { show: false } },
      tooltip: {
        trigger: 'axis', triggerOn: 'mousemove|click', confine: true, transitionDuration: 0.18,
        className: 'mp-chart-tip', backgroundColor: 'transparent', borderWidth: 0, padding: 0, extraCssText: 'box-shadow:none;',
        textStyle: { color: t.text1, fontFamily: t.fontSans, fontSize: 13 },
        axisPointer: { type: 'line', lineStyle: { color: t.border3, width: 1, type: 'solid' }, shadowStyle: { color: C.rgba(t.text1, 0.04) }, label: { show: false }, z: 0 }
      },
      axisPointer: { lineStyle: { color: t.border3, width: 1 }, label: { show: false }, z: 0 },
      visualMap: { show: false, textStyle: { color: t.text3 } },
      markLine: { symbol: 'none', lineStyle: { color: t.border3, width: 1, type: [4, 4] }, label: { color: t.text3, fontFamily: t.fontSans, fontSize: 11 } },
      markPoint: { label: { color: t.onColor } },
      animationDuration: 600,
      animationEasing: 'cubicOut',
      animationDurationUpdate: 240,
      animationEasingUpdate: 'cubicOut'
    };
    if (window.echarts && echarts.registerTheme) echarts.registerTheme('mp', theme);
    themeBuilt = theme;
    return theme;
  };
})();
