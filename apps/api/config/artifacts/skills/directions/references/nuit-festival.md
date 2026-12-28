# Nuit de festival

**Nuit, chaleur, affiche.** Pour : concert, festival, soirée ; archétype `vitrine`.

## À poser
`page.background` : `#0b0b12`

`fonts` du document :

```json
["Anton","Inter:wght@400;600"]
```

`style` du conteneur racine (palette de zone complète, contrastes vérifiés) :

```css
color-scheme:dark;--sc-base:#0b0b12;--sc-base-content:#f4f1ea;--sc-primary:#ff6a2b;--sc-primary-content:#160800;--sc-secondary:#9eb919;--sc-secondary-content:#0c0f05;--sc-info:#3bc7ff;--sc-info-content:#050f14;--sc-success:#75d079;--sc-success-content:#081008;--sc-warning:#e3ae28;--sc-warning-content:#110d04;--sc-danger:#ff958d;--sc-danger-content:#150a09;--sc-base-50:#16161c;--sc-base-100:#212127;--sc-base-200:#35353a;--sc-base-300:#515154;--sc-base-400:#747374;--sc-base-500:#918f8f;--sc-base-600:#afadab;--sc-base-700:#c9c7c3;--sc-base-800:#dedcd6;--sc-base-900:#e9e6e0;--sc-rounded:4px;--sc-rounded-lg:8px;--sc-btn-rounded:999px;--sc-input-bg:#16161c;--sc-input-color:#f4f1ea;--sc-input-c:#f4f1ea;--sc-input-border-color:#747374;--sc-font-family-headings:'Anton',Impact,sans-serif;--sc-font-family-base:'Inter',system-ui,sans-serif;font-family:var(--sc-font-family-base);background:var(--sc-base);color:var(--sc-base-content)
```

## Typographie
Noms d'artistes en Anton, capitales, `clamp(40px,11vw,150px)`, `line-height:.9`, taille selon la place à l'affiche. Dates et lieux en Inter 600, 13 px, `letter-spacing:.08em`.

## Forme
Sections pleine largeur sans carte, collées les unes aux autres ; le contenu touche les bords sur téléphone.

## Motif signature
Le halo : une source de lumière chaude (`radial-gradient(60% 50% at 20% 100%,color-mix(in oklab,var(--sc-primary) 45%,transparent),transparent)`) qui change de coin d'une section à l'autre, comme un projecteur.

## Mouvement
Signature : `sonic-shader` lent derrière le héros (`iTime*.1`), voile sombre sous le texte. Rien d'autre ne bouge.

## À éviter ici
Violet et bleu néon, texte orange courant, photo sans voile, plus d'un shader.
