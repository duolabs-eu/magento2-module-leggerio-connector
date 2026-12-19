<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

/**
 * The field data (RUM) and split test script.
 *
 * The script text is a constant: everything that differs between shops and pages (endpoint, page type, holdout
 * share, sample) is in data-gl-* attributes, and the service marks the optimized copy by changing the attribute
 * data-gl-rum, never the text. So one sha256 hash allows it under a strict Content-Security-Policy on every page,
 * the original and the copy alike (Csp\ServiceHostCollector adds it).
 *
 * Readable source (SOURCE is this file minified with esbuild --minify --target=es2018; keep both in step):
 *
 *   (() => {
 *     // 0.8.4: everything below runs in G(); with data-gl-wait it waits for the visitor's analytics consent:
 *     //   var a = document.currentScript.dataset, k = 0, G = () => { ...the body below... };
 *     //   a.glWait && !(window.leggerioConsent || {}).analytics
 *     //     ? addEventListener("leggerio:consent", E => { k || !(E.detail || {}).analytics || (k = 1, G()); })
 *     //     : G();
 *     // (dataset is read before waiting: document.currentScript is null in a later event handler)
 *     var D = document, a = D.currentScript.dataset, n = navigator, P = window.PerformanceObserver,
 *       R = Math.round, M = () => Math.random() * 100,
 *       h = +a.glHoldout || 0, m = +a.glSample || 100,
 *       c = D.cookie.match(/(?:^|; )gl_exp=([oh])(?:;|$)/), g = c ? c[1] : null,
 *       f = 0, x, l = 0, v = 0, q = 0, b = 0, e = 0, i = null, t = 0, S;
 *     if (h > 0 && !g) {
 *       g = M() < h ? "h" : "o";
 *       D.cookie = "gl_exp=" + g + ";max-age=2592000;path=/;SameSite=Lax"
 *         + (location.protocol == "https:" ? ";Secure" : "");
 *     }
 *     if (!h) g = null;
 *     if (!P || !n.sendBeacon) return;
 *     try {
 *       x = sessionStorage.getItem("gl_rum");
 *       if (x == null) { f = 1; x = M() < m ? "1" : "0"; sessionStorage.setItem("gl_rum", x); }
 *     }
 *     catch (r) { x = M() < m ? "1" : "0"; }
 *     if (x != "1") return;
 *     S = P.supportedEntryTypes || [];
 *     [["largest-contentful-paint", E => { l = E.startTime; }],
 *      ["layout-shift", E => {
 *        if (!E.hadRecentInput) {
 *          if (b && E.startTime - e < 1e3 && E.startTime - b < 5e3) q += E.value;
 *          else { q = E.value; b = E.startTime; }
 *          e = E.startTime; if (q > v) v = q;
 *        }
 *      }],
 *      ["event", E => { if (E.interactionId && (i == null || E.duration > i)) i = E.duration; }]
 *     ].forEach(([y, F]) => {
 *       try { new P(L => L.getEntries().forEach(F)).observe({ type: y, buffered: !0, durationThreshold: 40 }); }
 *       catch (r) {}
 *     });
 *     var z = () => {
 *       if (t) return; t = 1;
 *       var N = performance.getEntriesByType("navigation")[0];
 *       n.sendBeacon(a.glEndpoint, new Blob([JSON.stringify({ v: 1, h: location.hostname, t: a.glType || "other",
 *         d: innerWidth < 768 ? "mobile" : "desktop", r: a.glRum, g: g, s: f,
 *         lcp: l ? R(l) : null, inp: i == null ? null : R(i),
 *         cls: S.indexOf("layout-shift") < 0 ? null : +v.toFixed(4),
 *         ttfb: N ? R(Math.max(0, N.responseStart - (N.activationStart || 0))) : null })], { type: "text/plain" }));
 *     };
 *     addEventListener("visibilitychange", () => { D.visibilityState == "hidden" && z(); });
 *     addEventListener("pagehide", z);
 *   })();
 *
 * Notes:
 * - group "h" (holdout) gets the original pages, "o" the optimized copies; a new visitor is assigned on the
 *   first view, which was already served as usual, so that view is never held out;
 * - INP is APPROXIMATE: the longest interaction of the page view. Real INP is the 98th percentile of the
 *   interactions (one worst interaction ignored per 50); for page views with fewer than 50 interactions, nearly
 *   every shop page view, both are the same;
 * - sampling is decided once per browser session (sessionStorage gl_rum), so sessions are counted unbiased;
 * - the page's path is not sent (0.8.4): the service never used it, and a path can hold personal data;
 * - a metric the browser does not report (LCP and CLS outside Chromium, no interaction) is sent as null.
 */
class RumScript
{
    public const COOKIE = 'gl_exp';
    public const GROUP_HOLDOUT = 'h';
    public const GROUP_COPY = 'o';
    public const GROUPS = [self::GROUP_COPY, self::GROUP_HOLDOUT];
    public const MAX_BYTES = 1792;

    // phpcs:disable Generic.Files.LineLength -- minified script: the CSP hash covers every byte, no line breaks
    public const SOURCE = <<<'JS'
(()=>{var n=document.currentScript.dataset,k=0,G=()=>{var r=document,f=navigator,o=window.PerformanceObserver,s=Math.round,u=()=>Math.random()*100,d=+n.glHoldout||0,g=+n.glSample||100,m=r.cookie.match(/(?:^|; )gl_exp=([oh])(?:;|$)/),a=m?m[1]:null,v=0,e,c=0,h=0,l=0,p=0,y=0,i=null,S=0,b;if(d>0&&!a&&(a=u()<d?"h":"o",r.cookie="gl_exp="+a+";max-age=2592000;path=/;SameSite=Lax"+(location.protocol=="https:"?";Secure":"")),d||(a=null),!(!o||!f.sendBeacon)){try{e=sessionStorage.getItem("gl_rum"),e==null&&(v=1,e=u()<g?"1":"0",sessionStorage.setItem("gl_rum",e))}catch(t){e=u()<g?"1":"0"}if(e=="1"){b=o.supportedEntryTypes||[],[["largest-contentful-paint",t=>{c=t.startTime}],["layout-shift",t=>{t.hadRecentInput||(p&&t.startTime-y<1e3&&t.startTime-p<5e3?l+=t.value:(l=t.value,p=t.startTime),y=t.startTime,l>h&&(h=l))}],["event",t=>{t.interactionId&&(i==null||t.duration>i)&&(i=t.duration)}]].forEach(([t,w])=>{try{new o(T=>T.getEntries().forEach(w)).observe({type:t,buffered:!0,durationThreshold:40})}catch(T){}});var x=()=>{if(!S){S=1;var t=performance.getEntriesByType("navigation")[0];f.sendBeacon(n.glEndpoint,new Blob([JSON.stringify({v:1,h:location.hostname,t:n.glType||"other",d:innerWidth<768?"mobile":"desktop",r:n.glRum,g:a,s:v,lcp:c?s(c):null,inp:i==null?null:s(i),cls:b.indexOf("layout-shift")<0?null:+h.toFixed(4),ttfb:t?s(Math.max(0,t.responseStart-(t.activationStart||0))):null})],{type:"text/plain"}))}};addEventListener("visibilitychange",()=>{r.visibilityState=="hidden"&&x()}),addEventListener("pagehide",x)}}};n.glWait&&!(window.leggerioConsent||{}).analytics?addEventListener("leggerio:consent",t=>{k||!(t.detail||{}).analytics||(k=1,G())}):G()})();
JS;
    // phpcs:enable Generic.Files.LineLength

    /**
     * Script text exactly as rendered (no trailing newline: the CSP hash covers every byte).
     *
     * @return string
     */
    public function source(): string
    {
        return rtrim(self::SOURCE, "\n");
    }

    /**
     * CSP hash source value of the script text (base64 sha256, without the "sha256-" prefix).
     *
     * @return string
     */
    public function hash(): string
    {
        return base64_encode(hash('sha256', $this->source(), true));
    }
}
