# Risographie

**Deux encres, grain, décalage.** Pour : fanzine, atelier, affiche d'événement, jeu calme ; archétypes `vitrine`, `experience`.

## À poser
`page.background` : `#f6f1e4`

`fonts` du document :

```json
["Syne:wght@500;800","Work Sans:wght@400;600"]
```

`style` du conteneur racine (palette de zone complète, contrastes vérifiés) :

```css
color-scheme:light;--sc-base:#f6f1e4;--sc-base-content:#1f2a6b;--sc-primary:#c8265c;--sc-primary-content:#ffffff;--sc-secondary:#7345b4;--sc-secondary-content:#f9f7fe;--sc-info:#006d91;--sc-info-content:#f2fafe;--sc-success:#107823;--sc-success-content:#f4faf4;--sc-warning:#7e5e00;--sc-warning-content:#fbf8f1;--sc-danger:#a83634;--sc-danger-content:#fff6f5;--sc-base-50:#e7e4dd;--sc-base-100:#d9d8d6;--sc-base-200:#c1c3cb;--sc-base-300:#a3a8bb;--sc-base-400:#818ba9;--sc-base-500:#67739b;--sc-base-600:#4f5c8c;--sc-base-700:#3b497f;--sc-base-800:#2c3a75;--sc-base-900:#263270;--sc-rounded:0px;--sc-rounded-lg:0px;--sc-btn-rounded:0px;--sc-input-bg:#e7e4dd;--sc-input-color:#1f2a6b;--sc-input-c:#1f2a6b;--sc-input-border-color:#818ba9;--sc-font-family-headings:'Syne','Arial Black',sans-serif;--sc-font-family-base:'Work Sans',system-ui,sans-serif;font-family:var(--sc-font-family-base);background:var(--sc-base);color:var(--sc-base-content)
```

## Typographie
Titres Syne 800, `clamp(40px,8vw,112px)`, `line-height:.95`. Texte Work Sans 17 px à l'encre bleue, jamais noir.

## Forme
Aplats des deux encres et leur superposition (`mix-blend-mode:multiply`) ; bords nets, pas d'ombre ni de bordure.

## Motif signature
Le décalage de passe : chaque titre ou forme a une copie dans l'autre encre, décalée de 3 à 6 px (`text-shadow:4px 3px 0 color-mix(in srgb,var(--sc-primary) 45%,transparent)`), même angle partout.

## Mouvement
Rare et saccadé (3 à 6 images par seconde) si l'archétype est `experience`.

## À éviter ici
Troisième encre, dégradé lisse, noir pur, photo en couleurs réelles (passer par `style.post` riso ou un shader de trame).
