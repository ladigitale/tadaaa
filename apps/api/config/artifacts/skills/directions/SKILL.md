---
name: directions
description: "Identité visuelle : 15 directions prêtes à poser (palette vérifiée, polices, motif signature, interdits) et import d'un DESIGN.md ou d'une charte. À lire après design et l'archétype quand la page a sa propre identité."
metadata:
  famille: conception
---
Une direction est un parti pris complet, tenu sur toute la page. Prérequis : `design` et l'archétype. Une page qui suit le thème du lecteur (outil courant, formulaire) n'en a pas besoin.

## 1. Choisir
1. L'utilisateur a une charte, un site ou un `DESIGN.md` : lis `references/importer-design-md.md`, pas une fiche.
2. Sinon, pars du sujet et du public, pas de tes habitudes : prends la fiche dont les trois mots décrivent le mieux le **contenu**. Entre deux, la moins attendue des deux.
3. Lis cette seule fiche : `get_artifact_skill(name="directions", file="references/<id>.md")` ou la ressource `skill://directions/references/<id>.md`.

| Fiche | En trois mots | Pour | Fond |
|---|---|---|---|
| `editorial-papier` | papier, encre, serif | récit, magazine, portfolio, page d'auteur | clair |
| `nuit-festival` | nuit, chaleur, affiche | concert, festival, soirée | sombre |
| `suisse` | grille, sans, rouge | institution, exposition, rapport | clair |
| `doux-associatif` | rond, clair, accueillant | association, école, atelier, inscription | clair |
| `brut` | béton, bordure, bleu | collectif, atelier de code, manifeste | clair |
| `technique-sombre` | dense, précis, calme | outil d'expert, console, produit logiciel | sombre |
| `programme-de-salle` | théâtre, velours, typographie | théâtre, saison, billetterie, distribution | sombre |
| `riso` | deux encres, grain, décalage | fanzine, atelier, affiche d'événement, jeu calme | clair |
| `terminal` | phosphore, mono, ligne | outil de développeur, énigme, jeu textuel, journal | sombre |
| `bureau-retro` | fenêtre, pixel, relief | jeu, page personnelle, outil ludique | clair |
| `luxe-silencieux` | vide, serif fin, pierre | objet, lieu, architecture, gastronomie | clair |
| `carnet-naturaliste` | planche, mousse, observation | nature, sciences participatives, jardin, balade | clair |
| `tableau-des-departs` | signalétique, colonnes, direct | horaires, suivi en direct, affichage public, logistique | sombre |
| `arcade` | nuit, pixel, score | jeu d'action, défi, classement | sombre |
| `instrument` | façade, sérigraphie, voyant | synthé, séquenceur, contrôleur, régie | clair |

## 2. Appliquer
- `page.background`, `fonts` et le `style` du conteneur racine se copient tels quels : la palette recolore aussi les composants Concorde.
- Ensuite, uniquement des jetons (`var(--sc-primary)`, `var(--sc-base-200)`…), jamais une couleur en dur à côté.
- Le **motif signature** revient dans trois endroits au moins ; c'est lui qui distingue la page, plus que la palette.
- Les règles de `design` l'emportent sur la fiche : cibles de 44 px, contraste, `reducedMotion`, pas de texte d'aide estompé.

## 3. Adapter sans diluer
- Changer l'accent : garde 4,5:1 sur le fond et vérifie `--sc-primary-content` dessus (`$contrastRatio(a, b)` en JSONata).
- Changer une police : même rôle, même chasse ; 4 familles au plus dans `fonts`.
- Ne mélange pas deux fiches. Si aucune ne convient, écris la tienne avec les mêmes rubriques (à poser, typographie, forme, motif, mouvement, à éviter) avant le JSON.

## 4. Contrôle
Capture en 390×844 et 1280×800. Cache le titre : reconnaît-on encore la direction ? Sinon le motif ou la typographie manque. Relis « À éviter ici » ligne à ligne.
