# Technique sombre

**Dense, précis, calme.** Pour : outil d'expert, console, produit logiciel ; archétypes `outil`, `dashboard`.

## À poser
`page.background` : `#0c0e10`

`fonts` du document :

```json
["IBM Plex Sans:wght@400;600","IBM Plex Mono:wght@400;600"]
```

`style` du conteneur racine (palette de zone complète, contrastes vérifiés) :

```css
color-scheme:dark;--sc-base:#0c0e10;--sc-base-content:#e9edf0;--sc-primary:#7fb4ff;--sc-primary-content:#04101f;--sc-secondary:#9eb919;--sc-secondary-content:#0c0f05;--sc-info:#3bc7ff;--sc-info-content:#050f14;--sc-success:#75d079;--sc-success-content:#081008;--sc-warning:#e3ae28;--sc-warning-content:#110d04;--sc-danger:#ff958d;--sc-danger-content:#150a09;--sc-base-50:#16181b;--sc-base-100:#212326;--sc-base-200:#343739;--sc-base-300:#4f5254;--sc-base-400:#707376;--sc-base-500:#8b8f91;--sc-base-600:#a8abae;--sc-base-700:#c0c4c7;--sc-base-800:#d5d8db;--sc-base-900:#dfe3e6;--sc-rounded:6px;--sc-rounded-lg:10px;--sc-btn-rounded:6px;--sc-input-bg:#16181b;--sc-input-color:#e9edf0;--sc-input-c:#e9edf0;--sc-input-border-color:#707376;--sc-font-family-headings:'IBM Plex Sans',system-ui,sans-serif;--sc-font-family-base:'IBM Plex Sans',system-ui,sans-serif;font-family:var(--sc-font-family-base);background:var(--sc-base);color:var(--sc-base-content)
```

## Typographie
Titres 600 à 20 et 28 px seulement ; texte 14 px, `line-height:1.45`. Identifiants, durées et montants en IBM Plex Mono, `tabular-nums`.

## Forme
Profondeur par paliers de fond (`--sc-base`, `-50`, `-100`) et filets `1px solid var(--sc-base-200)`. Espacements 8 et 12 px, lignes de 36 px (44 px au doigt).

## Motif signature
Le repère : un trait vertical de 2 px `var(--sc-primary)` à gauche de ce qui est actif (ligne, onglet, étape). Le seul usage de l'accent hors du bouton principal.

## Mouvement
Aucun, hors transitions des composants.

## À éviter ici
Lueurs, dégradés, grands titres, accent sur du texte inactif, cartes dans des cartes.
