---
name: design
description: "À lire en premier avant toute interface visible. Ce qui marche vraiment pour styler un artefact (style inline, jetons, palettes de zone), le brief, le choix de l'archétype (vitrine, jeu, outil, dashboard, expérience), la checklist et le contrôle visuel."
metadata:
  famille: conception
---
Fondations communes à tous les artefacts. Lis ensuite UNE compétence d'archétype (§3). Tout ce qui suit a été vérifié dans le viewer (Concorde 7, creative-stack).

## 1. Comment on style ici (faits vérifiés)
- **Le style inline est la voie normale.** `attributes.style` accepte tout le CSS moderne : grid, flex, `clamp()`, `min()`, `color-mix()`, dégradés, `backdrop-filter`, `box-shadow`, `aspect-ratio`, `position:sticky`, `text-wrap:balance`, `font-variant-numeric`, `container-type` + unités `cqi`. Pas de `<style>`, pas de feuille CSS.
- **Les classes utilitaires (Tailwind) sont quasi absentes** : seules celles que le viewer utilise lui-même existent (≈50 : `flex`, `flex-col`, `grid`, `gap-2`, `gap-3`, `p-2`, `p-3`, `p-4`, `m-0`, `text-sm`, `text-xl`, `font-semibold`, `opacity-70`, `rounded-md`, `hidden`, `sr-only`…). `gap-6`, `text-4xl`, `bg-primary`, `rounded-xl`, `md:` etc. **ne font rien**, sans erreur. N'utilise `class` que pour `sr-only` ou les `::class` de liste.
- **Inline = ni `:hover`, ni media queries, ni `@keyframes`.** Donc :
  - survol / focus / appui → composants qui les ont (`sonic-button` toutes variantes, `sonic-menu-item`, `sonic-sfx` pour le son) ; une carte cliquable = `sonic-button variant="unstyled" shape="block"` qui enveloppe la carte ;
  - responsive → grilles fluides (`repeat(auto-fit,minmax(16rem,1fr))`), `flex-wrap`, `clamp()`, `min()`, unités `svh`/`cqi` ; pour un vrai changement de structure : `<sonic-page-state id="page">` puis `sonic-if dataProvider="pageState" key="width" lt="720"` / `gt="719"` (aussi `touch`, `hover`, `reducedMotion`) ;
  - mouvement → `sonic-animate`, `sonic-timeline`, `ease` des nodes, shaders (voir rules.animation).
- **Le thème appartient au lecteur.** Le viewer applique le thème choisi par la personne (≈14 thèmes clairs et sombres) ; le champ `theme` du document n'est pas utilisé. Deux stratégies, choisis-en une :
  1. **Suivre le thème** (outils, dashboards, formulaires) : uniquement des jetons — `var(--sc-base)` (fond), `--sc-base-content` (texte), `--sc-base-50…900` (surfaces et bordures, du plus proche du fond au plus proche du texte), `--sc-primary` / `-content`, `--sc-success|warning|danger|info` / `-content`, `--sc-rounded`, `--sc-rounded-lg`, `--sc-font-family-base`, `--sc-font-family-headings`. Mélanges sûrs : `color-mix(in oklab, var(--sc-base-content) 8%, var(--sc-base))` pour une surface, `… 12%, transparent` pour une bordure. Jamais de gris ou de blanc codé en dur.
  2. **Palette d'auteur** (vitrine à identité forte, jeu, expérience) : `page.background` + une **palette de zone** sur le conteneur racine, qui recolore aussi les composants Concorde (les variables traversent leur shadow DOM) :
     `--sc-base:#101014;--sc-base-content:#ece8e1;--sc-base-100:#1c1c22;--sc-base-200:#26262e;--sc-base-300:#34343e;--sc-primary:#e8ff59;--sc-primary-content:#141600;--sc-input-bg:#1c1c22;--sc-input-color:#ece8e1;--sc-input-c:#ece8e1;--sc-input-border-color:#34343e;background:var(--sc-base);color:var(--sc-base-content)`
     Les champs de formulaire ne suivent PAS `--sc-base-100` redéfini localement : redéfinis les 4 `--sc-input-*`.
     **Jamais de fond sans encre ni jetons.** Un fond sombre posé sur la racine sans `--sc-base-content` laisse le texte par défaut, les boutons `ghost`/`outline` non choisis, les onglets du viewer et les champs à l'encre du thème du lecteur : sombre sur sombre. Filet de sécurité du viewer : quand `page.background` ou le conteneur de page (seul élément au premier niveau de la vue, sans `max-width` ni `border-radius`, ou à `min-height:100svh`) a un fond uni et pas de `--sc-base-content`, il dérive les jetons de zone de ce fond et de son `color` (ou d'une encre claire/sombre). La page servie prend aussi ce fond. Une carte intérieure, un dégradé ou le fond de l'icône ne colorent jamais la page. Pose quand même ta palette complète : elle seule fixe `--sc-primary` et tes nuances exactes. Un `style="color:…"` posé sur un `sonic-button` est ignoré : passe par les jetons de zone. `--sc-btn-rounded` règle l'arrondi des boutons.
- **Refusés par la validation : `select` natif et `sonic-select`** (rendu et thème non maîtrisés, popup native hors du viewer), comme `button`, `input`, `textarea` et `form` natifs. Voir §1 bis pour tout choix.
- **Recettes à copier** : la clé `recipes` de cette réponse contient des fragments complets et validés (`segments`, `selecteur`, `onglets`, `formulaire` : `stores` à déclarer, `node` à placer, `notes`). Pars d'eux plutôt que de réécrire le patron.

## 1 bis. Choix et états sélectionnés : des radios Concorde branchées sur un DataProvider
Tout choix (segment, filtre, onglet sans modal, réglage, tri, liste de communes…) passe par le DataProvider, jamais par `sonic-action` + `::variant` : l'état sélectionné est alors rendu par Concorde lui-même, sans rien lier.
- **Le principe** : un `sonic-button` ou un `sonic-menu-item` (même API) avec `formDataProvider="choix" name="clé" value="valeur"` écrit `clé` dans le DP `choix` au clic et s'affiche actif quand `choix.clé` vaut sa `value` (y compris au chargement, d'après la valeur initiale). `radio` = un seul choix parmi les boutons du même `name` ; `unique` = pareil mais re-cliquer désélectionne ; sans l'un ni l'autre = bascule (la clé vaut `value` ou rien).
- **Déclarer le DP** : `data.stores.choix = {"initial": {"lieu": "Tous", "periode": "annee"}, "reducer": "$state"}` (valeurs par défaut, toujours des **chaînes** : `value` est une chaîne, convertis avec `$number(...)` dans l'expression qui en a besoin).
- **Peu de choix à l'écran à la fois.** Une rangée de boutons visibles seulement pour 2 ou 3 options courtes et un choix principal de l'écran ; tout le reste (4 options et plus, réglages secondaires, plusieurs choix sur le même écran, sélection multiple) passe dans un `sonic-pop` (sélecteur ci-dessous). Un réglage à la fois : regroupe par onglets ou étapes plutôt que d'empiler des rangées de boutons.
- **Segments** (2–3 options visibles) : `{"tagName":"sonic-group","attributes":{"formDataProvider":"choix"},"nodes":[{"tagName":"sonic-button","attributes":{"radio":true,"name":"lieu","value":"Tous","size":"sm","variant":"outline"},"textContent":"Tous"}, …]}` (les boutons héritent du `formDataProvider` du groupe).
- **Sélecteur** (le cas par défaut : liste de choix, 4 options et plus, place comptée) : `sonic-pop` > déclencheur `sonic-button` (`minWidth="11rem"`, `justify="space-between"`) qui affiche la valeur courante par `sonic-value dataProvider="…" key="…"` + `sonic-icon name="nav-arrow-down" slot="suffix"` ; puis `sonic-menu slot="content" direction="column" align="left" size="sm" min-width="12rem"` dont chaque choix est `{"tagName":"sonic-menu-item","attributes":{"radio":true,"formDataProvider":"choix","name":"lieu","value":"Club"},"textContent":"Club"}`. L'item choisi apparaît actif à la réouverture ; le menu se referme au clic. Mets le libellé du champ au-dessus (`small` en petites capitales) : pas de champ sans libellé.
- **Sélection multiple** : même `sonic-pop`, items `sonic-menu-item` **sans** `radio` (chacun bascule sa clé : `name="tri"` `value="oui"`, ou une clé par option) ; le déclencheur affiche le résumé (« 3 couches ») dérivé par `sonic-jsonata`.
- **Libellé lisible du déclencheur** quand `value` est un code (`ete`, `stack`) : dérive-le dans une `sonic-jsonata inputProvider="choix" outputProvider="choixVue"` (`{"periode": $input.periode = "ete" ? "Été (juin-août)" : …}`) et lis `choixVue.periode`.
- **Choix issus de données** (une puce par commune, par catégorie) : `sonic-list dataProvider="options"` dont le gabarit est `{"tagName":"sonic-button","attributes":{"radio":true,"formDataProvider":"choix","name":"sel","data-bind":"","::value":"$id","size":"sm"},"nodes":[{"tagName":"sonic-value","attributes":{"key":"label"}}]}`.
- **Dériver** : tout ce qui dépend du choix (données filtrées, total, descripteur de graphique, vue de carte, scène 3D) = `sonic-jsonata inputProvider="choix" outputProvider="…"`. Plusieurs sorties pour un même choix = plusieurs `sonic-jsonata` sur le même `inputProvider`.
- **Avec des événements** : un composant qui émet une action (clic sur un point de `sonic-map`, `pick` de `sonic-3d`, `sonic-plot`… via `target`) peut viser le MÊME store que les radios : `reducer` = `$action.type = "select" ? $merge([$state, {"sel": $action.payload.id}]) : $state`. Radios et actions écrivent dans le même état et ne s'écrasent pas ; une radio `name="sel"` s'allume alors aussi quand la sélection vient de la carte.
- **`sonic-button type`** = une couleur : `default`, `primary`, `neutral`, `warning`, `danger`, `success`, `info` (refusé sinon). Jamais `type="button"` / `submit` : ce n'est pas un `<button>` HTML (affichage cassé). La forme passe par `variant` (`default`, `ghost`, `outline`, `link`), l'état choisi par `radio` + `formDataProvider` / `name` / `value` (§ ci-dessus), jamais par un `type` ou un `variant` calculé.
- `sonic-action` reste la voie pour les **événements** (démarrer, valider, tick, incrémenter, réinitialiser un jeu), pas pour mémoriser un choix. Elle part au **clic**, comme un bouton Concorde (un doigt qui fait défiler la page ne la déclenche pas) ; `trigger="pointerdown"` seulement pour les commandes de jeu et les pads d'instrument.
- **Titres** : `h1…h3` n'ont pas de style marqué par défaut. Donne-leur toujours `font-family:var(--sc-font-family-headings)` (ou ta police), une graisse, un `line-height` serré (0.95–1.15) et un `letter-spacing` négatif au-delà de 32 px.
- **Polices** : `fonts` (4 max, Google Fonts) puis `font-family:'Nom',repli`. Une paire suffit : une de caractère pour les titres, une neutre pour le texte ; mono pour chiffres/code si l'archétype le veut.
- **`sonic-animate` est transparent pour la mise en page** : ses enfants deviennent ceux du parent. Mets-le dans un conteneur `display:flex;flex-direction:column;gap:…`, jamais directement dans une grille.

## 2. Le brief (5 lignes, avant le JSON)
1. Qui, sur quel écran (téléphone d'abord ?), pour quelle tâche (découvrir, jouer, comparer, saisir, surveiller, ressentir) ?
2. L'objet principal (scène, liste, chiffres, carte, formulaire, visuel) : il prend la place, le reste l'entoure.
3. Archétype (§3) et stratégie de thème (§1 : suivre ou palette d'auteur).
4. Direction en 3 mots concrets (ex. « papier, encre, serif », « néon, nuit, mono », « clinique, dense, calme ») → police, palette, arrondis, densité.
5. Mouvement : aucun / discret / signature (un seul moment fort, pas dix).
Ne pose une question que si l'objet principal ou le public est inconnu.

## 3. Choisir l'archétype puis lire sa compétence
| Demande | Compétence | Squelette |
|---|---|---|
| site vitrine, landing, one-page, événement, portfolio, CV, récit qui défile, diaporama | `vitrine` | une vue qui défile, sections pleine largeur |
| jeu, plein écran, arcade, plateau, puzzle, physique, 3D, multijoueur | `jeu` | `page.padding:"none"`, scène + HUD + écrans superposés |
| outil, back-office, CRUD, catalogue filtrable, recherche, configurateur, formulaire long, multi-pages | `outil` (+ `multivue`) | barre d'outils + liste/détail, store `etat` |
| tableau de bord, KPI, suivi, rapport chiffré, graphiques | `dashboard` | bandeau KPI + grille de panneaux |
| expérience, art génératif, audio-réactif, caméra, IA locale, instrument, installation | `experience` | une scène plein cadre + commandes discrètes |
| carte | `carte` en plus de l'archétype | |
Une demande mixte prend l'archétype de son objet principal (un quiz « jeu télé » = jeu ; une page d'événement avec carte = vitrine + carte).

Page publique : le serveur rend le premier écran (sans JavaScript) et l'affiche avant le viewer, sauf quand une scène
dessinée dans le navigateur (canvas, 3D, shader, carte, vidéo, Markdown) remplit l'écran : le viewer montre alors son
chargement. `page.ssr: true` force ce rendu quand le premier écran sans JavaScript est déjà le bon (barre d'outils
autour d'une scène, par exemple) ; `page.ssr: false` le coupe (premier écran calculé dans le navigateur : écran titre,
état qui dépend du son, de l'heure ou de la page).

## 4. Système visuel (valeurs par défaut sûres)
- **Espacements** : échelle 4 / 8 / 12 / 16 / 24 / 32 / 48 / 72 px. Intérieur d'un composant 12–20, entre éléments liés 8–12, entre groupes 24–32, entre sections `clamp(48px,8vw,112px)`. Plus c'est lié, plus c'est proche.
- **Typo** : 3–4 tailles par écran, rapport ≈1.25 (outil) à ≈1.5+ (vitrine). Corps 15–18 px, `line-height` 1.5–1.65, mesure ≤ 70ch (`max-width:65ch`). Petites capitales d'étiquette : 11–13 px, `letter-spacing:.08em`, `text-transform:uppercase`, `opacity:.6`. Chiffres : `font-variant-numeric:tabular-nums`.
- **Couleur** : 60/30/10 — fond, surfaces, accent. Un seul accent ; les statuts passent par `type` (success, warning, danger, info) des composants. Texte secondaire = `opacity:.6–.75`, pas un gris inventé, mais **seulement pour un fragment court** (étiquette, date, unité, méta d'une ligne, moins de 25 caractères). Une phrase d'aide, de remarque ou d'avertissement n'est jamais estompée ni affichée en permanence (personne ne la lit, la validation le signale `avis:texte-gris`) : on la retire, on rend le libellé du bouton explicite, ou on la montre au moment utile en toast (`sonic-notify`) ou en `sonic-modal`. Contraste ≥ 4.5:1 pour le texte.
- **Profondeur** : une seule logique par page — bordures fines (outil), ombres douces et grandes (`0 20px 50px -20px rgb(0 0 0/.35)`, vitrine), ou aplats (jeu, brut). Pas d'ombre + bordure + fond sur le même élément.
- **Arrondis** : un rayon pour les surfaces, un pour les petits éléments, cohérents avec `--sc-rounded`.
- **Icônes** : `sonic-icon library="iconoir"`, noms vérifiés par `find_icons`, une taille par groupe, porteuses de sens. Jamais d'emoji comme icône d'interface (sauf jeu ou ton enfantin assumé).

## 5. États et accessibilité (sinon c'est inachevé)
Vide (gabarit `no-item` : icône + phrase + action), chargement (`sonic-loader mode="inline"`), erreur (`sonic-alert status="error"` + marche à suivre), sélection, désactivé, zéro résultat, première visite (invite son / caméra / plein écran). Cibles tactiles ≥ 44 px. Chaque champ a un `label`. Ordre du document = ordre de lecture. `aria-label` (via `::aria-label` en liste) sur les boutons-icônes. Respecter `reducedMotion` (les recettes d'animation le font, tes shaders doivent ralentir via un param).

## 6. Pièges techniques qui cassent le rendu sans erreur
- Store à réducteur non trivial : `budgetMs` (data.stores) ou `budget-ms` (sonic-store) ≥ 30, 50 pour un jeu. Au-delà du budget (défaut 8 ms, 60 ms pour les 5 premières actions), l'action est ignorée ; l'avertissement « [sonic-store …] budget … dépassé » apparaît dans les `warnings` du rendu. Pendant la mise au point, affiche `sonic-value dataProvider="<store>" key="lastError"`.
- Pas d'objet vide `{}` dans un `initial` : il revient en tableau `[]`. Mets au moins une clé (`{"play":{"select":0}}`).
- `sonic-list` veut un DataProvider qui EST le tableau (`sonic-jsonata` → outputProvider), jamais `ds.items`. Elle ignore un `display:grid/flex` posé sur elle (items dans un conteneur interne) : mets la mise en page dans le gabarit, ou des éléments fixes dans une `div` en grille.
- Les props de composant se lient dans un gabarit (`"::type"`, `"::variant"`, `"::value"`, `"::payload"`), et `::format` de `sonic-value` (creative-stack à jour ; sinon écris `format` en littéral).
- Ancres internes : `href="#id"` désigne d'abord une VUE ; sinon le viewer fait défiler jusqu'à l'élément `attributes.id` de la vue courante (viewer à jour). Donne des id simples (`programme`, `tarifs`) distincts des id de vues.
- `sonic-if` garde son contenu dans le DOM (masqué) : un test « texte absent » échoue, teste plutôt l'état.
- Noms de dataProvider / target non vérifiés par la validation : relis-les.
- JSONata : dans un constructeur d'objet (`{…}`) à l'intérieur d'un chemin, un double index `$t[$a][$b]` sur un tableau de tableaux ne renvoie pas la valeur attendue (erreur « must evaluate to a number » ou valeur vide). Aplatis : un tableau simple et `$t[$a * n + $b]`, ou calcule d'abord la liste des valeurs hors de l'objet. Teste chaque expression longue avec `render_artifact` (les erreurs JSONata arrivent dans `errors`).

## 7. Anti-générique (refuse ces réflexes)
`select` / `sonic-select` (toujours `sonic-pop` + `sonic-menu` + `sonic-menu-item` en radios, §1 bis), choix mémorisés par `sonic-action` + `::variant` (radios, §1 bis), Dégradé violet→bleu, trois cartes identiques à icône ronde, hero centré titre + sous-titre + bouton sans objet, tout centré, ombres partout, emojis-icônes, lorem, chiffres inventés, « Bienvenue sur… », boutons « En savoir plus » en série, plus de deux accents, animations sur chaque bloc. À la place : un parti pris (typo, cadrage, couleur ou mouvement) tenu partout, de l'asymétrie maîtrisée, du vrai contenu, un moment fort.

## 8. Contrôle avant publication
1. `validate_artifact` (ou `preview_artifact` dans l'atelier) sans erreur.
2. Si `render_artifact` est disponible : captures à 390×844 ET 1280×800, `settleMs` 1500, puis `fullPage:true` pour voir toute la page (sinon seule la fenêtre est capturée) ; `steps` = tableau d'OBJETS (`{"click":"#id"}`), une étape inconnue est signalée ; `{"shot":"nom"}` renvoie une capture intermédiaire ; les chiffres en count-up sous la ligne de flottaison valent encore « 0 » dans `text`. Regarde vraiment (hiérarchie, débordements, contrastes, états). Interactif : `steps` (clics, touches) + `expectText`. Jeu ou réducteur : `simulate_store` jusqu'à la fin de partie, puis `fps:true`.
3. Dans l'atelier : `check_preview` joue le brouillon courant de la même façon (mêmes options, mode `simulate` pour un réducteur) ; il renvoie erreurs, texte affiché et fps mais pas l'image : relis la checklist ligne à ligne et demande à l'utilisateur de regarder l'aperçu sur téléphone.
Checklist : [ ] brief fait, archétype lu [ ] stratégie de thème tenue (jetons OU palette de zone complète) [ ] aucune classe Tailwind inexistante [ ] aucun `select` / `sonic-select` (liste de choix = `sonic-pop` + `sonic-menu` + `sonic-menu-item`) [ ] chaque choix est une radio sur un DataProvider et son état actif se voit (§1 bis) [ ] objet principal visible sans défiler sur téléphone [ ] une action primaire par zone [ ] tous les états [ ] contraste et cibles tactiles (texte et boutons non choisis lisibles sous un thème clair ET un thème sombre du lecteur) [ ] noms de DP relus, `budgetMs` réglé [ ] aucune donnée inventée [ ] aucun texte d'aide estompé, champs de modale ou de pop rangés en `sonic-fieldset` + `sonic-form-layout` [ ] `warnings` de la validation lus et traités (un document valide peut porter des avis).
