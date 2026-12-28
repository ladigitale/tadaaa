# Bureau rétro

**Fenêtre, pixel, relief.** Pour : jeu, page personnelle, outil ludique ; archétypes `jeu`, `experience`.

## À poser
`page.background` : `#c9ccd6`

`fonts` du document :

```json
["Pixelify Sans:wght@400;600","Work Sans:wght@400;600"]
```

`style` du conteneur racine (palette de zone complète, contrastes vérifiés) :

```css
color-scheme:light;--sc-base:#c9ccd6;--sc-base-content:#15161c;--sc-primary:#1b2a9b;--sc-primary-content:#ffffff;--sc-secondary:#4e5d00;--sc-secondary-content:#f7faf2;--sc-info:#006d91;--sc-info-content:#f2fafe;--sc-success:#107823;--sc-success-content:#f4faf4;--sc-warning:#7e5e00;--sc-warning-content:#fbf8f1;--sc-danger:#a83634;--sc-danger-content:#fff6f5;--sc-base-50:#bdc0c9;--sc-base-100:#b1b3bd;--sc-base-200:#9d9fa9;--sc-base-300:#84868f;--sc-base-400:#686a72;--sc-base-500:#52545c;--sc-base-600:#3e3f46;--sc-base-700:#2d2f35;--sc-base-800:#212228;--sc-base-900:#1b1c22;--sc-rounded:0px;--sc-rounded-lg:0px;--sc-btn-rounded:0px;--sc-input-bg:#bdc0c9;--sc-input-color:#15161c;--sc-input-c:#15161c;--sc-input-border-color:#686a72;--sc-font-family-headings:'Pixelify Sans',monospace;--sc-font-family-base:'Work Sans',Tahoma,sans-serif;font-family:var(--sc-font-family-base);background:var(--sc-base);color:var(--sc-base-content)
```

## Typographie
Titres de fenêtre Pixelify Sans 600, 18 px ; grand titre 48 px au plus. Texte Work Sans 15 px : le pixel fatigue en paragraphe.

## Forme
Fenêtres : relief par bordures claires en haut à gauche, sombres en bas à droite (`border:2px solid;border-color:#fff var(--sc-base-500) var(--sc-base-500) #fff`), creux inversé pour les champs.

## Motif signature
La fenêtre : tout contenu vit dans une fenêtre à barre de titre `var(--sc-primary)`, légèrement décalée de la précédente. Sur téléphone, elles s'empilent sans se chevaucher.

## Mouvement
Ouverture instantanée ; `sonic-sfx` court au clic.

## À éviter ici
Logo ou icônes d'un système existant, faux boutons de fermeture qui ne ferment rien, curseur personnalisé sur un formulaire.
