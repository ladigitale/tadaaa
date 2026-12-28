# Brut

**Béton, bordure, bleu.** Pour : collectif, atelier de code, manifeste ; archétypes `vitrine`, `outil`.

## À poser
`page.background` : `#f2f2f2`

`fonts` du document :

```json
["Space Grotesk:wght@400;700","JetBrains Mono:wght@400;600"]
```

`style` du conteneur racine (palette de zone complète, contrastes vérifiés) :

```css
color-scheme:light;--sc-base:#f2f2f2;--sc-base-content:#0a0a0a;--sc-primary:#0047ff;--sc-primary-content:#ffffff;--sc-secondary:#5b6c00;--sc-secondary-content:#f7faf2;--sc-info:#006d91;--sc-info-content:#f2fafe;--sc-success:#107823;--sc-success-content:#f4faf4;--sc-warning:#7e5e00;--sc-warning-content:#fbf8f1;--sc-danger:#a83634;--sc-danger-content:#fff6f5;--sc-base-50:#e2e2e2;--sc-base-100:#d2d2d2;--sc-base-200:#b8b8b8;--sc-base-300:#979797;--sc-base-400:#727272;--sc-base-500:#575757;--sc-base-600:#3c3c3c;--sc-base-700:#282828;--sc-base-800:#181818;--sc-base-900:#111111;--sc-rounded:0px;--sc-rounded-lg:0px;--sc-btn-rounded:0px;--sc-input-bg:#e2e2e2;--sc-input-color:#0a0a0a;--sc-input-c:#0a0a0a;--sc-input-border-color:#727272;--sc-font-family-headings:'Space Grotesk',Arial,sans-serif;--sc-font-family-base:'JetBrains Mono',ui-monospace,monospace;font-family:var(--sc-font-family-base);background:var(--sc-base);color:var(--sc-base-content)
```

## Typographie
Titres 700 serrés, `clamp(40px,8vw,120px)`, coupés n'importe où (`word-break:break-all` admis sur un mot unique). Tout le reste en mono 15 px.

## Forme
Bordures `2px solid var(--sc-base-content)` jointives : les blocs partagent leurs traits (`margin:-1px`), aucun espace entre eux. Aplats, pas d'ombre.

## Motif signature
La trame : hachures `repeating-linear-gradient(135deg,var(--sc-base-content) 0 2px,transparent 2px 10px)` pour remplir les cases vides, les séparations et le pied de page.

## Mouvement
Aucun ; les états changent d'un coup.

## À éviter ici
Ombres portées décalées façon « néo-brutalisme », couleurs pastel, arrondis, texte long en mono au-delà de 60 caractères par ligne.
