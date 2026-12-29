# Instrument

**Façade, sérigraphie, voyant.** Pour : synthé, séquenceur, contrôleur, régie ; archétypes `experience`, `outil`.

## À poser
`page.background` : `#d9d6cd`

`fonts` du document :

```json
["Archivo Narrow:wght@500;700","Space Mono:wght@400;700"]
```

`style` du conteneur racine (palette de zone complète, contrastes vérifiés) :

```css
color-scheme:light;--sc-base:#d9d6cd;--sc-base-content:#1c1b19;--sc-primary:#ad2c00;--sc-primary-content:#ffffff;--sc-secondary:#536300;--sc-secondary-content:#f7faf2;--sc-info:#006d91;--sc-info-content:#f2fafe;--sc-success:#107823;--sc-success-content:#f4faf4;--sc-warning:#7e5e00;--sc-warning-content:#fbf8f1;--sc-danger:#a83634;--sc-danger-content:#fff6f5;--sc-base-50:#ccc9c1;--sc-base-100:#c0bdb5;--sc-base-200:#aba8a1;--sc-base-300:#908e88;--sc-base-400:#73716c;--sc-base-500:#5d5b56;--sc-base-600:#474542;--sc-base-700:#363431;--sc-base-800:#292725;--sc-base-900:#22211f;--sc-rounded:4px;--sc-rounded-lg:10px;--sc-btn-rounded:4px;--sc-input-bg:#ccc9c1;--sc-input-color:#1c1b19;--sc-input-c:#1c1b19;--sc-input-border-color:#73716c;--sc-font-family-headings:'Archivo Narrow','Arial Narrow',sans-serif;--sc-font-family-base:'Archivo Narrow','Arial Narrow',sans-serif;font-family:var(--sc-font-family-base);background:var(--sc-base);color:var(--sc-base-content)
```

## Typographie
Étiquettes en capitales Archivo Narrow 700, 12 px, `letter-spacing:.06em`, sous chaque commande. Valeurs en Space Mono, `tabular-nums`. Pas de grand titre : le nom de l'appareil, petit, en haut à gauche.

## Forme
Une façade unique divisée en modules par des traits `1px solid var(--sc-base-400)` ; commandes alignées sur un pas de 8 px, de 44 px au moins.

## Motif signature
Le voyant : point de 8 px `var(--sc-primary)` allumé, `var(--sc-base-300)` éteint, au même endroit de chaque module ; il dit ce qui joue.

## Mouvement
Uniquement ce que le son commande (voyants, niveaux, forme d'onde).

## À éviter ici
Fausses vis, bois ou métal en texture, boutons en 3D réaliste, logo de fabricant, écran vert par nostalgie.
