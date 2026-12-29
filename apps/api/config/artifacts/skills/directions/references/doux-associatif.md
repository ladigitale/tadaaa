# Doux et associatif

**Rond, clair, accueillant.** Pour : association, école, atelier, inscription ; archétypes `vitrine`, `outil`.

## À poser
`page.background` : `#fff8f1`

`fonts` du document :

```json
["Fredoka:wght@400;600","Nunito:wght@400;700"]
```

`style` du conteneur racine (palette de zone complète, contrastes vérifiés) :

```css
color-scheme:light;--sc-base:#fff8f1;--sc-base-content:#2a2320;--sc-primary:#1f6f60;--sc-primary-content:#ffffff;--sc-secondary:#5b6c00;--sc-secondary-content:#f7faf2;--sc-info:#006d91;--sc-info-content:#f2fafe;--sc-success:#107823;--sc-success-content:#f4faf4;--sc-warning:#7e5e00;--sc-warning-content:#fbf8f1;--sc-danger:#a83634;--sc-danger-content:#fff6f5;--sc-base-50:#f1eae3;--sc-base-100:#e2dbd5;--sc-base-200:#cbc4be;--sc-base-300:#aea6a1;--sc-base-400:#8d8580;--sc-base-500:#736c67;--sc-base-600:#5b544f;--sc-base-700:#47403c;--sc-base-800:#38312e;--sc-base-900:#312a27;--sc-rounded:18px;--sc-rounded-lg:28px;--sc-btn-rounded:999px;--sc-input-bg:#f1eae3;--sc-input-color:#2a2320;--sc-input-c:#2a2320;--sc-input-border-color:#8d8580;--sc-font-family-headings:'Fredoka','Trebuchet MS',sans-serif;--sc-font-family-base:'Nunito',system-ui,sans-serif;font-family:var(--sc-font-family-base);background:var(--sc-base);color:var(--sc-base-content)
```

## Typographie
Titres Fredoka 600, `clamp(34px,6vw,72px)`, `line-height:1.05`. Texte Nunito 18 px, `line-height:1.6`. Phrases courtes, tutoiement ou vouvoiement tenu partout.

## Forme
Surfaces `var(--sc-base-50)` à grands rayons, ombre unique large et pâle (`0 24px 48px -28px rgb(42 35 32/.35)`), sans bordure.

## Motif signature
La découpe : formes de papier découpé (`border-radius:58% 42% 55% 45%/48% 60% 40% 52%`) derrière les images et les numéros d'étape, en `color-mix(in oklab,var(--sc-primary) 18%,var(--sc-base))`.

## Mouvement
Discret : `sonic-animate recipe="reveal"` avec `stagger="0.08"` sur les étapes.

## À éviter ici
Emoji en guise d'icône, arc-en-ciel de pastels, texte blanc sur pastel, ton infantile pour des adultes.
