# Éditorial papier

**Papier, encre, serif.** Pour : récit, magazine, portfolio, page d'auteur ; archétype `vitrine`.

## À poser
`page.background` : `#f3efe6`

`fonts` du document :

```json
["Fraunces:wght@400;600;900","Inter:wght@400;600"]
```

`style` du conteneur racine (palette de zone complète, contrastes vérifiés) :

```css
color-scheme:light;--sc-base:#f3efe6;--sc-base-content:#1d1a16;--sc-primary:#b23a0a;--sc-primary-content:#fff6f4;--sc-secondary:#5b6c00;--sc-secondary-content:#f7faf2;--sc-info:#006d91;--sc-info-content:#f2fafe;--sc-success:#107823;--sc-success-content:#f4faf4;--sc-warning:#7e5e00;--sc-warning-content:#fbf8f1;--sc-danger:#a83634;--sc-danger-content:#fff6f5;--sc-base-50:#e4e0d8;--sc-base-100:#d6d2ca;--sc-base-200:#bebbb3;--sc-base-300:#a19d95;--sc-base-400:#7f7c75;--sc-base-500:#66625c;--sc-base-600:#4d4a45;--sc-base-700:#3a3732;--sc-base-800:#2b2824;--sc-base-900:#24211d;--sc-rounded:2px;--sc-rounded-lg:4px;--sc-btn-rounded:2px;--sc-input-bg:#e4e0d8;--sc-input-color:#1d1a16;--sc-input-c:#1d1a16;--sc-input-border-color:#7f7c75;--sc-font-family-headings:'Fraunces',Georgia,serif;--sc-font-family-base:'Inter',system-ui,sans-serif;font-family:var(--sc-font-family-base);background:var(--sc-base);color:var(--sc-base-content)
```

## Typographie
Titre 900, `clamp(44px,8vw,112px)`, `line-height:.95`, `letter-spacing:-.03em`. Texte en Inter 17 px, `line-height:1.65`, `max-width:62ch`. Première phrase en Fraunces 400, 24 px.

## Forme
Filets `1px solid var(--sc-base-300)` entre les blocs, jamais de carte. Marges larges, colonne de texte décalée vers la droite, notes dans la marge gauche.

## Motif signature
Le folio : numéro de section en chiffres elzéviriens (`font-variant-numeric:oldstyle-nums`), petit, dans la marge, suivi d'un filet qui traverse la page. Le reprendre au sommaire, à chaque section et au pied de page.

## Mouvement
Aucun, sauf un `sonic-animate recipe="reveal"` sur l'image d'ouverture.

## À éviter ici
Ombres, boutons pleins en série, titres centrés, plus d'une image par écran.
