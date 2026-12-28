#!/usr/bin/env node
/**
 * Rendu serveur de la vue par défaut d'un artefact (page d'artefact, ArtifactSsr) avec le module construit
 * par le viewer (ladigitale/artifacts, `dist/ssr/ssr.mjs`, src/ssr/entry.ts) : HTML Declarative Shadow DOM.
 *
 * Entrée (stdin) : {document, lang?} (page d'artefact, langue du lecteur), {app: {path, account, records, cards, apiBase}} (page de l'app :
 * accueil, démarrer, admin, compte) ou {loader: true} (attente du viewer). Sortie JSON : {html, view, head?, palette?} | {html, head}
 * (app) | {html} (attente) | {skipped, head?, palette?} | {error} ; `head` d'un document : ses polices (ArtifactPageShell::fontTags).
 */
import fs from "node:fs";
import path from "node:path";
import {pathToFileURL} from "node:url";

const write = (o) => process.stdout.write(JSON.stringify(o));
try {
  const req = JSON.parse(fs.readFileSync(0, "utf8"));
  const mod = path.resolve(process.env.RENDER_VIEWER_DIST ?? "dist", "ssr", "ssr.mjs");
  if (!fs.existsSync(mod)) {
    write({error: "Viewer construit sans rendu serveur (ssr/ssr.mjs)."});
  } else {
    const ssr = await import(pathToFileURL(mod).href);
    if (req.loader) write(typeof ssr.renderLoader === "function" ? await ssr.renderLoader() : {skipped: "loader"});
    else if (req.app) {
      // Module d'avant renderApp : l'accueil seul (renderHome).
      if (typeof ssr.renderApp === "function") write(await ssr.renderApp(req.app));
      else write(req.app.path === "/" && typeof ssr.renderHome === "function" ? await ssr.renderHome(req.app) : {skipped: "route"});
    }
    else write(await ssr.renderArtifact(req.document, {lang: req.lang}));
  }
} catch (e) {
  write({error: String(e?.message ?? e).split("\n")[0].slice(0, 300)});
}
