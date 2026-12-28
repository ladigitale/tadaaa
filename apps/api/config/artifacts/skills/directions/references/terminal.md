# Terminal

**Phosphore, mono, ligne.** Pour : outil de développeur, énigme, jeu textuel, journal ; archétypes `outil`, `jeu`.

## À poser
`page.background` : `#07100b`

`fonts` du document :

```json
["VT323","JetBrains Mono:wght@400;600"]
```

`style` du conteneur racine (palette de zone complète, contrastes vérifiés) :

```css
color-scheme:dark;--sc-base:#07100b;--sc-base-content:#b6f5c8;--sc-primary:#ffc55a;--sc-primary-content:#1c1200;--sc-secondary:#ff7a93;--sc-secondary-content:#150a0b;--sc-info:#3bc7ff;--sc-info-content:#050f14;--sc-success:#75d079;--sc-success-content:#081008;--sc-warning:#e3ae28;--sc-warning-content:#110d04;--sc-danger:#ff958d;--sc-danger-content:#150a09;--sc-base-50:#0f1b14;--sc-base-100:#17261d;--sc-base-200:#273a2e;--sc-base-300:#3c5645;--sc-base-400:#567861;--sc-base-500:#6c9478;--sc-base-600:#82b291;--sc-base-700:#96cba5;--sc-base-800:#a6e0b7;--sc-base-900:#aeeabf;--sc-rounded:0px;--sc-rounded-lg:0px;--sc-btn-rounded:0px;--sc-input-bg:#0f1b14;--sc-input-color:#b6f5c8;--sc-input-c:#b6f5c8;--sc-input-border-color:#567861;--sc-font-family-headings:'VT323',ui-monospace,monospace;--sc-font-family-base:'JetBrains Mono',ui-monospace,monospace;font-family:var(--sc-font-family-base);background:var(--sc-base);color:var(--sc-base-content)
```

## Typographie
Une grille de caractères : texte JetBrains Mono 15 px, `line-height:1.5` ; titres VT323 40 px. Pas d'italique, pas de petites tailles.

## Forme
Cadres en `1px solid var(--sc-base-300)` avec le titre posé sur le trait. Alignements en `ch`.

## Motif signature
L'invite : `>` devant chaque action et un curseur plein (`display:inline-block;width:.6em;height:1.1em;background:var(--sc-primary)`) à l'endroit où l'on attend la personne.

## Mouvement
`typewriter` sur une seule ligne d'accueil.

## À éviter ici
Pluie de caractères, faux textes de piratage, lignes de balayage sur du texte à lire, vert pur #00ff00.
