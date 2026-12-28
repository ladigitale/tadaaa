# Programme de salle

**Théâtre, velours, typographie.** Pour : théâtre, saison, billetterie, distribution ; archétype `vitrine`.

## À poser
`page.background` : `#2a0a12`

`fonts` du document :

```json
["Bebas Neue","Newsreader:ital,wght@0,400;0,600;1,400"]
```

`style` du conteneur racine (palette de zone complète, contrastes vérifiés) :

```css
color-scheme:dark;--sc-base:#2a0a12;--sc-base-content:#f6e9dc;--sc-primary:#f0b64a;--sc-primary-content:#241202;--sc-secondary:#00bee2;--sc-secondary-content:#040f13;--sc-info:#3bc7ff;--sc-info-content:#050f14;--sc-success:#75d079;--sc-success-content:#081008;--sc-warning:#e3ae28;--sc-warning-content:#110d04;--sc-danger:#ff958d;--sc-danger-content:#150a09;--sc-base-50:#35151c;--sc-base-100:#402126;--sc-base-200:#533538;--sc-base-300:#6d5050;--sc-base-400:#8b716e;--sc-base-500:#a48c87;--sc-base-600:#bda8a1;--sc-base-700:#d3c1b7;--sc-base-800:#e4d5ca;--sc-base-900:#eddfd3;--sc-rounded:0px;--sc-rounded-lg:2px;--sc-btn-rounded:2px;--sc-input-bg:#35151c;--sc-input-color:#f6e9dc;--sc-input-c:#f6e9dc;--sc-input-border-color:#8b716e;--sc-font-family-headings:'Bebas Neue',Impact,sans-serif;--sc-font-family-base:'Newsreader',Georgia,serif;font-family:var(--sc-font-family-base);background:var(--sc-base);color:var(--sc-base-content)
```

## Typographie
Titres de spectacles en Bebas Neue, `clamp(44px,10vw,140px)`, `line-height:.88`. Auteurs et rôles en Newsreader italique 20 px. Dates en Bebas, 28 px, alignées en colonne.

## Forme
Listes sans carte : une ligne par date, filet pointillé entre rôle et interprète (`border-bottom:2px dotted var(--sc-base-300)`), comme un programme imprimé.

## Motif signature
Le lever de rideau : bandes verticales (`repeating-linear-gradient(90deg,var(--sc-base) 0 28px,var(--sc-base-50) 28px 56px)`) en haut de page, en séparation et derrière l'appel à réserver.

## Mouvement
Signature : au chargement, le titre monte derrière son cadre (`overflow:hidden` et `slide-up`), une fois.

## À éviter ici
Masques de théâtre, rideau en image, or sur tout le texte, trois spectacles en cartes identiques.
