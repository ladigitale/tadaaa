#!/usr/bin/env node
/**
 * Construit l'app autonome d'un artefact (un fichier HTML qui marche hors ligne) avec le vrai exporteur
 * du viewer (ladigitale/artifacts, src/app/standalone-export.ts), dans Chromium headless (outil MCP
 * export_standalone_app).
 *
 * L'API prépare les données lisibles par l'utilisateur dans `dataDir` ; l'outil les sert à la page à la
 * place de l'API publique, la page n'a donc aucun accès à l'API réelle ni aux droits de l'utilisateur.
 *   dataDir/artifact.json                 réponse de GET /api/public/artifacts/<slug>
 *   dataDir/collections/<nom>.json        lignes de la collection (tableau)
 *   dataDir/assets/<nom>                  octets de l'asset (+ <nom>.type : son type MIME)
 * Réseau externe : https en GET seulement, vers les CDN de polices, d'icônes et de bibliothèques
 * (RENDER_ALLOWED_HOSTS) ; un média externe hors liste reste en ligne dans le fichier.
 *
 * Requête (stdin) : {slug, linkToken?, theme?, assetNames: [], dataDir, outDir}
 * Sortie JSON : {ok, errors[], file?, filename?, size?, addons?, version?, steps[], blockedRequests[]}
 */
import http from "node:http";
import fs from "node:fs";
import path from "node:path";
import {chromium} from "playwright-core";

const req = JSON.parse(fs.readFileSync(process.argv[2] ?? 0, "utf8"));
const out = {ok: false, errors: [], steps: [], blockedRequests: []};
const done = (code = 0) => {
  process.stdout.write(JSON.stringify(out));
  process.exit(code);
};
const slug = typeof req.slug === "string" && /^[a-z0-9][a-z0-9-]{2,63}$/.test(req.slug) ? req.slug : null;
const dataDir = typeof req.dataDir === "string" ? path.resolve(req.dataDir) : null;
const outDir = typeof req.outDir === "string" ? path.resolve(req.outDir) : null;
if (!slug || !dataDir || !outDir) {
  out.errors.push("Requête invalide (slug, dataDir, outDir).");
  done(1);
}
const DIST = path.resolve(process.env.RENDER_VIEWER_DIST ?? path.join(process.cwd(), "dist"));
const chunk = fs.existsSync(path.join(DIST, "assets")) ? fs.readdirSync(path.join(DIST, "assets")).find((f) => /^standalone-export-[\w-]+\.js$/.test(f)) : null;
if (!chunk || !fs.existsSync(path.join(DIST, "standalone", "manifest.json"))) {
  out.errors.push("Viewer construit sans export autonome (assets/standalone-export-*.js ou standalone/manifest.json absent).");
  done(1);
}

const DEFAULT_ALLOWED_HOSTS = "cdn.jsdelivr.net cdnjs.cloudflare.com fonts.googleapis.com fonts.gstatic.com";
const allowedHosts = (process.env.RENDER_ALLOWED_HOSTS ?? DEFAULT_ALLOWED_HOSTS).split(/[\s,]+/).map((h) => h.trim().toLowerCase()).filter(Boolean);
const IP_LITERAL = /^(\d{1,3}(\.\d{1,3}){3}|\[.*\])$/;
function externalAllowed(url, method) {
  if (url.protocol !== "https:" || !["GET", "HEAD"].includes(method)) return false;
  const host = url.hostname.toLowerCase();
  if (IP_LITERAL.test(host) || host === "localhost" || !host.includes(".")) return false;
  return allowedHosts.some((h) => (h.startsWith(".") ? host === h.slice(1) || host.endsWith(h) : host === h));
}

/** Fichier de dataDir (nom simple, jamais de chemin) ou null. */
function dataFile(...parts) {
  if (parts.some((p) => !/^[a-z0-9][a-z0-9._-]{0,127}$/i.test(p))) return null;
  const f = path.join(dataDir, ...parts);
  return f.startsWith(dataDir + path.sep) && fs.existsSync(f) && fs.statSync(f).isFile() ? f : null;
}
/** Réponse d'un chemin /api/... servi depuis dataDir : {status, type, body}. */
function apiResponse(pathname) {
  const json = (status, body) => ({status, type: "application/json", body: Buffer.from(JSON.stringify(body))});
  if (pathname.startsWith("/api/appearance")) return json(200, {});
  const prefix = `/api/public/artifacts/${slug}`;
  if (pathname === prefix) {
    const f = dataFile("artifact.json");
    return f ? {status: 200, type: "application/json", body: fs.readFileSync(f)} : json(404, {detail: "Artefact introuvable."});
  }
  const col = pathname.match(/^\/api\/public\/artifacts\/[^/]+\/collections\/([a-z][a-z0-9_]{0,63})$/);
  if (pathname.startsWith(prefix + "/") && col) {
    const f = dataFile("collections", `${col[1]}.json`);
    return json(200, {member: f ? JSON.parse(fs.readFileSync(f, "utf8")) : []});
  }
  const asset = pathname.match(/^\/api\/public\/artifacts\/[^/]+\/assets\/([^/]+)$/);
  if (pathname.startsWith(prefix + "/") && asset) {
    const name = decodeURIComponent(asset[1]);
    const f = dataFile("assets", name);
    if (!f) return json(404, {detail: "Asset introuvable."});
    const t = dataFile("assets", `${name}.type`);
    return {status: 200, type: t ? fs.readFileSync(t, "utf8").trim() : "application/octet-stream", body: fs.readFileSync(f)};
  }
  return json(404, {detail: "Non servi par l'export."});
}

const MIME = {".js": "text/javascript", ".css": "text/css", ".svg": "image/svg+xml", ".wasm": "application/wasm", ".json": "application/json"};
const server = http.createServer((q, r) => {
  const u = new URL(q.url, "http://x");
  if (u.pathname.startsWith("/api/")) {
    const res = apiResponse(u.pathname);
    r.writeHead(res.status, {"Content-Type": res.type});
    return r.end(res.body);
  }
  let f = path.join(DIST, decodeURIComponent(u.pathname));
  if (!f.startsWith(DIST) || !fs.existsSync(f) || fs.statSync(f).isDirectory()) f = path.join(DIST, "index.html");
  r.writeHead(200, {"Content-Type": MIME[path.extname(f)] ?? (f.endsWith(".html") ? "text/html" : "application/octet-stream")});
  r.end(fs.readFileSync(f));
});
await new Promise((ok) => server.listen(0, "127.0.0.1", ok));
const base = `http://127.0.0.1:${server.address().port}`;

const asRoot = typeof process.getuid === "function" && process.getuid() === 0;
const browser = await chromium.launch({
  executablePath: process.env.CHROME_PATH || undefined,
  args: [...(asRoot ? ["--no-sandbox"] : []), "--disable-dev-shm-usage"],
});
try {
  // Pas de service worker : il servirait des réponses hors de la route ci-dessous.
  const context = await browser.newContext({acceptDownloads: true, serviceWorkers: "block"});
  const page = await context.newPage();
  page.on("pageerror", (e) => out.errors.push(String(e?.message ?? e).slice(0, 300)));
  await page.route((url) => !/^(127\.0\.0\.1|localhost)$/.test(url.hostname) && !["data:", "blob:"].includes(url.protocol), async (route) => {
    const target = route.request().url();
    const url = new URL(target);
    // Le viewer construit appelle son API en URL absolue (VITE_API_BASE_URL) : servie depuis dataDir.
    if (url.pathname.startsWith("/api/")) {
      const res = apiResponse(url.pathname);
      return route.fulfill({status: res.status, body: res.body, contentType: res.type, headers: {"Access-Control-Allow-Origin": "*"}});
    }
    if (externalAllowed(url, route.request().method())) return route.continue();
    out.blockedRequests.push(target.slice(0, 200));
    return route.abort();
  });
  await page.goto(`${base}/`, {waitUntil: "load"});
  const downloadP = page.waitForEvent("download", {timeout: 150000});
  const meta = await page.evaluate(
    async ({chunk, slug, linkToken, theme, assetNames}) => {
      const steps = [];
      const mod = await import(`/assets/${chunk}`);
      const r = await mod.exportStandaloneApp(slug, {linkToken, theme, assetNames, progress: (s) => steps.push(s)});
      const a = document.createElement("a");
      a.href = URL.createObjectURL(r.blob);
      a.download = r.filename;
      document.body.append(a);
      a.click();
      return {steps, filename: r.filename, size: r.size, addons: r.addons, version: r.version};
    },
    {
      chunk,
      slug,
      linkToken: typeof req.linkToken === "string" ? req.linkToken : null,
      theme: typeof req.theme === "string" ? req.theme : undefined,
      assetNames: Array.isArray(req.assetNames) ? req.assetNames.filter((n) => typeof n === "string") : [],
    },
  );
  const download = await downloadP;
  fs.mkdirSync(outDir, {recursive: true});
  const file = path.join(outDir, "app.html");
  await download.saveAs(file);
  Object.assign(out, meta, {ok: true, file, size: fs.statSync(file).size});
} catch (e) {
  out.errors.push(String(e?.message ?? e).split("\n")[0].slice(0, 300));
} finally {
  await browser.close().catch(() => {});
  server.close();
}
done(out.ok ? 0 : 1);
