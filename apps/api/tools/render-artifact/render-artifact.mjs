#!/usr/bin/env node
/**
 * Rend un document artefact dans le vrai viewer (Chromium headless) et rapporte ce que
 * l'auteur ne voit pas : erreurs console / page, requêtes en échec, fps, capture d'écran.
 *
 * Prérequis : `yarn build` (dist/) et Chromium (CHROME_PATH, sinon celui de Playwright).
 * Usage : node scripts/render-artifact.mjs requete.json   (ou JSON sur stdin)
 * Requête :
 *   {
 *     "document": {…} | "documentFile": "doc.json",
 *     "view": "home",                         // hash de vue (optionnel)
 *     "viewport": {"width": 900, "height": 700},
 *     "steps": [                              // scénario optionnel, joué dans l'ordre
 *       {"wait": 500},
 *       {"press": "Enter"},                   // touche clavier (nom Playwright)
 *       {"hold": "Space", "ms": 300},
 *       {"click": "sonic-button", "index": 0},// sélecteur CSS traversant les shadow roots
 *       {"waitText": "Game over", "timeout": 5000}, // attend un texte affiché (échec si absent)
 *       {"expectText": "Score"},              // assertion : texte affiché (shadow DOM compris)
 *       {"expectNoText": "undefined"},        // assertion : texte absent
 *       {"expect": "sonic-shader", "count": 1}, // assertion : le sélecteur existe (count optionnel)
 *       {"shot": "apres-clic"}                // capture intermédiaire (nom)
 *     ],
 *     "settleMs": 800,                        // attente avant la capture finale
 *     "deadlineMs": 40000,                    // échéance : rapport partiel (sans capture finale) si la page est encore occupée
 *     "fullPage": true,                       // capture finale de toute la page (défilement compris)
 *     "fps": true,                            // mesure sur 2 s : images/s, durée des images (p50/p95/max), tâches longues, mémoire JS → perf
 *     "outDir": "/tmp/render",                // dossier des PNG (défaut : ./render-out)
 *     "assetPrefix": "https://api…/api/public/artifacts/<slug>/assets/" // assets de l'artefact chargés pour de vrai (image de page)
 *   }
 * Sortie JSON : {ok, errors[], warnings[], failedRequests[], assertions[], shaderErrors[], fps?, perf?, screenshots[], text}
 * `ok` = aucune erreur console/page, aucune erreur de shader et aucune assertion en échec.
 * shaderErrors : échecs de compilation/liaison WebGL (journal du compilateur GLSL avec numéros de ligne),
 * relevés directement dans le contexte WebGL, que le viewer les journalise ou non.
 */
import http from "node:http";
import fs from "node:fs";
import path from "node:path";
import {chromium} from "playwright-core";

const req = JSON.parse(fs.readFileSync(process.argv[2] ?? 0, "utf8"));
const doc = req.document ?? JSON.parse(fs.readFileSync(req.documentFile, "utf8"));
// Bibliothèques résolues par l'API depuis le catalogue (document.scripts) : URL CDN exactes autorisées.
const scriptAssets = Array.isArray(req.scriptAssets) ? req.scriptAssets : [];
// Sources d'API (data.sources.<x>.api) : réponses obtenues par l'API avec les valeurs fixes de chaque source
// ({nom: {data} | {error, status}, fixed: {param de vary: valeur}}) ; la page n'a pas d'accès externe.
let apiSources = {};
try {
  if (typeof req.apiSourcesFile === "string") apiSources = JSON.parse(fs.readFileSync(req.apiSourcesFile, "utf8"));
} catch {
  apiSources = {};
}
const apiNotes = new Set();
const allowedCdn = new Set(scriptAssets.flatMap((a) => [a?.src, ...(a?.css ?? [])]).filter((u) => typeof u === "string" && u.startsWith("https://cdn.jsdelivr.net/")));
// Réseau externe : https seulement, en GET/HEAD, vers une liste blanche d'hôtes (RENDER_ALLOWED_HOSTS,
// séparés par des virgules ou des espaces ; « .exemple.org » autorise aussi les sous-domaines).
// Jamais d'adresse IP littérale ni d'hôte interne : l'outil tourne côté serveur (protection SSRF).
const DEFAULT_ALLOWED_HOSTS = "cdn.jsdelivr.net cdnjs.cloudflare.com fonts.googleapis.com fonts.gstatic.com tiles.openfreemap.org";
const allowedHosts = (process.env.RENDER_ALLOWED_HOSTS ?? DEFAULT_ALLOWED_HOSTS).split(/[\s,]+/).map((h) => h.trim().toLowerCase()).filter(Boolean);
// Assets de l'artefact rendu (posé par l'API, jamais par le document) : seul ce préfixe https exact passe.
const assetPrefix = typeof req.assetPrefix === "string" && /^https:\/\/[a-z0-9.-]+\/api\/public\/artifacts\/[a-z0-9-]+\/assets\/$/.test(req.assetPrefix) ? req.assetPrefix : null;
const IP_LITERAL = /^(\d{1,3}(\.\d{1,3}){3}|\[.*\])$/;
function externalAllowed(url, method) {
  if (url.protocol !== "https:" || !["GET", "HEAD"].includes(method)) return false;
  const host = url.hostname.toLowerCase();
  if (IP_LITERAL.test(host) || host === "localhost" || !host.includes(".")) return false;
  return allowedHosts.some((h) => (h.startsWith(".") ? host === h.slice(1) || host.endsWith(h) : host === h));
}
const DIST = path.resolve(process.env.RENDER_VIEWER_DIST ?? path.join(process.cwd(), "dist"));
const outDir = path.resolve(req.outDir ?? "render-out");
const asRoot = typeof process.getuid === "function" && process.getuid() === 0;
fs.mkdirSync(outDir, {recursive: true});

const MIME = {".js": "text/javascript", ".css": "text/css", ".svg": "image/svg+xml", ".wasm": "application/wasm", ".json": "application/json"};
const server = http.createServer((q, r) => {
  const u = new URL(q.url, "http://x");
  if (u.pathname.startsWith("/api/appearance")) {
    r.writeHead(200, {"Content-Type": "application/json"});
    return r.end("{}");
  }
  const src = u.pathname.match(/^\/api\/public\/artifacts\/[^/]+\/sources\/([^/]+)$/);
  if (src) {
    const name = decodeURIComponent(src[1]);
    const entry = Object.hasOwn(apiSources, name) ? apiSources[name] : null;
    const send = (status, body) => {
      r.writeHead(status, {"Content-Type": "application/json"});
      r.end(JSON.stringify(body));
    };
    if (!entry) return send(404, {status: 404, detail: "Source d’API introuvable."});
    // Valeur de vary venue de la page : non rejouée, la réponse des valeurs fixes sert (et c'est signalé).
    const changed = [...u.searchParams]
      .filter(([k, v]) => /^p\[.+\]$/.test(k) && v !== "" && entry.fixed?.[k.slice(2, -1)] !== v)
      .map(([k]) => k.slice(2, -1));
    if (changed.length && !apiNotes.has(name)) {
      apiNotes.add(name);
      out.warnings.push(`Source d’API « ${name} » : réponse de ses valeurs fixes (params) ; ${changed.join(", ")} venu de la page n’est pas rejoué par le rendu.`);
    }
    if (entry.error) return send(entry.status ?? 502, {status: entry.status ?? 502, detail: entry.error});
    return send(200, {data: entry.data ?? null});
  }
  if (u.pathname.startsWith("/api/public/artifacts/")) {
    r.writeHead(200, {"Content-Type": "application/json"});
    if (u.pathname.includes("/collections/")) return r.end('{"member":[]}');
    return r.end(JSON.stringify({id: "preview", slug: "preview", title: doc.title ?? "", description: "", visibility: "public", document: doc,
      scriptAssets, version: 1, updatedAt: new Date().toISOString(), collections: [], canWrite: false}));
  }
  let f = path.join(DIST, u.pathname);
  if (!f.startsWith(DIST) || !fs.existsSync(f) || fs.statSync(f).isDirectory()) f = path.join(DIST, "index.html");
  r.writeHead(200, {"Content-Type": MIME[path.extname(f)] ?? "text/html"});
  r.end(fs.readFileSync(f));
});
await new Promise((ok) => server.listen(0, "127.0.0.1", ok));
const base = `http://127.0.0.1:${server.address().port}`;

const IGNORED = /favicon|GL Driver Message|GPU stall|swiftshader|Service Worker registration blocked/i;
const out = {ok: true, errors: [], warnings: [], failedRequests: [], blockedRequests: [], assertions: [], shaderErrors: [], screenshots: [], text: ""};
// Échéance (`deadlineMs`, posée par l'API sous son propre délai) : un rapport partiel (erreurs, avertissements,
// captures déjà prises) plutôt qu'un dépassement de délai sans rien, quand une scène lourde occupe la page.
const deadlineMs = Number(req.deadlineMs) > 0 ? Number(req.deadlineMs) : 0;
if (deadlineMs) {
  setTimeout(() => {
    out.warnings.push(`Rendu interrompu après ${Math.round(deadlineMs / 1000)} s : la page était encore occupée (scène lourde sous rendu logiciel)${out.screenshots.length ? "" : ", pas de capture"}.`);
    out.ok = out.errors.length === 0 && out.assertions.length === 0;
    console.log(JSON.stringify(out));
    process.exit(out.ok ? 0 : 1);
  }, deadlineMs).unref();
}
const browser = await chromium.launch({
  executablePath: process.env.CHROME_PATH || undefined,
  args: [...(asRoot ? ["--no-sandbox"] : []), "--disable-dev-shm-usage", "--use-gl=swiftshader", "--enable-unsafe-swiftshader", "--ignore-gpu-blocklist", "--autoplay-policy=no-user-gesture-required"],
});
try {
  // Service worker du viewer (sw.js) bloqué : ses requêtes échappent à page.route et partiraient vers la
  // vraie API (404 sur les sources et collections de « preview »).
  const page = await (await browser.newContext({viewport: req.viewport ?? {width: 900, height: 700}, serviceWorkers: "block"})).newPage();
  page.on("pageerror", (e) => out.errors.push(String(e.stack ?? e).slice(0, 600)));
  page.on("console", (m) => {
    const t = m.text();
    if (IGNORED.test(t)) return;
    if (m.type() === "error") out.errors.push(t.slice(0, 600));
    else if (m.type() === "warning") out.warnings.push(t.slice(0, 300));
  });
  page.on("requestfailed", (rq) => {
    if (!IGNORED.test(rq.url())) out.failedRequests.push(`${rq.url().slice(0, 200)} — ${rq.failure()?.errorText ?? ""}`);
  });
  // Compilation GLSL : on enveloppe compileShader / linkProgram pour relever les journaux d'erreur.
  await page.addInitScript(() => {
    window.__gl = [];
    for (const C of [window.WebGLRenderingContext, window.WebGL2RenderingContext]) {
      if (!C) continue;
      const compile = C.prototype.compileShader;
      C.prototype.compileShader = function (sh) {
        compile.call(this, sh);
        try {
          if (!this.getShaderParameter(sh, this.COMPILE_STATUS)) {
            const kind = this.getShaderParameter(sh, this.SHADER_TYPE) === this.FRAGMENT_SHADER ? "fragment" : "vertex";
            window.__gl.push(`${kind} : ${(this.getShaderInfoLog(sh) || "").trim().slice(0, 600)}`);
          }
        } catch {}
      };
      const link = C.prototype.linkProgram;
      C.prototype.linkProgram = function (p) {
        link.call(this, p);
        try {
          if (!this.getProgramParameter(p, this.LINK_STATUS)) window.__gl.push(`link : ${(this.getProgramInfoLog(p) || "").trim().slice(0, 600)}`);
        } catch {}
      };
    }
  });
  // Animation figeable avant une capture : une scène lourde (3D sous rendu logiciel) occupe le fil principal
  // à chaque image et la capture n'aboutit pas ; figée, la dernière image dessinée reste à l'écran.
  await page.addInitScript(() => {
    const raf = window.requestAnimationFrame.bind(window);
    let held = [];
    window.__rafFreeze = (on) => {
      window.__rafFrozen = on;
      if (!on) {
        const cbs = held;
        held = [];
        cbs.forEach((cb) => raf(cb));
      }
    };
    window.requestAnimationFrame = (cb) => raf((t) => (window.__rafFrozen ? held.push(cb) : cb(t)));
  });
  // Tâches longues (> 50 ms) : cumul depuis le chargement, pour le profilage.
  await page.addInitScript(() => {
    window.__lt = {count: 0, total: 0};
    try {
      new PerformanceObserver((l) => l.getEntries().forEach((e) => { window.__lt.count++; window.__lt.total += e.duration; })).observe({type: "longtask", buffered: true});
    } catch {}
  });
  // Réseau externe limité à la liste blanche (voir externalAllowed) ; CDN hors liste simulés vides, le reste refusé.
  await page.route((url) => !/^(127\.0\.0\.1|localhost)$/.test(url.hostname) && !["data:", "blob:"].includes(url.protocol), async (route) => {
    const target = route.request().url();
    const {pathname, search} = new URL(target);
    if (assetPrefix && target.startsWith(assetPrefix) && ["GET", "HEAD"].includes(route.request().method())) return route.continue();
    // Le viewer construit appelle son API en URL absolue (VITE_API_BASE_URL, ex. https://api.tadaaa.space) :
    // on sert ces chemins depuis le serveur local au lieu de les bloquer (sinon « Impossible de joindre … »).
    if (pathname.startsWith("/api/public/artifacts/") || pathname.startsWith("/api/appearance")) {
      const res = await fetch(`${base}${pathname}${search}`);
      return route.fulfill({status: res.status, body: Buffer.from(await res.arrayBuffer()), contentType: res.headers.get("content-type") ?? "application/json"});
    }
    if (allowedCdn.has(target) || externalAllowed(new URL(target), route.request().method())) return route.continue();
    out.blockedRequests.push(target.slice(0, 200));
    return /cdnjs\.cloudflare\.com|cdn\.jsdelivr\.net|fonts\.(googleapis|gstatic)\.com/.test(target)
      ? route.fulfill({status: 200, body: "", contentType: "text/plain"})
      : route.abort();
  });

  // « load » attend chaque module et asset : une scène lourde le repousse au-delà du délai du rendu.
  await page.goto(`${base}/preview${req.view ? `#${req.view}` : ""}`, {waitUntil: "domcontentloaded", timeout: 20000});
  await page.waitForLoadState("load", {timeout: 10000}).catch(() => out.warnings.push("Page lente : événement load non reçu après 10 s, rendu poursuivi."));
  await page.waitForTimeout(600);

  const deep = `const all = (sel, r = document, a = []) => { r.querySelectorAll("*").forEach((e) => { if (e.matches(sel)) a.push(e); if (e.shadowRoot) all(sel, e.shadowRoot, a); }); return a; };`;
  const freeze = (on) => page.evaluate((v) => window.__rafFreeze?.(v), on).catch(() => {});
  // Capture bornée ; si elle n'aboutit pas (fil principal saturé), nouvel essai animation figée.
  const shot = async (name, fullPage = false, frozen = false) => {
    const file = path.join(outDir, `${name}.png`);
    try {
      await page.screenshot({path: file, fullPage, timeout: frozen ? 15000 : 8000});
    } catch (e) {
      if (frozen) throw e;
      await freeze(true);
      await page.screenshot({path: file, fullPage, timeout: 12000});
      await freeze(false);
      out.warnings.push(`Capture « ${name} » prise animation figée : la page ne laissait pas le temps de capturer.`);
    }
    out.screenshots.push(file);
  };
  const TXT = `(() => { const txt = (n) => { if (n.nodeType === 3) return n.textContent; if (n.nodeType !== 1 && n.nodeType !== 11) return ""; if (n.tagName === "STYLE" || n.tagName === "SCRIPT") return ""; let s = ""; if (n.shadowRoot) s += txt(n.shadowRoot); for (const c of n.childNodes) s += txt(c); return s; }; return txt(document.body).replace(/\\s+/g, " ").trim(); })()`;
  const pageText = () => page.evaluate(TXT);
  const fail = (i, s, message) => out.assertions.push({step: i, ...s, message});
  for (const [i, s] of (req.steps ?? []).entries()) {
    if (s.wait != null) await page.waitForTimeout(Math.min(Number(s.wait), 10000));
    else if (s.press) await page.keyboard.press(s.press);
    else if (s.hold) {
      await page.keyboard.down(s.hold);
      await page.waitForTimeout(Math.min(Number(s.ms ?? 200), 5000));
      await page.keyboard.up(s.hold);
    } else if (s.click) {
      const box = await page.evaluate(new Function("a", deep + `const e = all(a[0])[a[1]]; if (!e) return null; e.scrollIntoView({block: "center"}); const r = e.getBoundingClientRect(); return r.width ? {x: r.x + r.width / 2, y: r.y + r.height / 2} : null;`), [s.click, s.index ?? 0]);
      if (!box) out.errors.push(`étape ${i} : « ${s.click} » introuvable ou invisible`);
      else await page.mouse.click(box.x, box.y);
    } else if (s.waitText) {
      const until = Date.now() + Math.min(Number(s.timeout ?? 5000), 20000);
      let found = false;
      while (Date.now() < until && !(found = (await pageText()).includes(s.waitText))) await page.waitForTimeout(100);
      if (!found) fail(i, s, `texte « ${s.waitText} » jamais affiché`);
    } else if (s.expectText) {
      if (!(await pageText()).includes(s.expectText)) fail(i, s, `texte « ${s.expectText} » absent`);
    } else if (s.expectNoText) {
      if ((await pageText()).includes(s.expectNoText)) fail(i, s, `texte « ${s.expectNoText} » présent`);
    } else if (s.expect) {
      const n = await page.evaluate(new Function("sel", deep + "return all(sel).length"), s.expect);
      if (s.count != null ? n !== s.count : n === 0) fail(i, s, `« ${s.expect} » : ${n} trouvé(s)${s.count != null ? `, ${s.count} attendu(s)` : ""}`);
    } else if (s.shot) await shot(String(s.shot).replace(/[^\w-]/g, "_"));
  }
  await page.waitForTimeout(Math.min(Number(req.settleMs ?? 800), 10000));

  if (req.fps) {
    const lt0 = await page.evaluate(() => ({...window.__lt}));
    const p = await page.evaluate(() => new Promise((ok) => {
      const d = [];
      let last = performance.now();
      const t0 = last;
      const tick = (now) => {
        d.push(now - last);
        last = now;
        if (now - t0 >= 2000) ok(d.slice(1));
        else requestAnimationFrame(tick);
      };
      requestAnimationFrame(tick);
    }));
    const sorted = [...p].sort((x, y) => x - y);
    const q = (f) => +(sorted[Math.min(sorted.length - 1, Math.floor(sorted.length * f))] ?? 0).toFixed(1);
    const total = p.reduce((x, y) => x + y, 0);
    const lt1 = await page.evaluate(() => ({...window.__lt, heap: performance.memory?.usedJSHeapSize ?? null}));
    out.fps = total ? +((p.length * 1000) / total).toFixed(1) : 0;
    out.perf = {
      fps: out.fps,
      frameMsP50: q(0.5),
      frameMsP95: q(0.95),
      frameMsMax: +Math.max(0, ...p).toFixed(1),
      droppedFrames: p.filter((x) => x > 33.4).length,
      longTasks: {count: lt1.count - lt0.count, totalMs: Math.round(lt1.total - lt0.total)},
      jsHeapMB: lt1.heap ? +(lt1.heap / 1048576).toFixed(1) : null,
    };
  }
  // Capture finale animation figée : rien n'est perdu (dernière image dessinée) et c'est bien plus rapide.
  await freeze(true);
  await shot("final", req.fullPage === true, true);
  out.text = (await pageText()).slice(0, 1500);
  out.shaderErrors = [...new Set(await page.evaluate(() => window.__gl ?? []))].slice(0, 10);
  out.ok = out.errors.length === 0 && out.assertions.length === 0 && out.shaderErrors.length === 0;
} catch (e) {
  out.ok = false;
  out.errors.push(`rendu : ${String(e.message ?? e).slice(0, 400)}`);
} finally {
  await browser.close();
  server.close();
}
console.log(JSON.stringify(out));
process.exit(out.ok ? 0 : 1);
