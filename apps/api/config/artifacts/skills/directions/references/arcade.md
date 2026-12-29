# Arcade

**Nuit, pixel, score.** Pour : jeu d'action, défi, classement ; archétype `jeu`.

## À poser
`page.background` : `#0d0820`

`fonts` du document :

```json
["Press Start 2P","Chakra Petch:wght@400;700"]
```

`style` du conteneur racine (palette de zone complète, contrastes vérifiés) :

```css
color-scheme:dark;--sc-base:#0d0820;--sc-base-content:#f5f0ff;--sc-primary:#ffe14d;--sc-primary-content:#1a1400;--sc-secondary:#4de1ff;--sc-secondary-content:#040f12;--sc-info:#3bc7ff;--sc-info-content:#050f14;--sc-success:#75d079;--sc-success-content:#081008;--sc-warning:#e3ae28;--sc-warning-content:#110d04;--sc-danger:#ff958d;--sc-danger-content:#150a09;--sc-base-50:#17132b;--sc-base-100:#231f37;--sc-base-200:#36334b;--sc-base-300:#524f67;--sc-base-400:#757188;--sc-base-500:#928ea3;--sc-base-600:#b0acbf;--sc-base-700:#cac6d7;--sc-base-800:#dfdbeb;--sc-base-900:#eae5f5;--sc-rounded:0px;--sc-rounded-lg:0px;--sc-btn-rounded:0px;--sc-input-bg:#17132b;--sc-input-color:#f5f0ff;--sc-input-c:#f5f0ff;--sc-input-border-color:#757188;--sc-font-family-headings:'Press Start 2P',monospace;--sc-font-family-base:'Chakra Petch',system-ui,sans-serif;font-family:var(--sc-font-family-base);background:var(--sc-base);color:var(--sc-base-content)
```

## Typographie
Press Start 2P réservée au titre, au score et à « Game over » (12 à 32 px, `line-height:1.4`). Consignes et menus en Chakra Petch 16 px.

## Forme
HUD aux coins, sans cadre ; écrans superposés sur `rgb(0 0 0/.7)`. Couleurs en aplats, contours de 2 ou 4 px, multiples entiers.

## Motif signature
Le palier : barres en escalier (`clip-path:polygon(0 0,100% 0,100% 50%,92% 50%,92% 100%,0 100%)`) pour la vie, le combo et les boutons.

## Mouvement
Signature : secousse brève et flash à l'impact, coupés avec `reducedMotion`.

## À éviter ici
Dégradé synthwave et soleil rayé, lueur sur tout, texte long en pixel, plus de trois couleurs vives à l'écran.
