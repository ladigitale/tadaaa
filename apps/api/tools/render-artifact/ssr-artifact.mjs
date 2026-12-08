#!/usr/bin/env node
/**
 * Rendu serveur de la vue par défaut d'un artefact (page d'artefact, ArtifactSsr) avec le module construit
 * par le viewer (ladigitale/artifacts, `dist/ssr/ssr.mjs`, src/ssr/entry.ts) : HTML Declarative Shadow DOM.
 *
 * Entrée (stdin) : {document}. Sortie JSON : {html, view} | {skipped} | {error}.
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
    const {renderArtifact} = await import(pathToFileURL(mod).href);
    write(await renderArtifact(req.document));
  }
} catch (e) {
  write({error: String(e?.message ?? e).split("\n")[0].slice(0, 300)});
}
