# Luxe silencieux

**Vide, serif fin, pierre.** Pour : objet, lieu, architecture, gastronomie ; archétype `vitrine`.

## À poser
`page.background` : `#edebe6`

`fonts` du document :

```json
["Cormorant Garamond:wght@400;500","Jost:wght@300;400;500"]
```

`style` du conteneur racine (palette de zone complète, contrastes vérifiés) :

```css
color-scheme:light;--sc-base:#edebe6;--sc-base-content:#24221f;--sc-primary:#5a4632;--sc-primary-content:#ffffff;--sc-secondary:#5b6c00;--sc-secondary-content:#f7faf2;--sc-info:#006d91;--sc-info-content:#f2fafe;--sc-success:#107823;--sc-success-content:#f4faf4;--sc-warning:#7e5e00;--sc-warning-content:#fbf8f1;--sc-danger:#a83634;--sc-danger-content:#fff6f5;--sc-base-50:#dfddd9;--sc-base-100:#d2d0cb;--sc-base-200:#bcbab5;--sc-base-300:#a09e9a;--sc-base-400:#817f7b;--sc-base-500:#696763;--sc-base-600:#52504c;--sc-base-700:#403e3a;--sc-base-800:#322f2c;--sc-base-900:#2b2926;--sc-rounded:0px;--sc-rounded-lg:0px;--sc-btn-rounded:0px;--sc-input-bg:#dfddd9;--sc-input-color:#24221f;--sc-input-c:#24221f;--sc-input-border-color:#817f7b;--sc-font-family-headings:'Cormorant Garamond',Garamond,serif;--sc-font-family-base:'Jost',Futura,sans-serif;font-family:var(--sc-font-family-base);background:var(--sc-base);color:var(--sc-base-content)
```

## Typographie
Titres Cormorant 400, `clamp(40px,6vw,88px)`, `line-height:1.05`, casse normale. Texte Jost 400, 16 px ; étiquettes 12 px, `letter-spacing:.14em`, en capitales.

## Forme
Vide d'abord : sections à `clamp(96px,16vw,220px)`, une seule chose par écran, images à fond perdu ou très petites, rien entre les deux.

## Motif signature
Le cartel : une légende minuscule à trois lignes (nom, matière, année), toujours en bas à gauche de l'image, à la même distance.

## Mouvement
Fondu lent (900 ms) des images à l'entrée, rien d'autre.

## À éviter ici
Boutons pleins (lien souligné ou `variant="outline"`), promotions, chiffres-preuves, doré, grilles serrées.
