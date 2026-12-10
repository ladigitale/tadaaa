#!/usr/bin/env node
/**
 * Rendu serveur de la vue par défaut d'un artefact (page d'artefact, ArtifactSsr) avec le module construit
 * par le viewer (ladigitale/artifacts, `dist/ssr/ssr.mjs`, src/ssr/entry.ts) : HTML Declarative Shadow DOM.
 *
 * Entrée (stdin) : {document} (page d'artefact) ou {home: {records, cards, apiBase}} (accueil du site).
 * Sortie JSON : {html, view} | {html, head} (accueil) | {skipped} | {error}.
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
    if (req.home) write(typeof ssr.renderHome === "function" ? await ssr.renderHome(req.home) : {skipped: "home"});
    else write(await ssr.renderArtifact(req.document));
  }
} catch (e) {
  write({error: String(e?.message ?? e).split("\n")[0].slice(0, 300)});
}
