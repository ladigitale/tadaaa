# Suisse

**Grille, sans, rouge.** Pour : institution, exposition, rapport ; archétypes `vitrine`, `dashboard`.

## À poser
`page.background` : `#ffffff`

`fonts` du document :

```json
["Inter Tight:wght@400;600;800"]
```

`style` du conteneur racine (palette de zone complète, contrastes vérifiés) :

```css
color-scheme:light;--sc-base:#ffffff;--sc-base-content:#111111;--sc-primary:#d9000d;--sc-primary-content:#ffffff;--sc-secondary:#5b6c00;--sc-secondary-content:#f7faf2;--sc-info:#006d91;--sc-info-content:#f2fafe;--sc-success:#107823;--sc-success-content:#f4faf4;--sc-warning:#7e5e00;--sc-warning-content:#fbf8f1;--sc-danger:#a83634;--sc-danger-content:#fff6f5;--sc-base-50:#efefef;--sc-base-100:#dedede;--sc-base-200:#c4c4c4;--sc-base-300:#a2a2a2;--sc-base-400:#7d7d7d;--sc-base-500:#606060;--sc-base-600:#454545;--sc-base-700:#303030;--sc-base-800:#202020;--sc-base-900:#181818;--sc-rounded:0px;--sc-rounded-lg:0px;--sc-btn-rounded:0px;--sc-input-bg:#efefef;--sc-input-color:#111111;--sc-input-c:#111111;--sc-input-border-color:#7d7d7d;--sc-font-family-headings:'Inter Tight',Helvetica,Arial,sans-serif;--sc-font-family-base:'Inter Tight',Helvetica,Arial,sans-serif;font-family:var(--sc-font-family-base);background:var(--sc-base);color:var(--sc-base-content)
```

## Typographie
Une seule famille, trois tailles : 14, 22 et `clamp(48px,9vw,136px)` en 800, `letter-spacing:-.045em`. La hiérarchie vient de la taille et de la position, pas de la couleur.

## Forme
Grille de 12 colonnes stricte (`grid-template-columns:repeat(12,1fr);gap:24px`), tout aligné à gauche sur une colonne, grands vides assumés. Aucun arrondi, aucune ombre.

## Motif signature
Le bloc rouge : un aplat `var(--sc-primary)` par écran, toujours calé sur la grille (4 colonnes, 6 ou 12), qui porte le chiffre ou le mot clé.

## Mouvement
Aucun.

## À éviter ici
Texte centré, icônes décoratives, dégradés, deuxième accent, gris moyens.
