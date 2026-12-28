# Tableau des départs

**Signalétique, colonnes, direct.** Pour : horaires, suivi en direct, affichage public, logistique ; archétypes `dashboard`, `outil`.

## À poser
`page.background` : `#14171a`

`fonts` du document :

```json
["Barlow Condensed:wght@500;700","Barlow:wght@400;600"]
```

`style` du conteneur racine (palette de zone complète, contrastes vérifiés) :

```css
color-scheme:dark;--sc-base:#14171a;--sc-base-content:#f7f5ee;--sc-primary:#ffd21f;--sc-primary-content:#171300;--sc-secondary:#9eb919;--sc-secondary-content:#0c0f05;--sc-info:#3bc7ff;--sc-info-content:#050f14;--sc-success:#75d079;--sc-success-content:#081008;--sc-warning:#e3ae28;--sc-warning-content:#110d04;--sc-danger:#ff958d;--sc-danger-content:#150a09;--sc-base-50:#1f2224;--sc-base-100:#2a2d2f;--sc-base-200:#3e4042;--sc-base-300:#5a5b5c;--sc-base-400:#7b7c7b;--sc-base-500:#979895;--sc-base-600:#b5b4b1;--sc-base-700:#cecdc8;--sc-base-800:#e2e1db;--sc-base-900:#edebe4;--sc-rounded:2px;--sc-rounded-lg:4px;--sc-btn-rounded:2px;--sc-input-bg:#1f2224;--sc-input-color:#f7f5ee;--sc-input-c:#f7f5ee;--sc-input-border-color:#7b7c7b;--sc-font-family-headings:'Barlow Condensed','Arial Narrow',sans-serif;--sc-font-family-base:'Barlow',system-ui,sans-serif;font-family:var(--sc-font-family-base);background:var(--sc-base);color:var(--sc-base-content)
```

## Typographie
Données en Barlow Condensed 700, 28 à 56 px, `tabular-nums`, lisibles à trois mètres. Étiquettes Barlow 600, 13 px.

## Forme
Un grand tableau à colonnes fixes, lignes alternées `--sc-base` et `--sc-base-50`, sans filet vertical. L'heure à gauche, l'état à droite.

## Motif signature
Le pavé : numéro de ligne, quai ou salle dans un carré `var(--sc-primary)` à texte `var(--sc-primary-content)`, toujours de la même taille.

## Mouvement
Seule la valeur qui change s'anime (fondu de 200 ms) ; jamais la ligne entière.

## À éviter ici
Jaune en couleur de texte courant, défilement automatique, camemberts, état donné par la seule couleur.
